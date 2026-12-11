<?php

declare(strict_types=1);

namespace OCA\FullTextSearch_PgSql\Service;

use Generator;
use OCA\FullTextSearch_PgSql\Model\ExtractedContent;
use XMLReader;
use ZipArchive;

/**
 * Text from the zip-based office formats: OpenDocument (odt, ods, odp and their templates),
 * Office Open XML (docx, xlsx, pptx, their macro-enabled and template variants) and EPUB
 * e-books, whose XHTML chapters are read in the reading order of the package's spine.
 *
 * The XML is read node by node rather than tag-stripped. Word, Excel and PowerPoint split a
 * single word into several runs whenever part of it was edited, spell-checked or formatted
 * (`<w:t>hippo</w:t></w:r><w:r><w:t>potamus</w:t>`), so a break is only added where a
 * paragraph, cell or line ends, never between runs. Each format names the elements that
 * hold text and the ones to leave out: deleted tracked changes, field codes, formulas, the
 * shared-string indexes stored in spreadsheet cells.
 */
class OfficeExtractor {

	/** Uncompressed bytes read from any one entry, whatever its size (zip bombs, huge sheets). */
	private const MAX_ENTRY_BYTES = 32 * 1024 * 1024;
	/** Total uncompressed bytes read across all matching entries of one office file. */
	private const MAX_TOTAL_BYTES = 128 * 1024 * 1024;
	/** Maximum matching XML entries read from one office file. */
	private const MAX_ENTRIES = 2000;

	/**
	 * Per format, in reading order: the entries holding text and how to read them. The main
	 * body comes first, so it survives truncation at max_content_size.
	 *
	 * Rule keys (element local names):
	 *  - text:        collect text only inside these; absent = every text node
	 *  - breaks:      their end separates words (paragraph, cell, line break)
	 *  - startBreaks: their start separates words (inline annotations, footnotes)
	 *  - spaces:      empty elements standing for a space (tab, ODF's <text:s/>)
	 *  - skip:        whole subtrees left out
	 *  - attrs:       element => attribute whose value is text (sheet names)
	 *  - cells:       spreadsheet cells, where <v> holds a shared-string index for t="s"
	 *  - whitespace:  whitespace between elements separates words; runs of it are collapsed
	 *                 as they are read, so indentation does not use up the text budget
	 *
	 * @var array<string, list<array{0: string, 1: 'WORD'|'DRAWING'|array<string, mixed>}>>
	 */
	private const FORMATS = [
		'odf' => [
			['#^content\.xml$#', [
				'breaks' => ['p', 'h', 'line-break', 'table-cell', 'list-item', 'note-citation', 'annotation', 'annotation-end', 'note'],
				'startBreaks' => ['annotation', 'note'],
				'spaces' => ['s', 'tab'],
				// Deleted text kept for change tracking; annotation author and date.
				'skip' => ['tracked-changes', 'creator', 'date', 'sequence-decls', 'automatic-styles', 'font-face-decls'],
			]],
			['#^styles\.xml$#', [
				'text' => ['header', 'header-left', 'header-first', 'footer', 'footer-left', 'footer-first'],
				'breaks' => ['p', 'h', 'line-break', 'table-cell', 'list-item', 'note-citation', 'annotation', 'annotation-end', 'note', 'header', 'header-left', 'header-first', 'footer', 'footer-left', 'footer-first'],
				'startBreaks' => ['annotation', 'note'],
				'spaces' => ['s', 'tab'],
				'skip' => ['tracked-changes', 'creator', 'date', 'styles', 'automatic-styles', 'font-face-decls'],
			]],
		],
		'docx' => [
			['#^word/document\d*\.xml$#', 'WORD'],
			['#^word/(footnotes|endnotes)\.xml$#', 'WORD'],
			['#^word/(header|footer)\d*\.xml$#', 'WORD'],
			['#^word/comments(Extended)?\.xml$#', 'WORD'],
			['#^word/diagrams/data\d+\.xml$#', 'DRAWING'],
		],
		'xlsx' => [
			['#^xl/sharedStrings\.xml$#', [
				'text' => ['t'],
				'breaks' => ['si'],
				// Phonetic guides (furigana) repeat the text in another script.
				'skip' => ['rPh', 'phoneticPr'],
			]],
			['#^xl/workbook\.xml$#', [
				'text' => [],
				'attrs' => ['sheet' => 'name'],
			]],
			['#^xl/worksheets/sheet\d+\.xml$#', [
				'text' => ['v', 't'],
				'breaks' => ['c'],
				'skip' => ['f', 'rPh'],
				'cells' => true,
			]],
			['#^xl/comments\d*\.xml$#', [
				'text' => ['t'],
				'breaks' => ['comment', 'si'],
				'skip' => ['authors'],
			]],
			['#^xl/threadedComments/threadedComment\d*\.xml$#', [
				'text' => ['text'],
				'breaks' => ['threadedComment'],
			]],
			// Text boxes and shapes, SmartArt.
			['#^xl/drawings/drawing\d+\.xml$#', 'DRAWING'],
			['#^xl/diagrams/data\d+\.xml$#', 'DRAWING'],
		],
		'pptx' => [
			['#^ppt/slides/slide\d+\.xml$#', 'DRAWING'],
			['#^ppt/notesSlides/notesSlide\d+\.xml$#', 'DRAWING'],
			['#^ppt/diagrams/data\d+\.xml$#', 'DRAWING'],
			['#^ppt/comments/(comment|modernComment_)[^/]*\.xml$#', [
				'text' => ['text', 't'],
				'breaks' => ['cm', 'p'],
			]],
		],
		// Block elements start and end a line, so text before a nested one stays apart. Inline
		// elements (span, em, a) do not break, so words they split stay whole, but the
		// whitespace between two of them separates words; ruby annotations repeat the base
		// text in another script.
		'epub' => [
			['#\.x?html?$#i', [
				'breaks' => self::XHTML_BLOCKS,
				'startBreaks' => self::XHTML_BLOCKS,
				'skip' => ['head', 'script', 'style', 'rt', 'rp'],
				'whitespace' => true,
			]],
		],
	];

	private const XHTML_BLOCKS = ['p', 'div', 'td', 'th', 'li', 'ul', 'ol', 'table', 'tr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
		'header', 'footer', 'section', 'article', 'blockquote', 'pre', 'aside', 'nav', 'main', 'figure',
		'figcaption', 'caption', 'dt', 'dd', 'br', 'hr'];

	/** Bytes read from an EPUB's META-INF/container.xml and from its package document. */
	private const MAX_PACKAGE_BYTES = 4 * 1024 * 1024;
	/**
	 * Media types of the spine items read as chapters. Fixed-layout and comic books put
	 * images in the spine; some tools leave the type out.
	 */
	private const EPUB_CHAPTER_TYPES = ['', 'application/xhtml+xml', 'text/html', 'application/xml', 'text/xml', 'text/x-oeb1-document'];

	/**
	 * HTML entity => its character reference, as resolved so far; XML's own entities stay.
	 *
	 * @var array<string, string>
	 */
	private static array $entityReferences = ['&amp;' => '&amp;', '&lt;' => '&lt;', '&gt;' => '&gt;', '&quot;' => '&quot;', '&apos;' => '&apos;'];

	/**
	 * WordprocessingML: text sits in <w:t>; <w:delText>, <w:instrText> are left out by
	 * omission. Text boxes and shapes are written twice, as DrawingML and again inside
	 * <mc:Fallback> as VML for old readers: the fallback copy is skipped.
	 */
	private const WORD = [
		'text' => ['t'],
		'breaks' => ['p', 'br', 'cr', 'tc'],
		'spaces' => ['tab', 'ptab'],
		'skip' => ['Fallback'],
	];

	/** DrawingML (slides, notes, drawings, SmartArt): text sits in <a:t>. */
	private const DRAWING = [
		'text' => ['t'],
		'breaks' => ['p', 'br', 'tc'],
		'skip' => ['Fallback'],
	];

	/** Cell types whose <v> is not text to index: shared-string index, boolean, error. */
	private const CELL_TYPES_WITHOUT_TEXT = ['s', 'b', 'e'];

	/**
	 * @param int $textBudget stop reading once this many bytes of text are collected
	 * @return ExtractedContent|null null when the zip is not a supported office document
	 */
	public function extract(ZipArchive $zip, int $textBudget): ?ExtractedContent {
		$names = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$names[] = (string)$zip->getNameIndex($i);
		}

		$format = $this->format($names);
		if ($format === null) {
			return null;
		}

		$parts = [];
		$length = 0;
		$totalBytes = 0;
		$entriesRead = 0;
		$truncated = false;
		$spine = $format === 'epub' ? $this->epubSpine($zip, $names) : [];
		foreach (self::FORMATS[$format] as [$pattern, $rule]) {
			$matching = array_values(array_filter($names, static fn (string $n): bool => (bool)preg_match($pattern, $n)));
			// slide2 before slide10, sheet2 before sheet10.
			natsort($matching);
			// An e-book's spine first, in reading order; chapters it leaves out still follow.
			$matching = array_unique([...$spine, ...$matching]);
			foreach ($matching as $name) {
				if ($length >= $textBudget) {
					break 2;
				}
				if ($entriesRead >= self::MAX_ENTRIES || $totalBytes >= self::MAX_TOTAL_BYTES) {
					$truncated = true;
					break 2;
				}
				$entriesRead++;
				$stat = $zip->statName($name);
				$size = is_array($stat) ? (int)$stat['size'] : 0;
				$limit = min(self::MAX_ENTRY_BYTES, self::MAX_TOTAL_BYTES - $totalBytes);
				$xml = $zip->getFromName($name, min(max($size, 1), $limit));
				if (!is_string($xml) || $xml === '') {
					continue;
				}
				$totalBytes += strlen($xml);
				$truncated = $truncated || $size > $limit || strlen($xml) > $limit;
				if ($format === 'epub') {
					$xml = $this->numericEntities($xml);
				}
				$text = $this->readXml($xml, $this->rule($rule), $textBudget - $length);
				if ($text !== '') {
					$parts[] = $text;
					$length += strlen($text) + 1;
				}
			}
		}

		return new ExtractedContent(
			implode("\n", $parts),
			$truncated ? 'office document part larger than ' . intdiv(self::MAX_ENTRY_BYTES, 1024 * 1024) . ' MB, content partially indexed' : null
		);
	}

	/**
	 * The chapters of an EPUB in the reading order of its spine, so the beginning of a book
	 * survives truncation at max_content_size. The package document (.opf) that lists them is
	 * named by META-INF/container.xml; when it cannot be read, the result is empty and the
	 * chapters are read in name order.
	 *
	 * @param list<string> $names
	 * @return list<string>
	 */
	private function epubSpine(ZipArchive $zip, array $names): array {
		$opfPath = '';
		$container = $zip->getFromName('META-INF/container.xml', self::MAX_PACKAGE_BYTES);
		foreach ($this->elements(is_string($container) ? $container : '') as $name => $reader) {
			if ($name === 'rootfile') {
				$opfPath = (string)$reader->getAttribute('full-path');
				break;
			}
		}
		$opf = $opfPath !== '' ? $zip->getFromName($opfPath, self::MAX_PACKAGE_BYTES) : false;
		if (!is_string($opf)) {
			return [];
		}

		$manifest = [];
		$spine = [];
		foreach ($this->elements($opf) as $name => $reader) {
			if ($name === 'item') {
				$id = (string)$reader->getAttribute('id');
				$href = (string)$reader->getAttribute('href');
				$type = strtolower((string)$reader->getAttribute('media-type'));
				if ($id !== '' && $href !== '' && in_array($type, self::EPUB_CHAPTER_TYPES, true)) {
					$manifest[$id] = $href;
				}
			} elseif ($name === 'itemref') {
				$spine[] = (string)$reader->getAttribute('idref');
			}
		}

		// Readers on case-insensitive file systems open Ch1.xhtml for ch1.xhtml.
		$lowercase = [];
		foreach ($names as $name) {
			$lowercase[strtolower($name)] ??= $name;
		}
		$entries = array_combine($names, $names) + $lowercase;
		$ordered = [];
		foreach ($spine as $idref) {
			$path = isset($manifest[$idref]) ? $this->resolvePath(dirname($opfPath), $manifest[$idref]) : '';
			$entry = $entries[$path] ?? $entries[strtolower($path)] ?? null;
			if ($entry !== null) {
				$ordered[] = $entry;
			}
		}
		return $ordered;
	}

	/** A manifest href, relative to the package document's directory, as a zip entry name. */
	private function resolvePath(string $dir, string $href): string {
		$segments = [];
		foreach (explode('/', $dir . '/' . rawurldecode(explode('#', $href, 2)[0])) as $segment) {
			if ($segment === '..') {
				array_pop($segments);
			} elseif ($segment !== '' && $segment !== '.') {
				$segments[] = $segment;
			}
		}
		return implode('/', $segments);
	}

	/**
	 * The elements of a small XML document, as local name => the reader positioned on them.
	 *
	 * @return Generator<string, XMLReader>
	 */
	private function elements(string $xml): Generator {
		if ($xml === '') {
			return;
		}
		$previous = libxml_use_internal_errors(true);
		$reader = new XMLReader();
		try {
			// No network, no external entities: e-books come from users.
			if ($reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
				while ($reader->read()) {
					if ($reader->nodeType === XMLReader::ELEMENT) {
						yield $this->localName($reader) => $reader;
					}
				}
			}
		} finally {
			// Also when the caller stops early (break ends the generator here).
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
	}

	/**
	 * XHTML chapters use HTML entities (&nbsp;, &mdash;) that XML does not define without the
	 * DTD, and the reader would stop at the first one: they become character references.
	 */
	private function numericEntities(string $xml): string {
		if (!str_contains($xml, '&')) {
			return $xml;
		}
		return preg_replace_callback('/&[A-Za-z][A-Za-z0-9]{1,31};/', static function (array $m): string {
			if (isset(self::$entityReferences[$m[0]])) {
				return self::$entityReferences[$m[0]];
			}
			$decoded = html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
			// Unknown names are not remembered: only HTML's finite set of entities is.
			return $decoded === $m[0]
				? $m[0]
				: self::$entityReferences[$m[0]] = mb_encode_numericentity($decoded, [0, 0x10FFFF, 0, 0x10FFFF], 'UTF-8');
		}, $xml) ?? $xml;
	}

	/** @param list<string> $names */
	private function format(array $names): ?string {
		foreach ($names as $name) {
			if ($name === 'content.xml') {
				return 'odf';
			}
		}
		if (in_array('META-INF/container.xml', $names, true)) {
			return 'epub';
		}
		foreach ($names as $name) {
			if (str_starts_with($name, 'word/')) {
				return 'docx';
			}
			if (str_starts_with($name, 'xl/')) {
				return 'xlsx';
			}
			if (str_starts_with($name, 'ppt/')) {
				return 'pptx';
			}
		}
		return null;
	}

	/**
	 * @param string|array<string, mixed> $rule
	 * @return array{text: ?list<string>, breaks: list<string>, startBreaks: list<string>, spaces: list<string>, skip: list<string>, attrs: array<string, string>, cells: bool, whitespace: bool}
	 */
	private function rule(string|array $rule): array {
		if (is_string($rule)) {
			$rule = $rule === 'WORD' ? self::WORD : self::DRAWING;
		}
		/** @var array{text?: list<string>, breaks?: list<string>, startBreaks?: list<string>, spaces?: list<string>, skip?: list<string>, attrs?: array<string, string>, cells?: bool, whitespace?: bool} $rule */
		return [
			'text' => $rule['text'] ?? null,
			'breaks' => $rule['breaks'] ?? [],
			'startBreaks' => $rule['startBreaks'] ?? [],
			'spaces' => $rule['spaces'] ?? [],
			'skip' => $rule['skip'] ?? [],
			'attrs' => $rule['attrs'] ?? [],
			'cells' => $rule['cells'] ?? false,
			'whitespace' => $rule['whitespace'] ?? false,
		];
	}

	/**
	 * @param array{text: ?list<string>, breaks: list<string>, startBreaks: list<string>, spaces: list<string>, skip: list<string>, attrs: array<string, string>, cells: bool, whitespace: bool} $rule
	 */
	private function readXml(string $xml, array $rule, int $budget): string {
		$previous = libxml_use_internal_errors(true);
		$reader = new XMLReader();
		// No network, no external entities: office files come from users.
		if (!$reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
			libxml_use_internal_errors($previous);
			return '';
		}

		$out = '';
		$skipDepth = null;
		$inText = 0;
		$cellHasText = true;
		$textOnly = $rule['text'] !== null;

		try {
			// read() fails at the first malformed or truncated spot: what came before is kept.
			while ($reader->read()) {
				$type = $reader->nodeType;

				if ($type === XMLReader::ELEMENT) {
					$name = $this->localName($reader);
					$empty = $reader->isEmptyElement;
					if ($skipDepth !== null) {
						continue;
					}
					if (in_array($name, $rule['skip'], true)
						|| ($rule['cells'] && $name === 'v' && !$cellHasText)) {
						if (!$empty) {
							$skipDepth = $reader->depth;
						}
						continue;
					}
					if ($rule['cells'] && $name === 'c') {
						$cellHasText = !in_array((string)$reader->getAttribute('t'), self::CELL_TYPES_WITHOUT_TEXT, true);
					}
					if (isset($rule['attrs'][$name])) {
						$value = $reader->getAttribute($rule['attrs'][$name]);
						if ($value !== null && $value !== '') {
							$out .= $value . "\n";
						}
					}
					if (in_array($name, $rule['spaces'], true)) {
						$out .= ' ';
					}
					if ($empty) {
						if (in_array($name, $rule['breaks'], true) || in_array($name, $rule['startBreaks'], true)) {
							$out .= "\n";
						}
					} else {
						if (in_array($name, $rule['startBreaks'], true)) {
							$out .= "\n";
						}
						if ($textOnly && in_array($name, (array)$rule['text'], true)) {
							$inText++;
						}
					}
				} elseif ($type === XMLReader::END_ELEMENT) {
					if ($skipDepth !== null) {
						if ($reader->depth === $skipDepth) {
							$skipDepth = null;
						}
						continue;
					}
					$name = $this->localName($reader);
					if ($textOnly && $inText > 0 && in_array($name, (array)$rule['text'], true)) {
						$inText--;
					}
					if (in_array($name, $rule['breaks'], true)) {
						$out .= "\n";
						if (strlen($out) >= $budget) {
							break;
						}
					}
				} elseif ($skipDepth === null
					&& ($type === XMLReader::TEXT || $type === XMLReader::CDATA || $type === XMLReader::SIGNIFICANT_WHITESPACE
						|| ($rule['whitespace'] && $type === XMLReader::WHITESPACE))
					&& (!$textOnly || $inText > 0)) {
					// A soft hyphen (U+00AD) marks where a word may break; PostgreSQL's parser
					// would split the word there.
					$value = str_replace("\u{AD}", '', $reader->value);
					if ($rule['whitespace']) {
						$value = (string)preg_replace('/[ \t\r\n]+/', ' ', $value);
						if (str_starts_with($value, ' ') && in_array(substr($out, -1), ['', ' ', "\n"], true)) {
							$value = substr($value, 1);
						}
					}
					$out .= $value;
				}
			}
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}

		return trim($out);
	}

	/**
	 * The element name without its prefix. libxml already strips declared prefixes; an
	 * undeclared one (sloppy generators) stays in localName as "w:t".
	 */
	private function localName(XMLReader $reader): string {
		$name = $reader->localName;
		$colon = strrpos($name, ':');
		return $colon === false ? $name : substr($name, $colon + 1);
	}
}
