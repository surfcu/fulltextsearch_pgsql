/**
 * Admin panel for the PostgreSQL search platform. Plain script, no build step.
 * Saves every field in one PUT; the server validates them all before storing any.
 */
(function () {
	'use strict'

	const APP = 'fulltextsearch_pgsql'
	const tr = (text, vars) => (typeof window.t === 'function' ? window.t(APP, text, vars) : text)

	function requestToken() {
		return document.head.dataset.requesttoken || (window.OC && window.OC.requestToken) || ''
	}

	function renderStatus(list, status) {
		const unknown = tr('unknown')
		const rows = [
			[tr('Database'), status.postgres ? tr('PostgreSQL') : tr('Not PostgreSQL: this platform cannot work'), status.postgres],
			[tr('Database locale'), status.locale_folding !== false ? tr('supports non-ASCII case folding') : tr('case folding and non-ASCII accent matching are disabled due to database locale (LC_CTYPE)'), status.locale_folding !== false],
			[tr('Indexed documents'), status.documents === null ? unknown : String(status.documents), status.documents !== null],
			[tr('Documents per language'), status.by_language && Object.keys(status.by_language).length
				? Object.entries(status.by_language).map(([language, count]) => language + ' ' + count).join(' · ')
				: tr('none yet'), true],
			[tr('Vocabulary words'), status.words === null ? unknown : String(status.words), true],
			[tr('pg_trgm extension'), status.pg_trgm ? tr('available') : tr('missing: no substring matching or spelling correction'), status.pg_trgm],
			[tr('pdftotext'), status.pdftotext || tr('not found'), true],
			[tr('Built-in PDF parser'), status.pdfparser ? tr('available') : tr('missing from this installation'), status.pdfparser],
			[tr('catdoc (.doc, .xls, .ppt)'), status.catdoc || tr('not found: these files are indexed by name only'), status.catdoc !== null],
			[tr('dwg2dxf (.dwg drawings)'), status.dwg2dxf || tr('not found: .dwg files are indexed by name only'), status.dwg2dxf !== null],
			[tr('PDF files are read with'), {
				pdftotext: 'pdftotext',
				pdfparser: tr('the built-in parser'),
			}[status.pdf_tool] || tr('nothing: PDFs are indexed by name only'), status.pdf_tool !== null],
		]
		list.replaceChildren(...rows.map(([label, value, ok]) => {
			const item = document.createElement('li')
			item.className = ok ? 'ftspg-ok' : 'ftspg-warn'
			const name = document.createElement('span')
			name.className = 'ftspg-status-label'
			name.textContent = label
			const text = document.createElement('span')
			text.textContent = value
			item.append(name, text)
			return item
		}))
	}

	/**
	 * The "language" setting is the main language followed by the ticked extra languages.
	 * The main language is never offered as an extra, and at most data-max extras can be on.
	 * Preserves the stored order of extra languages, appending newly checked languages.
	 */
	function syncLanguages(form) {
		const primary = form.querySelector('[data-role="primary-language"]')
		const fieldset = form.querySelector('.ftspg-languages')
		const hidden = form.querySelector('input[type="hidden"][name="language"]')
		if (!primary || !fieldset || !hidden) {
			return
		}
		const max = Number(fieldset.dataset.max) || 4
		const boxes = [...fieldset.querySelectorAll('[data-role="extra-language"]')]
		for (const box of boxes) {
			if (box.value === primary.value) {
				box.checked = false
			}
		}
		const checked = boxes.filter((box) => box.checked)
		for (const box of boxes) {
			box.disabled = box.value === primary.value || (!box.checked && checked.length >= max)
		}

		// Keep the stored order of extra languages, appending newly checked languages
		const currentSelected = hidden.value.split(',').map((s) => s.trim()).filter(Boolean)
		const currentExtras = currentSelected.slice(1)
		const checkedValues = new Set(checked.map((box) => box.value))
		const orderedExtras = currentExtras.filter((lang) => checkedValues.has(lang))
		for (const box of checked) {
			if (!orderedExtras.includes(box.value)) {
				orderedExtras.push(box.value)
			}
		}

		hidden.value = [primary.value, ...orderedExtras].join(',')
	}

	function collect(form) {
		const settings = {}
		for (const field of form.elements) {
			if (!field.name) {
				continue
			}
			if (field.type === 'checkbox') {
				settings[field.name] = field.checked
			} else if (field.type === 'number') {
				settings[field.name] = Number(field.value)
			} else {
				settings[field.name] = field.value.trim()
			}
		}
		return settings
	}

	function init() {
		const root = document.getElementById('ftspg-settings')
		if (!root) {
			return
		}
		const form = root.querySelector('.ftspg-form')
		const statusList = root.querySelector('.ftspg-status')
		const message = root.querySelector('.ftspg-message')
		const reindex = root.querySelector('.ftspg-reindex')
		const button = form.querySelector('button[type="submit"]')

		syncLanguages(form)
		form.addEventListener('change', (event) => {
			if (event.target.matches('[data-role="primary-language"], [data-role="extra-language"]')) {
				syncLanguages(form)
			}
		})

		try {
			renderStatus(statusList, JSON.parse(root.dataset.status))
		} catch (e) {
			// Status is informative only; the form still works without it.
		}

		form.addEventListener('submit', async (event) => {
			event.preventDefault()
			if (!form.reportValidity()) {
				return
			}
			button.disabled = true
			message.className = 'ftspg-message'
			message.textContent = tr('Saving…')
			try {
				const response = await fetch(root.dataset.saveUrl, {
					method: 'PUT',
					headers: {
						'Content-Type': 'application/json',
						Accept: 'application/json',
						requesttoken: requestToken(),
					},
					body: JSON.stringify({ settings: collect(form) }),
				})
				const data = await response.json().catch(() => ({}))
				if (!response.ok) {
					throw new Error(data.message || tr('Could not save the settings ({status})', { status: response.status }))
				}
				message.classList.add('ftspg-success')
				message.textContent = tr('Saved')
				if (data.languageChanged) {
					reindex.hidden = false
				}
				if (data.status) {
					renderStatus(statusList, data.status)
				}
			} catch (error) {
				message.classList.add('ftspg-error')
				message.textContent = error.message
			} finally {
				button.disabled = false
			}
		})
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init)
	} else {
		init()
	}
})()
