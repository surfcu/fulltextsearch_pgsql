<?php

declare(strict_types=1);

namespace OCA\FullTextSearch_PgSql\Tools;

use InvalidArgumentException;

/**
 * The synonyms setting: one group of equivalent terms per line, separated by commas.
 *
 *   betonarme, BA
 *   yangın merdiveni, YM
 *   # comment lines and blank lines are allowed
 *
 * A search for any term of a group also finds the others. Terms are matched without regard
 * to case or accents (the same folding as typo correction), so "YANGIN" and "yangin" both
 * find the group of "yangın". A term may be several words: it then matches as a phrase.
 */
final class Synonyms {

	public const MAX_BYTES = 65536;
	public const MAX_GROUPS = 1000;
	public const MAX_GROUP_TERMS = 20;
	public const MAX_TERM_LENGTH = 100;
	public const MAX_TERM_WORDS = 6;
	/** Terms ORed in for one search term at most, when it belongs to several groups. */
	public const MAX_EXPANSIONS = 20;

	/**
	 * Validate the setting and return it normalised: terms trimmed, inner spaces collapsed,
	 * duplicates dropped, ", " between terms; comment lines kept, blank lines dropped.
	 *
	 * @param string|list<mixed> $value the text, or its lines
	 * @throws InvalidArgumentException naming the offending line
	 */
	public static function normalize(string|array $value): string {
		if (is_array($value)) {
			$rawLines = [];
			foreach ($value as $index => $line) {
				if (!is_string($line)) {
					throw new InvalidArgumentException(sprintf('synonyms line %d: must be a string', $index + 1));
				}
				$rawLines[] = $line;
			}
			$text = implode("\n", $rawLines);
		} else {
			$text = $value;
		}
		if (strlen($text) > self::MAX_BYTES) {
			throw new InvalidArgumentException('synonyms must be at most ' . self::MAX_BYTES . ' bytes');
		}
		if (!mb_check_encoding($text, 'UTF-8')) {
			throw new InvalidArgumentException('synonyms must be valid UTF-8');
		}

		$lines = [];
		$groups = 0;
		foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $number => $line) {
			// Control characters (other than the line breaks already split on) are dropped.
			$line = trim((string)preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $line));
			if ($line === '') {
				continue;
			}
			if (str_starts_with($line, '#')) {
				$lines[] = $line;
				continue;
			}
			$terms = [];
			foreach (explode(',', $line) as $term) {
				$term = trim((string)preg_replace('/\s+/u', ' ', $term));
				if ($term === '') {
					continue;
				}
				if (preg_match('/[\p{L}\p{N}]/u', $term) !== 1) {
					throw new InvalidArgumentException(sprintf('synonyms line %d: "%s" has no letters or digits', $number + 1, $term));
				}
				if (mb_strlen($term) > self::MAX_TERM_LENGTH) {
					throw new InvalidArgumentException(sprintf('synonyms line %d: a term is longer than %d characters', $number + 1, self::MAX_TERM_LENGTH));
				}
				if (count(explode(' ', $term)) > self::MAX_TERM_WORDS) {
					throw new InvalidArgumentException(sprintf('synonyms line %d: "%s" has more than %d words', $number + 1, $term, self::MAX_TERM_WORDS));
				}
				$terms[self::key($term)] ??= $term;
			}
			if (count($terms) < 2) {
				throw new InvalidArgumentException(sprintf('synonyms line %d: a group needs at least two different terms, separated by commas', $number + 1));
			}
			if (count($terms) > self::MAX_GROUP_TERMS) {
				throw new InvalidArgumentException(sprintf('synonyms line %d: a group has at most %d terms', $number + 1, self::MAX_GROUP_TERMS));
			}
			if (++$groups > self::MAX_GROUPS) {
				throw new InvalidArgumentException('synonyms has at most ' . self::MAX_GROUPS . ' groups');
			}
			$lines[] = implode(', ', $terms);
		}
		return implode("\n", $lines);
	}

	/**
	 * For each term, the other terms of every group it belongs to.
	 *
	 * @return array<array-key, list<string>> key() of a term => the other terms, as written
	 */
	public static function map(string $normalized): array {
		$map = [];
		foreach (explode("\n", $normalized) as $line) {
			if ($line === '' || str_starts_with($line, '#')) {
				continue;
			}
			$terms = [];
			foreach (explode(', ', $line) as $term) {
				$terms[self::key($term)] = $term;
			}
			foreach (array_keys($terms) as $key) {
				foreach ($terms as $otherKey => $other) {
					if ($otherKey !== $key && !in_array($other, $map[$key] ?? [], true) && count($map[$key] ?? []) < self::MAX_EXPANSIONS) {
						$map[$key][] = $other;
					}
				}
			}
		}
		return $map;
	}

	/** How a term is looked up: lowercase, accents folded, single spaces. */
	public static function key(string $term): string {
		$term = trim((string)preg_replace('/\s+/u', ' ', $term));
		return Fold::fold(Fold::lowercase($term));
	}
}
