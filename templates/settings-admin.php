<?php
/**
 * @var \OCP\IL10N $l
 * @var array{config: array<string, mixed>, defaults: array<string, mixed>, languages: list<string>,
 *            selectedLanguages: non-empty-list<string>, maxLanguages: int,
 *            pdfExtractors: list<string>, status: array<string, mixed>, saveUrl: string} $_
 */
$config = $_['config'];
?>
<div id="ftspg-settings" class="section"
	data-save-url="<?php p($_['saveUrl']); ?>"
	data-status="<?php p((string)json_encode($_['status'])); ?>">
	<h2><?php p($l->t('PostgreSQL search platform')); ?></h2>
	<p class="settings-hint">
		<?php p($l->t('Settings for the PostgreSQL platform of Full text search. The same settings are available with occ fulltextsearch_pgsql:configure.')); ?>
	</p>

	<h3><?php p($l->t('Status')); ?></h3>
	<ul class="ftspg-status" aria-live="polite">
		<?php if (isset($_['status']['locale_folding']) && $_['status']['locale_folding'] === false): ?>
			<li class="ftspg-warn">
				<span class="ftspg-status-label"><?php p($l->t('Database locale')); ?></span>
				<span><?php p($l->t('case folding and non-ASCII accent matching are disabled due to database locale (LC_CTYPE)')); ?></span>
			</li>
		<?php endif; ?>
	</ul>

	<form class="ftspg-form">
		<h3><?php p($l->t('Languages')); ?></h3>
		<?php $primary = $_['selectedLanguages'][0]; ?>
		<p class="ftspg-field">
			<label for="ftspg-language"><?php p($l->t('Main language')); ?></label>
			<select id="ftspg-language" data-role="primary-language">
				<?php foreach ($_['languages'] as $language): ?>
					<option value="<?php p($language); ?>"<?php if ($language === $primary): ?> selected<?php endif; ?>><?php p($language); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<p class="settings-hint">
			<?php p($l->t('Used for stemming and stop words, and for documents whose language cannot be told, such as files with no text.')); ?>
		</p>
		<fieldset class="ftspg-languages" data-max="<?php p((string)($_['maxLanguages'] - 1)); ?>">
			<legend><?php p($l->t('Also detect')); ?></legend>
			<p class="settings-hint">
				<?php p($l->t('Each document is indexed in the language it is written in, among the main language and these, and searches look in all of them. Pick only the languages your documents use: each one adds a little work to indexing and searching (at most %s).', [(string)($_['maxLanguages'] - 1)])); ?>
			</p>
			<div class="ftspg-language-grid">
				<?php foreach ($_['languages'] as $language): ?>
					<span class="ftspg-language-option">
						<input type="checkbox" class="checkbox" id="ftspg-lang-<?php p($language); ?>" data-role="extra-language" value="<?php p($language); ?>"
							<?php if (in_array($language, array_slice($_['selectedLanguages'], 1), true)): ?> checked<?php endif; ?>
							<?php if ($language === $primary): ?> disabled<?php endif; ?>>
						<label for="ftspg-lang-<?php p($language); ?>"><?php p($language); ?></label>
					</span>
				<?php endforeach; ?>
			</div>
			<input type="hidden" name="language" value="<?php p(implode(',', $_['selectedLanguages'])); ?>">
		</fieldset>

		<h3><?php p($l->t('Matching')); ?></h3>
		<p class="ftspg-field">
			<input type="checkbox" class="checkbox" id="ftspg-use-trigram" name="use_trigram"<?php if ($config['use_trigram']): ?> checked<?php endif; ?>>
			<label for="ftspg-use-trigram"><?php p($l->t('Match words inside titles and file names (needs pg_trgm)')); ?></label>
		</p>
		<p class="ftspg-field">
			<input type="checkbox" class="checkbox" id="ftspg-typo-correction" name="typo_correction"<?php if ($config['typo_correction']): ?> checked<?php endif; ?>>
			<label for="ftspg-typo-correction"><?php p($l->t('Correct typos and missing accents from the indexed vocabulary')); ?></label>
		</p>
		<p class="ftspg-field">
			<label for="ftspg-max-results"><?php p($l->t('Maximum results per search')); ?></label>
			<input type="number" id="ftspg-max-results" name="max_results" min="1" max="10000" required
				value="<?php p((string)$config['max_results']); ?>">
		</p>
		<p class="ftspg-field">
			<label for="ftspg-search-timeout"><?php p($l->t('Search timeout (seconds, 0 disables)')); ?></label>
			<input type="number" id="ftspg-search-timeout" name="search_timeout" min="0" max="300" required
				value="<?php p((string)$config['search_timeout']); ?>">
		</p>

		<p class="ftspg-field ftspg-field-wide">
			<label for="ftspg-synonyms"><?php p($l->t('Synonyms')); ?></label>
			<textarea id="ftspg-synonyms" name="synonyms" rows="6" spellcheck="false"
				placeholder="<?php p("betonarme, BA\nyangın merdiveni, YM\nbill of quantities, BOQ, metraj"); ?>"><?php p($config['synonyms']); ?></textarea>
		</p>
		<p class="settings-hint">
			<?php p($l->t('One group of terms that mean the same per line, separated by commas. Searching for any of them also finds the others; case and accents do not matter. A term of several words matches as a phrase, and is expanded when searched in quotes. Takes effect immediately, no re-indexing needed.')); ?>
		</p>

		<h3><?php p($l->t('Ranking')); ?></h3>
		<p class="settings-hint">
			<?php p($l->t('How much a match in each part of a document counts when ordering results, from 0 to 100. Documents containing every search word still come first. The defaults are PostgreSQL\'s own: a word in the title counts ten times as much as in the text.')); ?>
		</p>
		<?php
		$weightLabels = [
			'rank_weight_title' => $l->t('Title and file name'),
			'rank_weight_tags' => $l->t('Tags'),
			'rank_weight_parts' => $l->t('Comments and other parts'),
			'rank_weight_content' => $l->t('Document text'),
		];
foreach ($weightLabels as $key => $label): ?>
			<p class="ftspg-field">
				<label for="ftspg-<?php p(str_replace('_', '-', $key)); ?>"><?php p($label); ?></label>
				<input type="number" id="ftspg-<?php p(str_replace('_', '-', $key)); ?>" name="<?php p($key); ?>" min="0" max="100" step="1" required
					value="<?php p((string)$config[$key]); ?>">
			</p>
		<?php endforeach; ?>

		<h3><?php p($l->t('Content extraction')); ?></h3>
		<p class="ftspg-field">
			<label for="ftspg-pdf-extractor"><?php p($l->t('Read PDF files with')); ?></label>
			<select id="ftspg-pdf-extractor" name="pdf_extractor">
				<?php
				$labels = [
					'auto' => $l->t('pdftotext when installed, otherwise the built-in parser'),
					'pdftotext' => $l->t('pdftotext only'),
					'pdfparser' => $l->t('Built-in parser only'),
				];
foreach ($_['pdfExtractors'] as $extractor): ?>
					<option value="<?php p($extractor); ?>"<?php if ($extractor === $config['pdf_extractor']): ?> selected<?php endif; ?>><?php p($labels[$extractor] ?? $extractor); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<p class="settings-hint">
			<?php p($l->t('pdftotext (poppler-utils) is faster and copes with more files. The built-in parser needs nothing installed, but uses more memory and skips files over 64 MB.')); ?>
		</p>
		<p class="ftspg-field">
			<label for="ftspg-max-content-size"><?php p($l->t('Text kept per document (bytes)')); ?></label>
			<input type="number" id="ftspg-max-content-size" name="max_content_size" min="0" max="1000000" required
				value="<?php p((string)$config['max_content_size']); ?>">
		</p>
		<p class="settings-hint">
			<?php p($l->t('PostgreSQL limits each document\'s search data to 1 MB; text beyond this size is not indexed.')); ?>
		</p>
		<p class="ftspg-field">
			<input type="checkbox" class="checkbox" id="ftspg-index-drawings" name="index_drawings"<?php if ($config['index_drawings']): ?> checked<?php endif; ?>>
			<label for="ftspg-index-drawings"><?php p($l->t('Index text in CAD drawings (.dxf and .dwg)')); ?></label>
		</p>
		<p class="settings-hint">
			<?php p($l->t('Text, title-block attributes, dimension notes, layout and layer names. .dwg files need dwg2dxf from LibreDWG. Drawings already indexed by name are read when they next change.')); ?>
		</p>

		<p class="ftspg-actions">
			<button type="submit" class="primary"><?php p($l->t('Save')); ?></button>
			<span class="ftspg-message" role="status"></span>
		</p>
		<p class="ftspg-reindex" hidden>
			<?php p($l->t('The languages changed. Rebuild the index so existing documents are indexed in theirs:')); ?>
			<code>occ fulltextsearch:reset &amp;&amp; occ fulltextsearch:index</code>
		</p>
	</form>
</div>
