# Full Text Search - PostgreSQL

A search platform for Nextcloud's [Full Text Search](https://github.com/nextcloud/fulltextsearch) that uses PostgreSQL's built-in full-text search instead of Elasticsearch. If Nextcloud already runs on PostgreSQL, there is nothing else to install or operate.

## Features

- **Ranked results with excerpts.** Title matches outrank tags, which outrank comments and other document parts, which outrank body text; how much each field counts is adjustable. Excerpts come from `ts_headline`, taken around the first match in long documents so they stay fast and show the match even deep in a 500 KB text.
- **Search filters from the Files app**: *filter by extension* and *search in file name / content* work as with Elasticsearch, as do the local/external/group folder filters.
- **Rare words count more.** In a search with several words, each word is weighted by how few of the documents you can see contain it (BM25's inverse document frequency), so `invoice kırklareli` puts the few documents mentioning *Kırklareli* ahead of the many that only mention invoices. Documents containing every word still come first.
- **Search-as-you-type.** Words match as prefixes: `rap` finds *rapor*, *raporlar*.
- **File names are split into words.** `final`, `2025` or `final.pdf` all find *rapor_2025_final.pdf*; `img` finds *IMG20250412.jpg*. PostgreSQL would otherwise treat each file name as a single word.
- **Substring matching in titles.** A word of three or more letters also matches anywhere inside a title: `butce` finds *YillikButceRaporu.xlsx*. These matches rank below normal word matches. Needs `pg_trgm`.
- **Query syntax** (the Full Text Search framework's standard, same as the Elasticsearch platform): plain words are optional and any of them can match, `+word` is required, `-word` is excluded, `"exact phrase"` works with or without `+`/`-`. Documents containing every word are always listed before partial matches. Queries made only of exclusions or stopwords return nothing rather than everything.
- **Diacritics optional.** `calisma` finds *çalışma*, `sozlesme` finds *sözleşme*, and the other way round, from a vocabulary of every indexed word.
- **Synonyms.** Groups of terms that mean the same, such as `betonarme, BA` or `bill of quantities, BOQ, metraj`: a search for any of them finds the others. Set by administrators; no re-indexing.
- **Typo correction.** Misspelled words are corrected against the same vocabulary, including swapped letters: `recieve` finds *receive*, `rpaor` finds *rapor*. The original word is still searched too, so nothing that matched before is lost. Needs `pg_trgm`. If nothing matches at all, titles are also searched by similarity.
- **Any language your PostgreSQL ships**, including Turkish, with correct dotted/dotless I handling (see below).
- **Several languages at once.** With `turkish,english`, each document is indexed with the stemming of the language it is written in, detected from its stop words, and every search looks in all configured languages.
- **Access control.** Users only see documents they own or that are shared with them, their groups, or their teams (circles).
- **Text extraction** for plain text (UTF-8, UTF-16, legacy Windows-1254), OpenDocument and Office Open XML files (odt/ods/odp, docx/xlsx/pptx and their macro-enabled and template variants), EPUB e-books, Office 97–2003 files (doc/xls/ppt) when `catdoc` is installed, and PDFs: with `pdftotext` when it is installed, with a bundled pure-PHP parser otherwise.
- **CAD drawings.** Text in DXF files (notes, title-block attributes, dimension text, multileaders, tables, layout and layer names), and in DWG files when LibreDWG's `dwg2dxf` is installed. Search for a sheet number, a project name or a note and find the drawing.
- **Partial updates.** When only metadata changes (a new share, a rename), the stored text is kept instead of being re-extracted.

## Requirements

- Nextcloud 30–35 running on **PostgreSQL 13 or newer** with a UTF-8 database locale (`LC_CTYPE` other than `C`/`POSIX`) for non-ASCII case folding and accent matching; the admin panel and `occ fulltextsearch:check` warn if it is inactive
- The **Full Text Search** app plus at least one content provider, e.g. **Full Text Search - Files**
- The PHP version your Nextcloud release requires (8.1+ for Nextcloud 30, 8.3+ for 35), with `zip` for office documents
- Optional: `catdoc` for Office 97–2003 files (`apt install catdoc`; it provides `catdoc`, `xls2csv` and `catppt`). Without it, `.doc`, `.xls` and `.ppt` files are indexed by name only.
- Optional: LibreDWG's `dwg2dxf` for text in `.dwg` drawings (Debian unstable: `apt install libredwg`; openSUSE: `libredwg-tools`; Homebrew: `brew install libredwg`; elsewhere build it from the [release tarball](https://github.com/LibreDWG/libredwg/releases)). `.dxf` drawings need nothing installed.
- Recommended: `poppler-utils` for faster, more robust PDF text (`apt install poppler-utils`). Without it, a bundled parser ([smalot/pdfparser](https://github.com/smalot/pdfparser)) reads PDFs in PHP.
- On Docker or Nextcloud AIO, install these tools inside the Nextcloud PHP container rather than on the host OS; see [docs/DOCKER.md](docs/DOCKER.md).
- Optional: the `pg_trgm` extension for typo tolerance. Since PostgreSQL 13 it is a trusted extension and the app creates it automatically when the Nextcloud database user owns the database. Otherwise a superuser can run `CREATE EXTENSION pg_trgm;` in the Nextcloud database.

## Installation

From the App Store: **Apps → Search → Full Text Search - PostgreSQL**, or

```bash
sudo -u www-data php /var/www/nextcloud/occ app:install fulltextsearch_pgsql
```

From source:

```bash
cd /var/www/nextcloud/apps
git clone https://github.com/surfcu/fulltextsearch_pgsql.git
cd fulltextsearch_pgsql
composer install --no-dev --ignore-platform-req=php   # builds the bundled PDF parser in lib/Vendor
sudo -u www-data php /var/www/nextcloud/occ app:enable fulltextsearch_pgsql
```

`composer install` only matters for PDFs on servers without `pdftotext`: without it the app still works, and PDFs need `pdftotext`. App Store archives already include the parser. `--ignore-platform-req=php` keeps the dev tools' PHP limits from blocking the install; none of them are installed.

For text from old Office files and faster PDFs, install the optional tools on bare-metal Debian/Ubuntu servers:

```bash
sudo apt install poppler-utils catdoc
```

On **Docker or Nextcloud AIO**, tools installed on the host OS are invisible inside the Nextcloud PHP container: pass `poppler-utils` in `NEXTCLOUD_ADDITIONAL_APKS` on AIO or build a custom image for standard Docker, and note that Alpine images (including AIO) have no `catdoc` apk package. See [docs/DOCKER.md](docs/DOCKER.md) for custom Dockerfiles, static musl `catdoc` builds on Alpine/AIO, and persisting binaries across AIO updates.

For typo correction and title substrings, the Nextcloud database user should own the database, as in [Nextcloud's PostgreSQL setup](https://docs.nextcloud.com/server/latest/admin_manual/configuration_database/linux_database_configuration.html). The app can then enable `pg_trgm` itself on PostgreSQL 13+.

Then choose it as the platform and build the index:

```bash
occ fulltextsearch:configure '{"search_platform":"OCA\\FullTextSearch_PgSql\\Platform\\PostgreSQLPlatform"}'
occ fulltextsearch_pgsql:configure '{"language":"english"}'   # or turkish, turkish,english, simple, ...
occ fulltextsearch:test
occ fulltextsearch:index
```

The platform can also be picked in **Administration settings → Full text search**.

Keep the index current with the live indexer (`occ fulltextsearch:live`, e.g. as a systemd service) or the framework's cron job.

## Configuration

Administrators can change settings in **Administration settings → Full text search**, under *PostgreSQL search platform*. The panel also shows whether `pg_trgm`, `pdftotext`, `catdoc`, `dwg2dxf` and non-ASCII locale case folding are available, which tool reads PDFs, and how many documents are indexed in each language.

<p align="center"><img src="screenshots/admin-settings.png" alt="The PostgreSQL search platform settings: status, languages, matching and content extraction" width="640"></p>

The same settings are available from the command line:

```bash
occ fulltextsearch_pgsql:configure                 # show current settings
occ fulltextsearch_pgsql:configure --languages     # languages this PostgreSQL server supports
occ fulltextsearch_pgsql:configure '{"language":"turkish","max_content_size":800000}'
occ fulltextsearch_pgsql:configure '{"language":"turkish,english"}'   # several languages, first is the fallback
```

| Setting | Default | Meaning |
|---|---|---|
| `language` | `english` | PostgreSQL text search configuration used for stemming and stopwords, or several separated by commas (at most 5), e.g. `turkish,english`. Each must be listed by `--languages`. With several, each document is indexed in the one it is written in and searches look in all of them; the first is used for documents whose language cannot be told. Use `simple` for no stemming at all. |
| `use_trigram` | `true` | Substring matching in titles, spelling correction, and similarity matching on titles when a search has no results. Ignored if `pg_trgm` is unavailable. |
| `typo_correction` | `true` | Accent variants and spelling corrections from the vocabulary of indexed words. Accent variants work without `pg_trgm`. |
| `max_results` | `100` | Upper limit for the page size a client may request (`1`–`10000`). |
| `search_timeout` | `10` | Seconds before a search query is cancelled (`0`–`300`; `0` disables the timeout). Timed-out searches return cleanly with no results. |
| `max_content_size` | `512000` | Bytes of extracted body text indexed per document (`0`–`1000000`; `0` skips body extraction while keeping title, tags, and parts). Larger documents are truncated. PostgreSQL rejects search vectors over 1 MB; oversized documents degrade gracefully in bounded steps with a warning. |
| `pdftotext_path` | *(empty)* | Path to `pdftotext` (`occ`-only; shown read-only in the admin panel). Empty means look it up on `PATH`. |
| `pdf_extractor` | `auto` | `auto`: `pdftotext` when found, otherwise the bundled parser (also used when `pdftotext` fails to run). `pdftotext`: never fall back. `pdfparser`: always use the bundled parser. |
| `rank_weight_title` | `100` | How much a match in the title or file name counts when ordering results (`0`–`100`). See [Ranking weights](#ranking-weights). |
| `rank_weight_tags` | `40` | The same for tags. |
| `rank_weight_parts` | `20` | The same for comments and other document parts. |
| `rank_weight_content` | `10` | The same for the document's text. |
| `synonyms` | *(empty)* | Groups of equivalent search terms, one group per line, terms separated by commas. See [Synonyms](#synonyms). |
| `index_drawings` | `true` | Give `.dxf` files, and `.dwg` files when `dwg2dxf` is installed, their content when the Files provider indexes them (see [CAD drawings](#cad-drawings)). Off: drawings are indexed by name only, as before. |

The configure command and the admin panel validate every value before saving any. `occ config:app:set` works too but does not validate.

### Ranking weights

Each match is scored by where it is: by default a word in the title counts ten times as much as in the text, tags four times, comments and other parts twice, which are PostgreSQL's own `ts_rank` weights. The four `rank_weight_*` settings change that, from `0` to `100`; only their ratios matter. For example, where file names say little (scans named `IMG_0042.pdf`, drawings named by sheet number), give the text more weight:

```bash
occ fulltextsearch_pgsql:configure '{"rank_weight_title":40,"rank_weight_content":40}'
```

Weights only order results; they never decide what is found. A field weighted `0` is still searched, its matches just add nothing to the score. Documents containing every search word still come first, and on searches of several words each word's rarity is weighed as before. Changes apply to the next search; no re-indexing is needed.

### Synonyms

Write one group of terms that mean the same per line, separated by commas, in the admin panel or in a file:

```text
# Lines starting with # are comments
betonarme, BA
yangın merdiveni, YM
bill of quantities, BOQ, metraj
```

```bash
occ fulltextsearch_pgsql:configure --synonyms-file=synonyms.txt
occ fulltextsearch_pgsql:configure '{"synonyms":["betonarme, BA","yangın merdiveni, YM"]}'
occ fulltextsearch_pgsql:configure '{"synonyms":""}'   # remove them all
```

A search for any term of a group also finds documents containing the others; both are ranked as normal matches. Groups are expanded when a search is made, so changes take effect on the next search and need no re-indexing.

- Case and accents do not matter when a search term is looked up: `YANGIN` and `yangin` find the group of `yangın`.
- Synonyms of four letters or more match as prefixes, like typed words, so `YM` also finds *yangın merdivenleri*. Shorter ones, usually abbreviations such as `BA`, match only as whole words.
- A term of several words matches as a phrase. To expand it, search for it in quotes: `"yangın merdiveni"` also finds `YM`. Without quotes, its words are searched one by one.
- Required terms (`+BA`) are expanded; excluded ones (`-BA`) exclude only themselves. A stopword finds nothing, even when it has synonyms.
- Synonyms are the same for every language. At most 1,000 groups of up to 20 terms (64 KB). A term appearing in several groups is expanded with all of them, up to 20 terms.

PostgreSQL's own synonym and thesaurus dictionaries are not used: they need files on the database server, which managed and containerised databases do not allow, and a re-index after every change.

### Typo correction vocabulary

Words are collected as documents are indexed (when `typo_correction` is enabled). Indexes built before version 1.3.0 have no vocabulary yet: on upgrade it is filled automatically for up to 10,000 documents when `typo_correction` is on; for larger indexes, or to drop words from deleted documents, run:

```bash
occ fulltextsearch_pgsql:vocabulary            # show the number of words
occ fulltextsearch_pgsql:vocabulary --rebuild  # rebuild from the index (about 1.5 ms per document)
```

### Several languages

With more than one language, each document's language is detected when its content is indexed: the app samples the first 2,000 characters and counts, for each configured language, the words PostgreSQL's dictionary for that language treats as stop words (*ve*, *için*, *the*, *which*, *und*…). The language with clearly the most is used; titles, file names and short texts with no stop words get the first language. When only a document's metadata changes (a new share), its language is kept.

Searches run once per configured language, each against the documents indexed in it, in a single query. Pick only the languages your documents are written in: each adds a few milliseconds to indexing a document and a branch to every search.

**After changing `language`, rebuild the index** so existing documents are processed with it:

```bash
occ fulltextsearch:reset && occ fulltextsearch:index
```

### CAD drawings

The Files provider (`files_fulltextsearch`) only reads the bytes of text, PDF, office and zip files, so drawings used to be indexed by name alone. When it indexes a `.dxf` or `.dwg` file, it gives other apps a chance to add content; this app adds the drawing's bytes there and extracts its text like any other file. This happens within the provider's own file size limit and source settings (local files, external storage, team folders), and only while this app is the selected search platform.

From a drawing, the app indexes what a person reads on the sheet: `TEXT` and `MTEXT` (formatting codes removed), title-block attribute values, dimension text that was typed in (not measured values), multileader and table text, text in named block definitions, and layout (sheet) and layer names. A string repeated across the drawing, such as a room tag, is indexed once. DXF files from AutoCAD 2007 on are UTF-8; older ones are read in the code page they name (`$DWGCODEPAGE`, e.g. `ANSI_1254`).

DWG files are converted with `dwg2dxf` first, in a private temporary directory, with the same 60-second timeout as the other tools; a conversion writing more than 256 MB of DXF is stopped and the drawing partially indexed. Without `dwg2dxf`, `.dwg` files stay indexed by name.

Drawings already in the index are read the next time they change. To index existing drawings now, queue them with the [selective re-indexing](docs/DOCKER.md#selective-re-indexing) steps, matching `'\.(dxf|dwg)$'` instead of the Office extensions.

## Upgrading

Nextcloud runs the app's repair step on upgrade; the index table and its documents are kept.

Upgrading to **1.6.0** (Schema Version 3) performs a one-time table rewrite to convert `config` and the identifier columns to `text` and rebuild the generated columns; **no re-indexing is needed**. Before rebuilding, `occ upgrade` or `occ maintenance:repair` prints the indexed document count and a notice that the index table is locked while it runs, so upgrade large instances during a quiet period. Until that repair step runs, loading the search platform fails with an error directing you to run `occ upgrade` or `occ maintenance:repair`.

Some improvements only apply to documents indexed after them:

- **Plain text angle brackets and HTML block spacing** — re-index plain text files so `<email>`, `<url>` and code generics are preserved.
- **Office text extraction** (words split across formatting runs, spreadsheet numbers, comments, text boxes, OpenDocument notes and `styles.xml` headers/footers) and **Office 97–2003 files** — re-index office documents.
- **Several languages** — documents keep the language they were indexed in until re-indexed.

To re-index everything:

```bash
occ fulltextsearch:reset && occ fulltextsearch:index
```

If you install `catdoc` after initial indexing, you can selectively re-index only empty `.doc`, `.xls`, and `.ppt` files without resetting the whole index; see [Selective re-indexing](docs/DOCKER.md#selective-re-indexing).

See [CHANGELOG.md](CHANGELOG.md) for what changed in each version.

## Upgrading PostgreSQL

As of version 1.6.0 (Schema Version 3), the index table stores `config` as `text` instead of `regconfig`, so `pg_upgrade` works directly across major PostgreSQL versions without dropping tables or re-indexing.

## Turkish

PostgreSQL lowercases text using the database's locale, which is rarely `tr_TR`. Under any other locale `I` becomes `i` instead of `ı`, so `ISPARTA` would never match `ısparta` and uppercase words would miss their lowercase forms. When `language` is `turkish`, the app maps `I→ı` and `İ→i` before stemming, both when indexing and when searching, so `I` and `İ` work regardless of the database locale. Only `I` and `İ` are locale-independent: other uppercase Turkish letters (`Ç`, `Ş`, `Ğ`, `Ö`, `Ü`) still rely on a UTF-8 database `LC_CTYPE` locale for lowercasing.

A Turkish-language guide is in [docs/TURKISH.md](docs/TURKISH.md).

## What gets indexed from files

| Content | How |
|---|---|
| Text files (txt, md, csv, code, …) | Decoded directly; UTF-8, UTF-16 with BOM, or Windows-1254 |
| OpenDocument (odt, ods, odp) | `content.xml` (text, tables, notes, comments; deleted tracked changes left out) and `styles.xml` (headers and footers). At most 32 MB per part, 128 MB uncompressed XML in total, and 2,000 entries are read per office file. |
| Office Open XML (docx, xlsx, pptx) | Word: body, headers and footers, footnotes, comments, text boxes. Excel: cell text and numbers, formula results, sheet names, comments, text boxes. PowerPoint: slides, speaker notes, comments. SmartArt in all three. Deleted tracked changes, field codes and formulas are left out; a word split across formatting runs stays one word. At most 32 MB per part, 128 MB uncompressed XML in total, and 2,000 entries are read. |
| EPUB | The XHTML chapters in the reading order of the spine, then any it leaves out; images in the spine (fixed-layout books) skipped. `<head>`, scripts, styles and ruby annotations left out. DRM-encrypted chapters yield no text. Same per-part, total and entry limits as office files. |
| Office 97–2003 (doc, xls, ppt) | `catdoc`, `xls2csv` or `catppt` if installed. Recent PowerPoint versions save `.ppt` files `catppt` cannot always read. Password-protected files are indexed by name only. |
| PDF | `pdftotext` if installed (60 s timeout per file), otherwise the bundled parser (files up to 64 MB, and only when `memory_limit` leaves about 12× the file size free) |
| CAD drawings (dxf, dwg) | ASCII DXF read directly; DWG (AutoCAD R13 and later) converted with `dwg2dxf` if installed. Text, attributes, typed dimension text, multileaders, tables, layout and layer names. Binary DXF is indexed by name only. See [CAD drawings](#cad-drawings). |
| Scanned PDFs, images, other binaries | Title, tags and comments only; logged as a warning |

Which files are sent for indexing at all (size limits, external storage, etc.) is decided by the Files provider's own settings.

## Limitations

- Ranking is good but simpler than Elasticsearch's BM25; field weights are global, not per search.
- Synonyms are equivalence groups only (no one-way `a => b` rules), and a multi-word synonym typed without quotes is not expanded.
- Each document is indexed in one language. A document mixing two languages gets the one with more stop words in its first 2,000 characters; words in the other are still found, without that language's stemming. Documents keep the language they were indexed with until they are reindexed.
- No OCR. Office 97–2003 files need `catdoc`, DWG drawings `dwg2dxf`.
- Drawings: binary DXF files and DWG files older than AutoCAD R13 are indexed by name only; text drawn as geometry (exploded text, hatches, raster title blocks) cannot be read.
- Excerpts are generated from at most `max_content_size` bytes of each document.
- Corrections are applied silently: the Full Text Search interface has no place for a "did you mean …" hint.
- Only words of three letters or more get accent variants, and four or more get spelling corrections. Both only suggest words present in documents the searching user can open under the active filters, and spelling correction runs on page 1 when the uncorrected search returns fewer results than the requested page size (and the word does not already match a visible document).
- Ignored `ISearchRequest` fields: `getFields()`, `getParts()`, and `getWildcardFields()` (left unimplemented because every document part is already indexed and title substring matching is always active when `use_trigram` is on).
- Nextcloud's `IDocumentAccess::getUsers()` reserves `'__all'` as the public-access marker: documents *owned* by an account literally named `__all` stay private (`o:__all`), whereas sharing a private document specifically with a recipient user named `__all` is indistinguishable from public access.
- Everything lives in your Nextcloud database, so index size counts toward its storage and backups (roughly 1–2× the extracted text).

## How it works

See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md). In short: one table, `ftspg_<prefix>index` (e.g. `ftspg_oc_index`), with a generated weighted `tsvector` column, GIN indexes on it and on an access-token array, and a trigram index on a lowercased copy of the title. The table is deliberately named outside Nextcloud's table prefix so Nextcloud's Doctrine schema tooling never sees its PostgreSQL-specific column types.

Coming from Elasticsearch? See [docs/MIGRATION.md](docs/MIGRATION.md).

## Troubleshooting

**`occ fulltextsearch:test` fails.** Check `nextcloud.log`. The platform requires Nextcloud's own database to be PostgreSQL; it cannot use a separate PostgreSQL server.

**No substring matching or spelling correction.** `occ fulltextsearch_pgsql:configure` shows the setting; `occ fulltextsearch:check` shows `"pg_trgm": false` if the extension is missing. Create it as a superuser, then run `occ fulltextsearch:test`, which adds the trigram index.

**PDFs have no content.** The indexing warning says why. `occ fulltextsearch:check` shows `pdf_tool`, the tool PDFs currently go through. The bundled parser skips large files, files it cannot parse and encrypted ones; installing `poppler-utils` handles more of them. Scanned PDFs contain images, not text.

**Office documents have no content.** The indexing warning says why. `.doc`, `.xls` and `.ppt` files need `catdoc` (`occ fulltextsearch:check` shows `"catdoc"`); password-protected files cannot be read. In Docker or Nextcloud AIO setups, `catdoc` must be installed inside the Nextcloud container rather than on the host OS (Alpine images have no `catdoc` package), and files indexed beforehand need selective or full re-indexing — see [docs/DOCKER.md](docs/DOCKER.md). For `.docx`, `.xlsx` and `.pptx` indexed before this version, re-index (see [Upgrading](#upgrading)).

**A document was indexed in the wrong language.** Detection needs a sentence or two of running text in one of the configured languages; titles, lists of names and numbers, and very short texts fall back to the first language. `SELECT document_id, config FROM ftspg_oc_index;` shows each document's language. Make sure the language is configured, then re-index.

**Slow searches on very large instances.** Run `ANALYZE ftspg_oc_index;` after the initial index and make sure `shared_buffers` and `work_mem` are sized for your data. Very short prefixes (one or two letters) match many words and are inherently slower.

## Development

```bash
composer install          # nextcloud/ocp stubs and Psalm; also builds lib/Vendor (see below)
composer psalm            # static analysis against the real Nextcloud interfaces
composer cs:check         # Nextcloud coding standard (composer cs:fix applies it)
FTSPG_TEST_DSN="pgsql:host=localhost;dbname=fts_test;user=postgres;password=postgres" composer test
```

The integration tests run against a real, disposable PostgreSQL database with a UTF-8 locale (Turkish lowercasing depends on it). With `poppler-utils` and `catdoc` installed they also extract real PDF and Office 97–2003 files; without them, they check the warnings instead. The Office 97–2003 samples in `tests/fixtures` come from Apache Tika (Apache-2.0) and are not part of the app archive; the DXF samples are generated by `tests/fixtures/make-dxf-fixtures.py` (needs `ezdxf`), and DWG conversion is tested with a stand-in `dwg2dxf`. CI runs Psalm against the Nextcloud 30, 34 and 35 APIs, checks the coding standard, and runs the integration tests on PHP 8.1 through 8.5 with PostgreSQL 13, 16, 17 and 18.

`tests/live/run.sh` goes further: CI installs real Nextcloud 30, 34 and 35 servers on PostgreSQL with Full Text Search and the Files provider, runs the framework's own `occ fulltextsearch:test`, then indexes and searches real files: text, Office documents (including a word split across formatting runs and a Word 97–2003 file), and PDFs through both `pdftotext` and the bundled parser. It also indexes English and Turkish documents side by side with two languages configured, checks that nothing from the app reaches `nextcloud.log` as a warning or error, and covers both a database the Nextcloud user owns (`pg_trgm` enabled by the app) and one it doesn't (trigram features off).

The bundled PDF parser lives in `lib/Vendor`, generated by `scripts/scope-pdfparser.php` from `vendor/smalot/pdfparser` with its namespace rewritten to `OCA\FullTextSearch_PgSql\Vendor\Smalot\PdfParser`. That keeps it separate from any other app's copy and lets Nextcloud autoload it from `lib/` without Composer at runtime. `composer install` and `make appstore` regenerate it; it is not committed.

Releases are built and published to the Nextcloud App Store from GitHub; see [docs/RELEASING.md](docs/RELEASING.md). To check against a specific Nextcloud release, install its API stubs first: `composer require --dev nextcloud/ocp:dev-stable35`.

## License

AGPL-3.0-or-later
