<?php

declare(strict_types=1);

namespace OCA\FullTextSearch_PgSql\Service;

use OCA\FullTextSearch_PgSql\Model\ParsedQuery;
use OCA\FullTextSearch_PgSql\Tools\Fold;
use OCA\FullTextSearch_PgSql\Tools\Synonyms;

/**
 * Turns a user's search string into parameterised SQL.
 *
 * Follows the Full Text Search framework's query contract (the one Elasticsearch implements
 * and `occ fulltextsearch:test` checks):
 *   word          optional; a document needs at least one optional term unless there are
 *                 required ones. Words match as prefixes ("rapor" finds "raporlar").
 *   +word         required
 *   -word         excluded (exact word, so "-test" does not exclude "testimony")
 *   "two words"   phrase; can be prefixed with + or -
 * Documents containing every term are ranked ahead of partial matches.
 *
 * With substring matching on (needs pg_trgm), a word of 3+ characters also matches when it
 * appears anywhere inside a title: "butce" finds "YillikButceRaporu.xlsx".
 *
 * Synonyms (see Tools\Synonyms) are ORed into a positive word or quoted phrase that is a
 * term of a synonym group: "BA" also finds "betonarme", and "betonarme" finds "BA". A
 * synonym of several words matches as a phrase. Synonym words of four letters or more are
 * prefix-matched like typed words, so Turkish inflections still match ("yangın merdiveni"
 * finds "yangın merdivenleri"); shorter ones, typically abbreviations, match exactly. Excluded
 * terms are not expanded.
 *
 * A search can be limited to some fields ("search in: file name / content"). The fields are
 * passed as tsvector weight labels (A title, B tags, C parts, D content): words carry them as
 * tsquery weights ('rapor':*A), which the GIN index still serves with a recheck; phrases, which
 * phraseto_tsquery cannot label, are rechecked against ts_filter(tsv, weights).
 *
 * User text never reaches SQL or the tsquery syntax unescaped: each term is a bound
 * parameter, quoted as a tsquery literal or escaped as a LIKE pattern.
 */
class TsQueryBuilder {

	private const MAX_TERMS = 32;
	private const MAX_TERM_LENGTH = 100;
	private const MIN_SUBSTRING_LENGTH = 3;
	private const MIN_SYNONYM_PREFIX_LENGTH = 4;

	/** Same split as SchemaService::splitWords(), applied to search words. */
	private const SPLIT_PATTERNS = [
		'/(\p{L})(\p{N})/u' => '$1 $2',
		'/(\p{N})(\p{L})/u' => '$1 $2',
		'/[_.\-\/\\\\+~,;:()\[\]{}]+/u' => ' ',
	];

	/**
	 * The plain positive words of a search (not phrases, not exclusions), lowercased the way
	 * build() matches alternatives to them. These are the words typo correction looks at.
	 *
	 * @return list<string>
	 */
	public function searchWords(string $search, string $language): array {
		$required = [];
		$optional = [];
		foreach ($this->tokenize($search, $language) as $m) {
			$isPhrase = !isset($m[4]) || $m[4] === '';
			if ($isPhrase || $m[3] === '-') {
				continue;
			}
			$word = $this->trimTerm($m[4]);
			if ($word !== '' && !in_array($word, ['OR', 'AND'], true)) {
				$lower = Fold::lowercase($word);
				if ($m[3] === '+') {
					$required[] = $lower;
				} elseif (count($optional) < self::MAX_TERMS) {
					$optional[] = $lower;
				}
			}
		}
		return array_slice(array_values(array_unique(array_merge($required, $optional))), 0, self::MAX_TERMS);
	}

	/**
	 * Parameterised tsquery for one word in a given language, matching build().
	 *
	 * @return array{0: string, 1: list<string>}
	 */
	public function wordTsQuery(string $word, string $language, ?string $weights = null, bool $prefix = true): array {
		$word = $this->cleanInput($word);
		if ($language === 'turkish') {
			// Same dotted/dotless I mapping as the indexed text (see SchemaService::normalized()).
			$word = strtr($word, ['I' => 'ı', 'İ' => 'i']);
		}
		$word = $this->trimTerm($word);
		$query = $word === '' ? '' : $this->wordQuery($word, $prefix, [], $weights ?? '');
		return ['to_tsquery(CAST(? AS pg_catalog.regconfig), ?)', [$language, $query]];
	}

	/**
	 * @param bool $substring also match words inside titles (title_search LIKE '%word%')
	 * @param array<string, list<string>> $alternatives lowercase word => words ORed in for it
	 * @param string|null $weights only match in these fields, as tsvector weight labels ("A", "AD");
	 *                             null for every field
	 * @param array<array-key, list<string>> $synonyms Synonyms::key() of a term => its synonyms
	 * @return ParsedQuery|null null when there is nothing positive to look for
	 */
	public function build(string $search, string $language, bool $substring = false, array $alternatives = [], ?string $weights = null, array $synonyms = []): ?ParsedQuery {
		$matches = $this->tokenize($search, $language);
		if ($weights !== null && !str_contains($weights, 'A')) {
			$substring = false; // titles are not searched
		}
		$filterWeights = $weights === null ? null : '{' . implode(',', str_split(strtolower($weights))) . '}';

		/** @var list<array{kind: 'optional'|'required'|'excluded', text: string, phrase: bool}> $selected */
		$selected = [];
		$requiredTokens = [];
		$optionalTokens = [];
		$excludedTokens = [];
		$plainWordsOnly = true;

		foreach ($matches as $m) {
			$isPhrase = !isset($m[4]) || $m[4] === '';
			$operator = $isPhrase ? $m[1] : $m[3];
			$text = $this->trimTerm($isPhrase ? $m[2] : $m[4]);
			if ($text === '' || (!$isPhrase && $operator === '' && in_array($text, ['OR', 'AND'], true))) {
				// Boolean keywords are not needed: optional terms are already ORed.
				continue;
			}
			$kind = match ($operator) {
				'+' => 'required',
				'-' => 'excluded',
				default => 'optional',
			};
			if ($isPhrase || $kind !== 'optional') {
				$plainWordsOnly = false;
			}
			if ($kind === 'required') {
				if (count($requiredTokens) >= self::MAX_TERMS) {
					return null;
				}
				$requiredTokens[] = ['kind' => 'required', 'text' => $text, 'phrase' => $isPhrase];
			} elseif ($kind === 'excluded') {
				if (count($excludedTokens) >= self::MAX_TERMS) {
					return null;
				}
				$excludedTokens[] = ['kind' => 'excluded', 'text' => $text, 'phrase' => $isPhrase];
			} elseif (count($optionalTokens) < self::MAX_TERMS) {
				$optionalTokens[] = ['kind' => 'optional', 'text' => $text, 'phrase' => $isPhrase];
			}
		}

		$optionalBudget = self::MAX_TERMS - count($requiredTokens);
		$selected = array_merge($requiredTokens, array_slice($optionalTokens, 0, $optionalBudget), $excludedTokens);

		/** @var array<string, list<array{ts: array{0: string, 1: list<string>}, pred: array{0: string, 1: list<string>}, phrase: bool}>> $terms */
		$terms = ['optional' => [], 'required' => [], 'excluded' => []];
		$words = [];

		foreach ($selected as $tok) {
			$isPhrase = $tok['phrase'];
			$kind = $tok['kind'];
			$text = $tok['text'];

			$syns = $kind === 'excluded' ? [] : $this->synonymForms($synonyms[Synonyms::key($text)] ?? [], $language, $weights ?? '');
			if ($isPhrase) {
				$ts = ['phraseto_tsquery(CAST(? AS pg_catalog.regconfig), ?)', [$language, $text]];
				if ($syns !== []) {
					// A phrase of stopwords stays empty, as a stopword word does, synonyms or not.
					$ts = [
						'CASE WHEN numnode(' . $ts[0] . ') = 0 THEN CAST(\'\' AS tsquery) ELSE (' . $ts[0] . ' || to_tsquery(CAST(? AS pg_catalog.regconfig), ?)) END',
						[...$ts[1], ...$ts[1], $language, '(' . implode(') | (', $syns) . ')'],
					];
				}
			} else {
				$alts = $kind === 'excluded' ? [] : ($alternatives[Fold::lowercase($text)] ?? []);
				$withAlts = $this->wordQuery($text, $kind !== 'excluded', $alts, $weights ?? '', $syns);
				if ($alts !== [] || $syns !== []) {
					// A stopword in $language must stay empty even if accented/typo alternatives exist.
					$baseQuery = $this->wordQuery($text, true, [], $weights ?? '');
					$ts = [
						"CASE WHEN numnode(to_tsquery(CAST(? AS pg_catalog.regconfig), ?)) = 0 THEN CAST('' AS tsquery) ELSE to_tsquery(CAST(? AS pg_catalog.regconfig), ?) END",
						[$language, $baseQuery, $language, $withAlts],
					];
				} else {
					$ts = ['to_tsquery(CAST(? AS pg_catalog.regconfig), ?)', [$language, $withAlts]];
				}
			}

			$pred = ['d.tsv @@ ' . $ts[0], $ts[1]];
			if ($isPhrase && $filterWeights !== null) {
				// The index finds the phrase anywhere; the recheck keeps it in the requested fields.
				$pred = [
					'(d.tsv @@ ' . $ts[0] . ' AND ts_filter(d.tsv, CAST(? AS "char"[])) @@ ' . $ts[0] . ')',
					[...$ts[1], $filterWeights, ...$ts[1]],
				];
			}
			if ($substring && !$isPhrase && $kind !== 'excluded' && mb_strlen($text) >= self::MIN_SUBSTRING_LENGTH) {
				$pattern = '%' . addcslashes(Fold::lowercase($text), '\\%_') . '%';
				// numnode() = 0 for stopwords ("the"), which must not substring-match "Other".
				// Its arguments are constants, so PostgreSQL evaluates it once while planning.
				$pred = [
					'(' . $pred[0] . ' OR (numnode(' . $ts[0] . ') > 0 AND d.title_search LIKE ?))',
					[...$ts[1], ...$ts[1], $pattern],
				];
			}

			$terms[$kind][] = ['ts' => $ts, 'pred' => $pred, 'phrase' => $isPhrase];
			if ($kind !== 'excluded') {
				$words[] = $text;
			}
		}

		/** @var list<array{0: string, 1: list<string>}> $required */
		$required = [];
		/** @var list<array{0: string, 1: list<string>}> $requiredTs */
		$requiredTs = [];
		foreach ($terms['required'] as $term) {
			$requiredTs[] = $term['ts'];
			$required[] = $this->nonEmptyOr($term['ts'], $term['pred']);
		}
		$optional = array_column($terms['optional'], 'pred');
		$excluded = array_column($terms['excluded'], 'ts');

		// A query made only of exclusions would scan the whole table and match nearly everything.
		if ($required !== [] && $requiredTs !== [] && $optional !== []) {
			$reqTs = $this->join($requiredTs, '||');
			$req = $this->join($required, 'AND');
			$opt = $this->join($optional, 'OR');
			$base = [
				'((numnode(' . $reqTs[0] . ') > 0 AND ' . $req[0] . ') OR (numnode(' . $reqTs[0] . ') = 0 AND ' . $opt[0] . '))',
				[...$reqTs[1], ...$req[1], ...$reqTs[1], ...$opt[1]],
			];
		} elseif ($required !== []) {
			$base = $this->join($required, 'AND');
		} elseif ($optional !== []) {
			$base = $this->join($optional, 'OR');
		} else {
			return null;
		}

		/** @var list<array{0: string, 1: list<string>}> $positiveTs */
		$positiveTs = array_merge($requiredTs, array_column($terms['optional'], 'ts'));
		/** @var list<array{0: string, 1: list<string>}> $positivePreds */
		$positivePreds = $required;
		foreach ($terms['optional'] as $term) {
			$positivePreds[] = $this->nonEmptyOr($term['ts'], $term['pred']);
		}
		if ($positiveTs === [] || $positivePreds === []) {
			return null; // unreachable: $base above guarantees a positive term
		}
		$rank = $this->join($positiveTs, '||');
		$all = $this->join($positivePreds, 'AND');

		// Guard against queries made only of required stopwords, where every nonEmptyOr() folds to TRUE.
		$match = ['(numnode(' . $rank[0] . ') > 0 AND ' . $base[0] . ')', [...$rank[1], ...$base[1]]];
		if ($excluded !== [] && $filterWeights === null) {
			$none = $this->join($excluded, '||');
			$match = ['(' . $match[0] . ' AND NOT (d.tsv @@ ' . $none[0] . '))', [...$match[1], ...$none[1]]];
		} elseif ($excluded !== []) {
			// Exclusions only apply within the requested fields too.
			/** @var list<array{0: string, 1: list<string>}> $exclusions */
			$exclusions = [];
			foreach ($terms['excluded'] as $term) {
				[$tsSql, $tsParams] = $term['ts'];
				$exclusions[] = $term['phrase']
					? ['ts_filter(d.tsv, CAST(? AS "char"[])) @@ ' . $tsSql, [$filterWeights, ...$tsParams]]
					: ['d.tsv @@ ' . $tsSql, $tsParams];
			}
			if ($exclusions !== []) {
				[$noneSql, $noneParams] = $this->join($exclusions, 'OR');
				$match = ['(' . $match[0] . ' AND NOT (' . $noneSql . '))', [...$match[1], ...$noneParams]];
			}
		}

		return new ParsedQuery($match[0], $match[1], $rank[0], $rank[1], $all[0], $all[1], implode(' ', $words), $positiveTs, $plainWordsOnly);
	}

	/**
	 * tsquery text for one word: the word itself, or, when it contains punctuation or
	 * letter/digit boundaries ("final.pdf", "rapor_2025"), either the whole word or its parts
	 * in sequence. The whole form still matches host names and e-mail addresses in content;
	 * the parts match the split copy of titles.
	 */
	/**
	 * @param list<string> $alternatives typo corrections and accent variants, prefix-matched
	 * @param string $weights tsquery weight labels restricting the fields ("A", "AD"), '' for all
	 * @param list<string> $synonymForms tsquery text from synonymForms(), ORed in as they are
	 */
	private function wordQuery(string $word, bool $prefix, array $alternatives = [], string $weights = '', array $synonymForms = []): string {
		$suffix = $prefix ? ':*' . $weights : ($weights === '' ? '' : ':' . $weights);
		$forms = [$this->literal($word) . $suffix];

		$split = trim((string)preg_replace(array_keys(self::SPLIT_PATTERNS), array_values(self::SPLIT_PATTERNS), $word));
		$parts = preg_split('/\s+/u', $split, -1, PREG_SPLIT_NO_EMPTY) ?: [];
		if (count($parts) >= 2) {
			$forms[] = implode(' <-> ', array_map(fn (string $p): string => $this->literal($p) . $suffix, $parts));
		}
		foreach ($alternatives as $alternative) {
			$forms[] = $this->literal($alternative) . ':*' . $weights;
		}
		array_push($forms, ...$synonymForms);

		return count($forms) === 1 ? $forms[0] : '(' . implode(') | (', $forms) . ')';
	}

	/**
	 * tsquery text for each synonym: one word, or the words of a phrase joined with <->.
	 * Words of MIN_SYNONYM_PREFIX_LENGTH letters or more are prefix-matched. Turkish gets
	 * the same dotted/dotless I mapping as typed words.
	 *
	 * @param list<string> $synonyms
	 * @return list<string>
	 */
	private function synonymForms(array $synonyms, string $language, string $weights): array {
		$forms = [];
		foreach ($synonyms as $synonym) {
			$synonym = $this->cleanInput($synonym);
			if ($language === 'turkish') {
				$synonym = strtr($synonym, ['I' => 'ı', 'İ' => 'i']);
			}
			$words = [];
			foreach (preg_split('/\s+/u', $synonym, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
				$word = $this->trimTerm($word);
				if ($word === '') {
					continue;
				}
				$suffix = mb_strlen($word) >= self::MIN_SYNONYM_PREFIX_LENGTH ? ':*' . $weights : ($weights === '' ? '' : ':' . $weights);
				$words[] = $this->literal($word) . $suffix;
			}
			if ($words !== []) {
				$forms[] = implode(' <-> ', $words);
			}
		}
		return $forms;
	}

	/** @return list<array<int, string>> regex matches: [1] phrase operator, [2] phrase, [3] word operator, [4] word */
	private function tokenize(string $search, string $language): array {
		$search = $this->cleanInput($search);
		if ($language === 'turkish') {
			// Same dotted/dotless I mapping as the indexed text (see SchemaService::normalized()).
			$search = strtr($search, ['I' => 'ı', 'İ' => 'i']);
		}
		preg_match_all('/([+-]?)"([^"]*)"?|([+-]?)(\S+)/u', $search, $matches, PREG_SET_ORDER);
		return $matches;
	}

	private function cleanInput(string $text): string {
		// Strip NUL and non-whitespace control characters; keep \t, \n, \r as token separators.
		return (string)preg_replace('/[^\P{Cc}\t\n\r]+/u', '', mb_scrub($text, 'UTF-8'));
	}

	/**
	 * Skip a predicate when its tsquery has no lexemes (e.g. a stopword), so it does not
	 * force AND-expressions like required terms or all_match to false.
	 *
	 * @param array{0: string, 1: list<string>} $ts
	 * @param array{0: string, 1: list<string>} $pred
	 * @return array{0: string, 1: list<string>}
	 */
	private function nonEmptyOr(array $ts, array $pred): array {
		return ['(numnode(' . $ts[0] . ') = 0 OR ' . $pred[0] . ')', [...$ts[1], ...$pred[1]]];
	}

	/**
	 * @param non-empty-list<array{0: string, 1: list<string>}> $terms
	 * @return array{0: string, 1: list<string>}
	 */
	private function join(array $terms, string $operator): array {
		if (count($terms) === 1) {
			return $terms[0];
		}
		$params = [];
		foreach ($terms as $term) {
			array_push($params, ...$term[1]);
		}
		return ['(' . implode(" $operator ", array_column($terms, 0)) . ')', $params];
	}

	/** Quote a word as a tsquery literal: o'brien -> 'o''brien' */
	private function literal(string $word): string {
		return "'" . str_replace(['\\', "'"], ['\\\\', "''"], $word) . "'";
	}

	private function trimTerm(string $term): string {
		// Drop punctuation at the edges ("word," or "(word)"), keep inner characters (e-mail, o'brien).
		$term = trim((string)preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $term));
		return mb_substr($term, 0, self::MAX_TERM_LENGTH);
	}
}
