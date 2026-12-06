<?php

declare(strict_types=1);

namespace OCA\FullTextSearch_PgSql\Service;

use Throwable;

/**
 * The text of an ASCII DXF drawing: what a person reads on the sheet, without the geometry.
 *
 * A DXF file is a list of (group code, value) pairs, one per line. This reads them as a
 * stream, so a drawing of any size is read in constant memory and reading stops once enough
 * text for max_content_size has been found. Kept:
 *  - TEXT, MTEXT and ARCALIGNEDTEXT, with MTEXT formatting codes (\P, \f…;, {…}) removed,
 *  - ATTRIB values (title-block fields such as project name and sheet number),
 *  - dimension text the drafter typed (not the measured value), multileader text, table cells,
 *  - text inside named block definitions (labels drawn in a title block),
 *  - layout names (sheet tabs) and layer names.
 * Text inside anonymous blocks (*D dimensions, *U dynamic block copies, *T tables, …) is left
 * out: it repeats the measured value or text already taken from the entity itself. A string
 * repeated across the drawing, such as a room tag, is kept once.
 *
 * Strings are UTF-8 from AutoCAD 2007 (AC1021) on; older files use the code page named in
 * $DWGCODEPAGE. \U+XXXX and \M+NXXXX escapes and the %%c, %%d, %%p symbols are decoded.
 */
class DxfExtractor {

	public const BINARY_SENTINEL = "AutoCAD Binary DXF\r\n\x1a\0";

	/** A line longer than this is cut; DXF itself limits strings to a few kilobytes. */
	private const MAX_LINE = 65536;
	private const MAX_NAMES = 2000;
	private const MAX_SEEN = 200000;
	/** First version whose strings are UTF-8 (AutoCAD 2007). */
	private const UTF8_VERSION = 'AC1021';

	private const TEXT_ENTITIES = ['TEXT', 'ATTRIB', 'ARCALIGNEDTEXT'];
	private const MTEXT_ENTITIES = ['MTEXT', 'DIMENSION', 'MULTILEADER', 'MLEADER', 'ACAD_TABLE'];
	/** Layers every drawing has; their names say nothing about it. */
	private const SKIPPED_LAYERS = ['0', 'defpoints'];

	/** \M+N: the code page of a double-byte character, by N. */
	private const MIF_ENCODINGS = [1 => 'SJIS-win', 2 => 'BIG-5', 3 => 'UHC', 5 => 'CP936'];

	private string $version = '';
	private ?string $codepage = null;

	/** True when $head, the start of a file, is an ASCII DXF drawing. */
	public static function isAsciiDxf(string $head): bool {
		if (str_starts_with($head, "\xEF\xBB\xBF")) {
			$head = substr($head, 3);
		}
		// Optional 999 comments, then the first section.
		return preg_match('/\A[ \t\r\n]*(?:999\r?\n[^\r\n]*\r?\n[ \t]*)*0\r?\n[ \t]*SECTION[ \t]*\r?\n/', $head) === 1;
	}

	public static function isBinaryDxf(string $head): bool {
		return str_starts_with($head, self::BINARY_SENTINEL);
	}

	/**
	 * @param resource $stream an ASCII DXF file, read from its current position
	 * @param int $limit stop once this many bytes of text have been collected
	 * @return array{0: string, 1: ?string} the text, one string per line, and a warning
	 */
	public function extract($stream, int $limit): array {
		$this->version = '';
		$this->codepage = null;

		$entityText = [];
		$entityBytes = 0;
		$blockText = [];
		$blockBytes = 0;
		$layers = [];
		$layouts = [];
		/** @var array<string, true> $seen */
		$seen = [];
		$damaged = false;

		$section = '';
		$headerVariable = '';
		$inBlock = false;
		$anonymousBlock = false;
		$type = '';
		/** @var array<int, list<string>> $fields */
		$fields = [];

		$flush = function () use (&$type, &$fields, &$section, &$inBlock, &$anonymousBlock, &$entityText, &$entityBytes, &$blockText, &$blockBytes, &$layers, &$layouts, &$seen, $limit): void {
			if ($type === '') {
				return;
			}
			if ($section === 'BLOCKS' && $type === 'BLOCK') {
				$inBlock = true;
				$anonymousBlock = str_starts_with($fields[2][0] ?? '', '*');
			} elseif ($section === 'BLOCKS' && $type === 'ENDBLK') {
				$inBlock = false;
				$anonymousBlock = false;
			} elseif ($section === 'TABLES' && $type === 'LAYER') {
				$name = $this->plain($fields[2][0] ?? '', false);
				if ($name !== '' && !in_array(mb_strtolower($name, 'UTF-8'), self::SKIPPED_LAYERS, true) && count($layers) < self::MAX_NAMES) {
					$layers[$name] = true;
				}
			} elseif ($section === 'OBJECTS' && $type === 'LAYOUT') {
				// The first group 1 is the page setup name, the last the layout's own name.
				$names = $fields[1] ?? [];
				$name = $this->plain($names === [] ? '' : $names[count($names) - 1], false);
				if ($name !== '' && strcasecmp($name, 'Model') !== 0 && count($layouts) < self::MAX_NAMES) {
					$layouts[$name] = true;
				}
			} elseif (($section === 'ENTITIES' || ($section === 'BLOCKS' && $inBlock && !$anonymousBlock))) {
				foreach ($this->entityStrings($type, $fields) as $text) {
					if ($text === '' || isset($seen[$text])) {
						continue;
					}
					if (count($seen) < self::MAX_SEEN) {
						$seen[$text] = true;
					}
					if ($section === 'ENTITIES') {
						$entityText[] = $text;
						$entityBytes += strlen($text) + 1;
					} elseif ($blockBytes < $limit) {
						$blockText[] = $text;
						$blockBytes += strlen($text) + 1;
					}
				}
			}
			$type = '';
			$fields = [];
		};

		while (true) {
			$codeLine = $this->readLine($stream);
			if ($codeLine === null) {
				break;
			}
			$code = trim($codeLine);
			if ($code === '' && feof($stream)) {
				break;
			}
			$value = $this->readLine($stream);
			if ($value === null || preg_match('/\A-?\d{1,4}\z/', $code) !== 1) {
				$damaged = true;
				break;
			}
			$code = (int)$code;

			if ($code === 0) {
				$flush();
				$value = trim($value);
				if ($value === 'EOF') {
					break;
				}
				if ($value === 'ENDSEC') {
					$section = '';
					continue;
				}
				if ($value === 'SECTION') {
					$section = '?';
					continue;
				}
				$type = $value;
				if ($section === 'ENTITIES' && $entityBytes >= $limit) {
					break; // enough text; the rest of the drawing is not read
				}
				continue;
			}

			if ($section === '?') {
				if ($code === 2) {
					$section = strtoupper(trim($value));
				}
				continue;
			}
			if ($section === 'HEADER') {
				if ($code === 9) {
					$headerVariable = trim($value);
				} elseif ($headerVariable === '$ACADVER' && $code === 1) {
					$this->version = strtoupper(trim($value));
				} elseif ($headerVariable === '$DWGCODEPAGE' && $code === 3) {
					$this->codepage = $this->encodingName(trim($value));
				}
				continue;
			}
			if ($type !== '' && in_array($code, [1, 2, 3, 302, 304], true)) {
				$fields[$code][] = $value;
			}
		}
		$flush();

		$lines = array_merge($entityText, $blockText, array_keys($layouts), array_keys($layers));
		$text = implode("\n", array_map('strval', $lines));
		$warning = null;
		if ($damaged) {
			$warning = $text === ''
				? 'damaged DXF drawing, indexed without content'
				: 'damaged DXF drawing, text up to the damage indexed';
		}
		return [$text, $warning];
	}

	/**
	 * The readable strings of one entity.
	 *
	 * @param array<int, list<string>> $fields
	 * @return list<string>
	 */
	private function entityStrings(string $type, array $fields): array {
		if (in_array($type, self::TEXT_ENTITIES, true)) {
			return [$this->plain($fields[1][0] ?? '', false)];
		}
		if (!in_array($type, self::MTEXT_ENTITIES, true)) {
			return [];
		}
		switch ($type) {
			case 'MTEXT':
				// Text over 250 characters comes in group 3 chunks, followed by the last in group 1.
				return [$this->plain(implode('', $fields[3] ?? []) . ($fields[1][0] ?? ''), true)];
			case 'DIMENSION':
				// "<>" stands for the measured value, "[]" for the alternate units; only what the
				// drafter typed is kept.
				return [$this->plain(str_replace(['<>', '[]'], ' ', $fields[1][0] ?? ''), true)];
			case 'ACAD_TABLE':
				return array_map(fn (string $cell): string => $this->plain($cell, true), [...$fields[1] ?? [], ...$fields[302] ?? []]);
			default: // MULTILEADER: its text, and the values of attributes in a block-content leader
				$strings = [];
				foreach ([...$fields[304] ?? [], ...$fields[302] ?? []] as $text) {
					// The same codes also open the entity's data sections: "LEADER{", "LEADER_LINE{".
					if (preg_match('/\A[A-Z_]+\{\z/', trim($text)) !== 1) {
						$strings[] = $this->plain($text, true);
					}
				}
				return $strings;
		}
	}

	/** A DXF string as plain text: decoded to UTF-8, escapes and formatting resolved. */
	private function plain(string $value, bool $mtext): string {
		$text = $this->unescapeUnicode($this->toUtf8($value));
		if ($mtext) {
			$text = $this->mtextToPlain($text);
		}
		$text = (string)preg_replace_callback('/%%(?:([cdpCDP])|[uokUOK]|(%)|(\d{3}))/', static function (array $m): string {
			if (($m[1] ?? '') !== '') {
				return ['c' => "\u{2300}", 'd' => '°', 'p' => '±'][strtolower($m[1])];
			}
			if (($m[2] ?? '') !== '') {
				return '%';
			}
			if (($m[3] ?? '') !== '') {
				$ord = (int)$m[3];
				return $ord >= 32 && $ord < 127 ? chr($ord) : ' ';
			}
			return ''; // %%u, %%o, %%k: underline, overline, strike-through toggles
		}, $text);
		return trim((string)preg_replace('/\s+/u', ' ', $text));
	}

	private function toUtf8(string $value): string {
		if (preg_match('/[\x80-\xFF]/', $value) !== 1) {
			return $value;
		}
		if ($this->version !== '' && strcmp($this->version, self::UTF8_VERSION) >= 0) {
			return mb_scrub($value, 'UTF-8');
		}
		// Older drawings use $DWGCODEPAGE, but some programs write UTF-8 regardless.
		if (mb_check_encoding($value, 'UTF-8')) {
			return $value;
		}
		return $this->fromCodepage($value, $this->codepage ?? 'Windows-1254');
	}

	private function fromCodepage(string $value, string $encoding): string {
		try {
			$converted = mb_convert_encoding($value, 'UTF-8', $encoding);
			if (is_string($converted)) {
				return $converted;
			}
		} catch (Throwable) {
			// Not an mbstring encoding: try iconv.
		}
		if (function_exists('iconv')) {
			$converted = @iconv($encoding, 'UTF-8//IGNORE', $value);
			if (is_string($converted) && $converted !== '') {
				return $converted;
			}
		}
		$converted = @mb_convert_encoding($value, 'UTF-8', 'Windows-1254');
		return is_string($converted) ? $converted : mb_scrub($value, 'UTF-8');
	}

	/** $DWGCODEPAGE values (ANSI_1254, DOS857, …) as encoding names mbstring or iconv know. */
	private function encodingName(string $codepage): ?string {
		$codepage = strtoupper($codepage);
		if (preg_match('/\A(?:ANSI|DOS)_?(\d{3,4})\z/', $codepage, $m) === 1) {
			return match ($m[1]) {
				'1250', '1251', '1252', '1253', '1254', '1255', '1256', '1257', '1258' => 'Windows-' . $m[1],
				'932' => 'SJIS-win',
				'936' => 'CP936',
				'949' => 'UHC',
				'950' => 'BIG-5',
				default => 'CP' . $m[1],
			};
		}
		if ($codepage === 'MAC-ROMAN') {
			return 'MACINTOSH';
		}
		return null;
	}

	/** \U+XXXX (UTF-16 code units, so surrogate pairs too) and \M+NXXXX double-byte characters. */
	private function unescapeUnicode(string $text): string {
		if (!str_contains($text, '\\')) {
			return $text;
		}
		$text = (string)preg_replace_callback('/(?:\\\\U\+[0-9A-Fa-f]{4})+/', static function (array $m): string {
			$units = array_map('hexdec', str_split(str_replace('\\U+', '', strtoupper($m[0])), 4));
			$converted = mb_convert_encoding(pack('n*', ...$units), 'UTF-8', 'UTF-16BE');
			return mb_scrub((string)$converted, 'UTF-8');
		}, $text);
		return (string)preg_replace_callback('/\\\\M\+([1-5])([0-9A-Fa-f]{4})/', function (array $m): string {
			$encoding = self::MIF_ENCODINGS[(int)$m[1]] ?? null;
			if ($encoding === null) {
				return ' ';
			}
			return $this->fromCodepage((string)hex2bin($m[2]), $encoding);
		}, $text);
	}

	/**
	 * MTEXT formatting codes removed: \P paragraph (a line break), \~ non-breaking space,
	 * \S…; stacked fractions, \f…; font, \H…; height and the other codes that end with ';',
	 * \L \O \K toggles, and the braces that group formatting.
	 */
	private function mtextToPlain(string $text): string {
		$out = '';
		$length = strlen($text);
		for ($i = 0; $i < $length; $i++) {
			$char = $text[$i];
			if ($char === '{' || $char === '}') {
				continue;
			}
			if ($char !== '\\' || $i + 1 >= $length) {
				$out .= $char;
				continue;
			}
			$next = $text[++$i];
			switch ($next) {
				case 'P':
				case 'N':
				case 'X':
					$out .= "\n";
					break;
				case '~':
					$out .= ' ';
					break;
				case '\\':
				case '{':
				case '}':
					$out .= $next;
					break;
				case 'L':
				case 'l':
				case 'O':
				case 'o':
				case 'K':
				case 'k':
					break;
				case 'S':
					$end = strpos($text, ';', $i + 1);
					$end = $end === false ? $length : $end;
					// 1/2 and 1#2 are fractions, 1^2 a tolerance: "1/2", "1 2".
					$out .= ' ' . strtr(substr($text, $i + 1, $end - $i - 1), ['^' => ' ', '#' => '/']) . ' ';
					$i = $end;
					break;
				case 'A':
				case 'C':
				case 'c':
				case 'F':
				case 'f':
				case 'H':
				case 'Q':
				case 'T':
				case 'W':
				case 'p':
					$end = strpos($text, ';', $i + 1);
					$i = $end === false ? $length : $end;
					break;
				default:
					$out .= $next;
			}
		}
		return $out;
	}

	/**
	 * One line without its line ending, or null at the end of the stream. A line longer than
	 * MAX_LINE is cut there and the rest of it skipped.
	 *
	 * @param resource $stream
	 */
	private function readLine($stream): ?string {
		$line = fgets($stream, self::MAX_LINE);
		if ($line === false) {
			return null;
		}
		if (!str_ends_with($line, "\n")) {
			while (!feof($stream)) {
				$rest = fgets($stream, self::MAX_LINE);
				if ($rest === false || str_ends_with($rest, "\n")) {
					break;
				}
			}
		}
		return rtrim($line, "\r\n");
	}
}
