# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.8.1] - 2026-12-11

### Added
- Index the text of EPUB e-books. `files_fulltextsearch` already sends their bytes; the chapters are now read in the reading order of the package's spine (`META-INF/container.xml` → `.opf`), so the beginning of a book survives truncation at `max_content_size`. Chapters the spine leaves out, or names in a different case, are still read, and images in the spine of fixed-layout books are skipped. Block elements start and end a line while inline ones do not split words, indentation is collapsed as it is read, `<head>`, scripts, styles and ruby annotations are left out, and HTML entities such as `&nbsp;` no longer stop a chapter. DRM-encrypted chapters yield no text. Existing e-books are read when they next change, or after re-indexing them.

### Fixed
- Soft hyphens (U+00AD) in office documents and e-books no longer split words: PostgreSQL's parser broke a word where one was placed.

### Security
- Update bundled `smalot/pdfparser` from `2.14.0` to `2.15.0` to address denial of service via recursive or exponentially nested form XObjects in `getText()` and `getTextArray()` (GHSA-2fjp-6r8q-fg35 / PKSA-ktsg-5w3y-mfc6); no re-indexing is needed.

## [1.8.0] - 2026-12-07

### Added
- Index the text of CAD drawings: ASCII DXF files are read in pure PHP (`TEXT`/`MTEXT` without formatting codes, title-block `ATTRIB` values, typed dimension text, multileaders, `ACAD_TABLE` cells, text in named block definitions, layout and layer names; deduplicated; `$DWGCODEPAGE` code pages before AutoCAD 2007, `\U+`/`\M+` escapes and `%%c`/`%%d`/`%%p` symbols decoded), and DWG files (AutoCAD R13 and later) after conversion with LibreDWG's `dwg2dxf` when it is installed, in a private temporary directory with a 256 MB output cap. Because `files_fulltextsearch` sends no content for drawings, a listener on its `Files_FullTextSearch.onFileIndexing` event supplies their bytes, within that provider's file size limit and source settings and only while this platform is selected. New `index_drawings` setting (default on) and a `dwg2dxf` status entry in the admin panel. Existing drawings are read when they next change, or after [selective re-indexing](docs/DOCKER.md#selective-re-indexing).
- Search synonyms: a `synonyms` setting of equivalence groups, one per line with terms separated by commas (admin panel textarea, `occ fulltextsearch_pgsql:configure '{"synonyms": …}'` with text or a list of lines, or the new `--synonyms-file` option). A positive word or quoted phrase that is a term of a group has the group's other terms ORed into its tsquery, looked up without regard to case or accents; multi-word synonyms match as phrases, synonym words of four or more letters as prefixes (so Turkish inflections still match) and shorter abbreviations exactly. Excluded terms are not expanded and stopwords stay empty. Expansion happens at search time, so changes apply immediately with no re-indexing. At most 1,000 groups of 20 terms (64 KB); invalid lines are rejected with their line number, and an invalid stored value is ignored with a warning.
- Per-field ranking weights: `rank_weight_title`, `rank_weight_tags`, `rank_weight_parts` and `rank_weight_content` (`0`–`100`, defaults `100`/`40`/`20`/`10`, PostgreSQL's own `ts_rank` weights, so ranking is unchanged until they are changed) set how much a match in each field counts, in the admin panel under *Ranking* and with `occ fulltextsearch_pgsql:configure`. They apply to single-term and IDF-weighted multi-term ranking alike, bound once per search as a `float4[]`; matching and the all-words-first order are unaffected, and no re-indexing is needed.
- Add a dedicated Docker and Nextcloud AIO installation guide (`docs/DOCKER.md`) covering container-side `poppler-utils` and static musl `catdoc` builds for Alpine/AIO, host persistence across AIO updates, `cp1254` `catdocrc` configuration for Turkish archives, and selective re-indexing of empty `.doc`/`.xls`/`.ppt` files without a full reset, and cross-reference it from `README.md`, `docs/TURKISH.md`, and `docs/MIGRATION.md`.

### Security
- Update bundled `smalot/pdfparser` from `2.13.1` to `2.14.0` to address quadratic-time denial of service in `PDFObject::formatContent()` (CVE-2026-134129 / GHSA-4w9h-57gf-h3px), along with >64 KB content-stream text preservation and `TypeError` hardening; no re-indexing is needed.

## [1.7.0] - 2026-11-20

### Added
- Support empty search requests (`SearchRequest::isEmptySearch()` / `empty_search` option): when a request allows an empty search and the search text is blank, return the viewer-accessible documents matching the active filters ordered newest first (`modified_time DESC`); no re-indexing is needed.
- Support `ISearchRequestSimpleQuery` (`getSimpleQueries()`) comparisons (`TEXT`, `KEYWORD`, `ARRAY`, `BOOL`, `INT_EQ`/`GTE`/`GT`/`LTE`/`LT`, `WILDCARD`, `REGEX`) across `info` keys and known document columns, enforcing the search regex/wildcard bounds and matching nothing on unknown, reserved, or type-mismatched fields; no re-indexing is needed.

### Changed
- Batch vocabulary lookups and visibility/stopword probes per search without repeating accent lookups on the spelling pass, and make `VocabularyService::rebuild()` (`occ fulltextsearch_pgsql:vocabulary --rebuild`) serialize with `pg_advisory_xact_lock`, page by `id > ? ORDER BY id LIMIT n`, and populate a shadow table swapped in by rename so corrections stay active while rebuilding; no re-indexing is needed.

### Fixed
- Emit `o:__all` instead of `u:__all` when a document is owned by an account literally named `__all` (granting `o:__all` only to that same viewer while keeping `u:__all` public shares intact and skipping empty, NUL, or invalid UTF-8 access principals). Re-indexing is needed only if an account named `__all` already owns indexed documents.
- Preserve the unflattened sub-tags map (`array<string, list<string>>`) in a new `subtags_map` `jsonb` column (`ADD COLUMN IF NOT EXISTS`, instant and without rewriting `tsv`) and rebuild `IndexDocument::setSubTags()` from it in `getDocument()`, falling back to splitting `subtags` at the first underscore for older rows so `getSubTags(false)` and `getSubTags(true)` round-trip cleanly without warnings; no re-indexing is needed unless sub-tag source names themselves contain underscores.
- Normalize dotted `İ` (`U+0130`) to `i` before PHP lowercasing across `TsQueryBuilder`, `VocabularyService`, and `SearchService` so non-Turkish configurations agree with PostgreSQL's `lower()` for accent variants, spelling corrections, and title-substring matching, and build the trigram title-similarity fallback text per configured language; no re-indexing is needed.
- Search transaction, pagination, and query-operator hardening: isolate caller-owned search transactions with a savepoint so handled timeouts or PHP errors never abort the caller's transaction or leak planner GUCs, explicitly set `statement_timeout` to `0` when `search_timeout = 0`, pin `pg_trgm.word_similarity_threshold` transaction-locally, clamp large page offsets against integer overflow, skip the trigram title fallback on stopword-only queries, scrub invalid UTF-8 and NUL bytes in tag filters and `PgArray`, preserve `+` and `-` operators past the 32-term cap, and schema-qualify `pg_catalog.simple` / `pg_catalog.regconfig`; no re-indexing is needed.
- Indexing transaction, metadata, and vocabulary hardening: isolate vocabulary updates and language detection in savepoints when indexing inside a caller's transaction, sanitize `parts` keys against NUL bytes and invalid UTF-8 before `jsonb` encoding, escape `regconfig[]` literals with `PgArray` in `LanguageDetector`, and schema-qualify `pg_catalog.simple` while ordering vocabulary inserts by `COLLATE "C"` to match the primary key; no re-indexing is needed.
- Content extraction and `max_content_size` handling: clamp `max_content_size` to `0`–`1,000,000` when read, skip body extraction cleanly when `max_content_size = 0` without spawning extraction tools, emitting false warnings, or wiping document tags and parts, unlink temporary files if writing an office zip fails, and reject NUL-free high-byte binary streams instead of indexing them as Windows-1254 text. Re-index affected documents if `max_content_size = 0` or binary files were previously indexed.
- Packaging, benchmark gate, and CI hygiene: fail `tests/bench/run.php` with non-zero exit codes on missing/invalid `--compare` baselines or `--check-budget` breaches, stage `make appstore` release files from `git archive HEAD` so untracked working-tree files cannot enter App Store archives, and update the lockfile comment in `live.yml`; no re-indexing is needed.

## [1.6.0] - 2026-11-18

### Added
- Upgrade-path and `pg_upgrade` test coverage in `tests/run.php` and CI: `1.4.2`/`1.5.x` Schema Version 2 to Version 3 upgrade fixture, `pg_catalog` assertion forbidding `reg*` columns on `ftspg_` tables, `pg_dump`/`pg_restore` search verification under empty `search_path` (with schema-qualified queries across all services), and a CI `pg_upgrade --check` job upgrading a populated PostgreSQL 17 cluster to PostgreSQL 18.

### Changed
- Bump schema version to 3 (`ftspg schema 3`), replace the `config` `regconfig` column and `varchar` caps on `provider_id`, `document_id`, `owner_id`, `source`, and `hash` with `text` plus an `IMMUTABLE PARALLEL SAFE` `ftspg_<prefix>regconfig(text)` SQL wrapper and post-rebuild `ANALYZE` to unblock `pg_upgrade` (one-time `ensureSchema()` rewrite measured at 51.7 s on the 100,000-document synthetic index); no re-indexing is needed.
- Update documentation (`README.md`, `docs/TURKISH.md`, `docs/MIGRATION.md`, `docs/ARCHITECTURE.md`, `docs/RELEASING.md`) for Schema Version 3 and `1.6.0` (`pg_upgrade` works directly without dropping tables, one-time locked table rewrite on upgrade, `ftspg_<prefix>regconfig(text)`, `occ upgrade` / `occ maintenance:repair` requirement for older schemas), database locale requirements, ignored search-request fields under limitations, viewer-scoped typo correction behavior, and current extraction/ranking capabilities.

### Fixed
- Serialize and wrap schema creation and upgrades in an advisory-locked transaction (`pg_advisory_xact_lock`) with `pg_trgm` extension setup outside the transaction, refuse automatic schema rebuilds during `loadPlatform()` with an error directing administrators to `occ upgrade` or `occ maintenance:repair`, and report the document count and table-lock notice before rebuilding in the repair step; no re-indexing is needed.
- Include document parts (such as comments) in search excerpts alongside content without detoasting non-page rows, strip NUL and non-whitespace control characters during query tokenization, roll back search-planning transactions if reading or applying planner settings fails, preserve accurate `total` counts on past-end result pages, and paginate the trigram title-similarity fallback across pages; no re-indexing is needed.
- Scope vocabulary typo and accent-variant lookups to documents visible to the searching viewer under the active search filters, gating spelling corrections to searches whose uncorrected first page returns fewer than the requested page size; no re-indexing is needed.
- Ignore stopwords in required terms (`+the +budget`), phrases (`"to be"`), and all-words ranking (`budget for 2025`) while returning nothing when every positive term is a stopword (`+the +of`); no re-indexing is needed.
- Skip the trigram title-similarity fallback when a query uses exclusions (`-`), required terms (`+`), or phrases (`"..."`), keeping plain-word `OR`/`AND` searches eligible; no re-indexing is needed.
- Extraction and vocabulary limits: drain `stdout` and `stderr` concurrently and terminate stalled or output-capped extraction tools, cap Office extraction at 128 MB of uncompressed XML and 2,000 entries, prevent mid-sentence word fusion at OpenDocument annotations/notes and index headers/footers from `styles.xml`, restrict metadata-only vocabulary updates to title and tags, and skip upgrade vocabulary population when `typo_correction` is disabled. Re-indexing of OpenDocument files is needed to benefit from the note and header/footer extraction fixes.

## [1.5.0] - 2026-11-17

### Added
- Search timeout setting (`search_timeout`, default 10 seconds, 0 to 300) in administration settings and CLI, cancelling long-running search statements transaction-locally and flagging the result as timed out.
- Synthetic benchmark harness (`tests/bench/run.php`) measuring search throughput and planning costs against a 100,000-document corpus.
- Query fuzzing suite in `tests/run.php` verifying robust query compilation across >= 2,500 random operator and Unicode permutations without SQL errors.
- PostgreSQL 18 added to CI integration and live Nextcloud test matrices.
- CI App Store packaging job verifying archive structure, namespace bundling, and exclusion of test/dev directories.
- Live test coverage for file sharing access lifecycle (admin shares with user, re-index, user finds file, unshare, re-index, user no longer finds file).
- Dependabot configuration for automated Composer and GitHub Actions updates.
- Gitattributes marking Office fixtures (`*.doc`, `*.xls`, `*.ppt`) and images (`*.png`) as binary.

### Changed
- Minimum supported Nextcloud version set to 30 (was 29) and PostgreSQL to 13 (was 12) in `appinfo/info.xml`.
- Live test log inspection catches Nextcloud log warnings (levels 2–4).
- Committed `composer.lock` for reproducible App Store builds.

### Fixed
- Regular expression filter hardening: reject backreferences, quantifiers exceeding PostgreSQL repetition bounds, NUL bytes, and invalid UTF-8 byte sequences without search errors.
- Atomic transaction-local trigram similarity threshold in search planning without post-execution resets interfering with aborted transactions.
- Preserve angle brackets in plain text and prevent word fusion across HTML block tags. Re-indexing of text files is needed to benefit.
- Safe upsert retry and size caps: restrict degradation strictly to tsvector limits (SQLSTATE 54000) with savepoint isolation in transactions, gracefully degrade oversized documents in five bounded steps, enforce pre-flight size limits on parts and tags, and sanitize NUL bytes from metadata.
- Preserve stored content and parts when an already-indexed document is refreshed with `INDEX_OK` only (such as after `occ files:scan` when `files_fulltextsearch` omits unchanged file bytes).
- Restrict pdftotext_path configuration to CLI/occ with strict binary name, executable, and version validation, removing editable path from admin web settings and rejecting web updates with HTTP 400.
- Validate language and max_results settings when read: drop uninstalled text search configurations with a warning, fall back to simple if none remain, clamp max_results to 1..10000, eliminate spurious language change notices on extra language order differences, and expose database locale case-folding diagnostics.

## [1.4.2] - 2026-11-03

First release on the Nextcloud App Store. The app itself is unchanged from 1.4.1.

### Changed
- The Nextcloud 35 tests run against the Full Text Search app's `stable35` branch: its `master` branch now targets Nextcloud 36.

## [1.4.1] - 2026-10-18

### Fixed
- The end date of unified search's date filter is applied. Only the start date was: with a range such as *last month*, files modified after it were still listed.

## [1.4.0] - 2026-10-17

### Added
- The Files app's *filter by extension* and *search in file name / content* options are applied. They were ignored: an extension filter returned every file type. Regex and wildcard filters follow the Elasticsearch platform's rules; a regex PostgreSQL cannot run safely matches nothing instead of failing the search.
- PDFs are read without `pdftotext`: a bundled copy of smalot/pdfparser (LGPL-3.0, pure PHP) takes over when `pdftotext` is not installed or fails to run. It is namespaced under the app so it cannot clash with another app's copy. Files over 64 MB, or too big for the free `memory_limit`, are still indexed by name only, with a warning that says why.
- `pdf_extractor` setting: `auto` (default), `pdftotext` or `pdfparser`.
- Admin panel in Administration settings → Full text search: every setting, plus the status of PostgreSQL, `pg_trgm`, `pdftotext`, the bundled parser and the index size. Saving warns when a language change needs a rebuild.
- `occ fulltextsearch:check` shows `pdf_tool`, the tool PDFs currently go through.
- Several languages: `language` takes a list such as `turkish,english` (at most 5). Each document is indexed with the stemming of the language it is written in, detected from its stop words with PostgreSQL's own dictionaries; documents with too little text get the first language. Searches look in every configured language in one query and still use the GIN index. The admin panel has a main language and the extra languages to detect, and shows documents per language. Rebuild the index after changing the languages.
- Office 97–2003 files (`.doc`, `.xls`, `.ppt`) are indexed when the `catdoc` package is installed. Password-protected Office files are recognised and indexed by name, with a warning.
- Office files: Excel numbers, formula results, inline strings, sheet names, comments and text boxes; Word comments and text boxes; SmartArt in Word, Excel and PowerPoint.

### Changed
- Excerpts of long documents come from a window around the first match instead of the whole text: a page of twenty 500 KB results went from about 1.5 s to 0.3 s, and the excerpt now shows the match even far into the text.
- Searches with several words rank by how rare each word is (BM25's inverse document frequency): a document with the one unusual word of a search is no longer buried under documents repeating the common one. Frequencies are counted among the documents the searching user can see; documents containing every word still come first, and single-word searches rank exactly as before. Multi-word searches matching thousands of documents take up to about 50% longer (see docs/ARCHITECTURE.md). No re-index needed.
- Saving settings validates every value before storing any, so an invalid value no longer leaves the others half-applied.
- A `pdftotext` that exits with an error and no output is reported as a failure instead of "no extractable text".

### Fixed
- Searches could become several times slower once PostgreSQL had refreshed its statistics: it began testing the search vector of every document the user can see instead of using the full-text index (1.3 s instead of 0.3 s for a search matching 12,000 of 100,000 documents). Each search now chooses between the full-text index and its filters from the planner's estimates, and runs with planner settings that keep it on that path.
- Turkish excerpts missed words written with a capital I or İ (`ISPARTA`, `İSTANBUL`), because `ts_headline` lowercased them with the database locale. They are now matched like the index matches them, and shown as written.
- Words that Word, Excel, PowerPoint or LibreOffice store in several formatting runs (after a spelling check, a partial edit or partial bold) were indexed as separate fragments, so `hippopotamus` missed a document where it had been stored as `hippo` + `potamus`. Office XML is now read node by node and only paragraph, cell and line ends separate words. Re-index office documents to benefit: `occ fulltextsearch:reset && occ fulltextsearch:index`.
- XML entities in office documents were indexed undecoded (`R&amp;D`), and text in angle brackets extracted from office files and PDFs was mistaken for HTML and removed.
- Deleted tracked changes, Word field codes, spreadsheet formulas and comment authors are no longer indexed. PowerPoint slides are read in presentation order with their notes after them.
- UTF-8 text with a few damaged bytes is no longer re-read as Windows-1254, which garbled every non-ASCII character in it.

## [1.3.0] - 2026-10-03

### Added
- Typo correction from a vocabulary of every indexed word, kept in a new `ftspg_<prefix>words` table:
  - accent variants in both directions: `calisma` finds `çalışma`, `çalışma` finds text typed as `calisma`, `sozles` finds `sözleşme` while typing. Works without `pg_trgm`;
  - spelling corrections for words that appear nowhere in the index, including swapped letters (`recieve` → `receive`). Uses `pg_trgm` to shortlist and an edit distance to decide.
  Alternatives are ORed in, so the typed word is still searched. Controlled by the new `typo_correction` setting.
- `occ fulltextsearch_pgsql:vocabulary [--rebuild]`. On upgrade the vocabulary is filled automatically for indexes of up to 10,000 documents; larger ones are told to run the command.
- App icon, documentation links, and `make appstore` / `make sign` to build and sign the App Store archive. Publishing a GitHub release runs all tests and uploads the release to the App Store (see `docs/RELEASING.md`).
- CI runs the app inside real Nextcloud 30, 34 and 35 servers on PostgreSQL: the framework's `occ fulltextsearch:test`, plus indexing and searching real text, Office and PDF files.

### Changed
- `info.xml` uses the SPDX licence identifier `AGPL-3.0-or-later`, as the App Store now requires.

## [1.2.0] - 2026-10-03

### Fixed
- File names were indexed as single words because PostgreSQL's parser treats `rapor_2025_final.pdf` as one token, so searching `final`, `2025` or `butce` (in `Yillik-Butce-v2.xlsx`) found nothing. Titles are now also indexed split at punctuation and letter/digit boundaries, and search words are split the same way.

### Added
- Substring matching in titles with `pg_trgm`: words of three or more characters match anywhere inside a title (`butce` finds `YillikButceRaporu.xlsx`), ranked below word matches. Stopwords are excluded; Turkish case folding applies. Controlled by `use_trigram`.
- Versioned generated columns: the upgrade rebuilds them in place and recomputes every row. This locks the index table while it runs, so upgrade large instances during a quiet period. No reindex is needed.

### Changed
- The trigram index moved from `title` to a lowercased `title_search` column, which typo-tolerant matching now uses as well.

## [1.1.1] - 2026-10-03

### Changed
- Supports Nextcloud 29–35. The full-text search interfaces and the server classes this app uses are unchanged through Nextcloud 35; checked with Psalm against the Nextcloud 34 and 35 APIs and with the framework's own test searches.
- CI covers Nextcloud 30/34/35 APIs and PHP 8.1–8.5, and the test suite now fails on PHP deprecation notices from the app.

## [1.1.0] - 2026-10-03

A rewrite. Version 1.0.0 did not implement Nextcloud's `IFullTextSearchPlatform` interface and could not be loaded by the Full Text Search framework, so there is no index data to migrate. After upgrading, run `occ fulltextsearch:index`.

### Fixed
- Implements the real `OCP\FullTextSearch\IFullTextSearchPlatform` interface (`setRunner`, `searchRequest`, `getDocument`, `deleteIndexes(array)`, …) and registers it with `<platform>` in `info.xml`.
- **Access control**: documents were visible to every user when their access data was empty, and shares were ignored. Visibility now follows ownership and shares to users, groups and teams, using the viewer identity the framework provides.
- File content arrives base64-encoded from the Files provider and was indexed as base64 text. It is now decoded and extracted.
- Raw SQL used table names without Nextcloud's prefix.
- The index table no longer uses Doctrine: PostgreSQL-specific column types on a prefixed table would break schema introspection, and with it every app's migrations. The table is created with raw SQL as `ftspg_<prefix>index`; the 1.0.0 table is dropped if present.
- Non-ASCII letters were stripped from queries (`\w` without the `u` flag), breaking Turkish and other languages.
- Uppercase Turkish text did not match lowercase searches because PostgreSQL lowercases `I` as `i` unless the database locale is `tr_TR`.
- Hyphens, apostrophes and stopword-only queries produced tsquery syntax errors.
- Excerpts could cut multibyte characters in half.
- Inserts were delete-then-insert without a transaction; they are now a single upsert.

### Added
- Query syntax matching the framework contract: optional words, `+required`, `-excluded`, `"phrases"`; words match as prefixes; documents containing every word rank first. Passes the searches in `occ fulltextsearch:test`.
- Weighted ranking (title > tags > parts > content) via a generated `tsvector` column, and `ts_headline` excerpts.
- Typo-tolerant title matching with `pg_trgm` when there are no exact results.
- Text extraction for OpenDocument and Office Open XML files, PDFs (with `pdftotext`), UTF-16 and Windows-1254 text.
- Partial updates keep stored content when only metadata changed.
- `occ fulltextsearch_pgsql:configure` with validation; languages are checked against the server's `pg_ts_config`.
- `max_content_size` and `pdftotext_path` settings; oversized documents fall back to title-only indexing with a warning instead of failing.
- Integration tests against real PostgreSQL, Psalm against `nextcloud/ocp`, and GitHub Actions CI.
- Full AGPL-3.0 license text.

### Removed
- The settings controller and its routes, and the unused `min_word_length` setting.
- Documentation describing features that did not exist; docs were rewritten to match the code.

### Changed
- Requires Nextcloud 29 or newer and PHP 8.1+.

## [1.0.0] - 2025-02-02

- Initial release.
