#!/usr/bin/env node
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
/* eslint-disable jsdoc/require-param */

/**
 * l10n/i18n consistency checker.
 *
 * Scans src/ (*.vue, *.js, *.ts) and compares against l10n/en.js.
 *
 * Reports:
 *   1. MISSING   — strings used via t('<app>', '...') but absent from en.js
 *   2. UNUSED    — keys defined in en.js with no matching t() call
 *   3. UNWRAPPED — string literals in .vue files that match an en.js key but
 *                  are not wrapped in t() (likely missing translation)
 *
 * Exits non-zero if any issues are found.
 */

const fs = require('fs')
const path = require('path')
const { loadSourceCatalogue, walk } = require('./lib/l10n.js')

const ROOT = path.resolve(__dirname, '..')
const SRC_DIR = path.join(ROOT, 'src')
const SCHEMA_DIR = path.join(ROOT, 'lib', 'Settings')
const L10N_FILE = path.join(ROOT, 'l10n', 'en.js')

const RED = '\x1b[31m'
const YELLOW = '\x1b[33m'
const GREEN = '\x1b[32m'
const CYAN = '\x1b[36m'
const DIM = '\x1b[2m'
const BOLD = '\x1b[1m'
const RESET = '\x1b[0m'

/**
 *
 */
function rel(p) {
	return path.relative(ROOT, p)
}

/**
 *
 */
function escapeRegex(s) {
	return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

/**
 * Extract t('<app>', '...') calls.
 * Captures simple string-literal args (single or double quotes, with escapes).
 * Returns { found: Map<key, [{file,line}]>, unanalyzable: [{file,line,snippet}] }.
 */
function extractTCalls(files, app) {
	const found = new Map()
	const unanalyzable = []

	const tCallRe = new RegExp(
		`\\bt\\s*\\(\\s*(['"])${escapeRegex(app)}\\1\\s*,\\s*`,
		'g',
	)

	for (const file of files) {
		const text = fs.readFileSync(file, 'utf8')
		const lineStarts = [0]
		for (let i = 0; i < text.length; i++) {
			if (text.charCodeAt(i) === 10) lineStarts.push(i + 1)
		}
		const posToLine = (pos) => {
			let lo = 0
			let hi = lineStarts.length - 1
			while (lo < hi) {
				const mid = (lo + hi + 1) >> 1
				if (lineStarts[mid] <= pos) lo = mid
				else hi = mid - 1
			}
			return lo + 1
		}

		let m
		tCallRe.lastIndex = 0
		while ((m = tCallRe.exec(text)) !== null) {
			const argStart = tCallRe.lastIndex
			const line = posToLine(m.index)
			const ch = text[argStart]
			if (ch === "'" || ch === '"') {
				let i = argStart + 1
				let value = ''
				let closed = false
				while (i < text.length) {
					const c = text[i]
					if (c === '\\' && i + 1 < text.length) {
						const n = text[i + 1]
						if (n === 'n') value += '\n'
						else if (n === 't') value += '\t'
						else if (n === 'r') value += '\r'
						else value += n
						i += 2
						continue
					}
					if (c === ch) {
						closed = true
						break
					}
					if (c === '\n') break
					value += c
					i++
				}
				if (closed) {
					let j = i + 1
					while (j < text.length && (text[j] === ' ' || text[j] === '\t'))
						j++
					const next = text[j]
					if (next === ',' || next === ')') {
						if (!found.has(value)) found.set(value, [])
						found.get(value).push({ file, line })
						continue
					}
				}
				unanalyzable.push({
					file,
					line,
					snippet: text
						.slice(m.index, Math.min(m.index + 80, text.length))
						.replace(/\n/g, ' '),
				})
			} else {
				unanalyzable.push({
					file,
					line,
					snippet: text
						.slice(m.index, Math.min(m.index + 80, text.length))
						.replace(/\n/g, ' '),
				})
			}
		}

		// n('<app>', 'singular', 'plural', ...): the catalogue holds the
		// _singular_::_plural_ key translatePlural looks up, plus both forms.
		const nCallRe = new RegExp(
			`\\bn\\s*\\(\\s*(['"])${escapeRegex(app)}\\1\\s*,\\s*'((?:[^'\\\\\\n]|\\\\.)*)'\\s*,\\s*'((?:[^'\\\\\\n]|\\\\.)*)'`,
			'g',
		)
		while ((m = nCallRe.exec(text)) !== null) {
			const line = posToLine(m.index)
			const [one, many] = [m[2], m[3]].map((v) => v.replace(/\\(.)/g, '$1'))
			for (const key of [`_${one}_::_${many}_`, one, many]) {
				if (!found.has(key)) found.set(key, [])
				found.get(key).push({ file, line })
			}
		}
	}

	return { found, unanalyzable }
}

/**
 * Find unwrapped static string literals in .vue files that match an l10n key.
 *
 * Scope: only .vue <template> blocks. We look for:
 *   - text between tags:  >Some text<
 *   - quoted attribute values on non-bound attrs:  title="Some text"
 * and skip anything inside {{ ... }} or on :bound / v-on attributes.
 *
 * This is heuristic and can produce false positives; each hit is reported with
 * file:line so humans can audit.
 */
// Attributes whose value is an internal identifier (route name, slot key, etc.)
// rather than user-visible prose. Values on these attrs may coincidentally
// match an l10n key but must NOT be wrapped in t().
const NON_DISPLAY_ATTRS = new Set([
	'back-route', // Vue Router route name passed to $router.push({ name })
	// Form/DOM plumbing. `value` is the one that bit: eslint's
	// `vue/no-useless-v-bind` rewrites `:value="'concept'"` to the equivalent
	// static `value="concept"`, and the static form then looks exactly like a
	// display attribute to this scanner. The rendered markup is identical, so a
	// checker that passes before the rewrite and fails after it is reporting the
	// spelling, not the string. A form value is an identifier submitted to the
	// server — translating it would BREAK the filter it drives.
	'value',
	'name',
	'id',
	'key',
	'type',
	'href',
	'src',
	'for',
	'role',
	// The name of a material-design icon component (CnDeleteDialog and friends
	// resolve `actionIconName="Delete"` to the Delete icon). It renders an icon,
	// never text, so translating it would break the lookup. Compared lowercased.
	'actioniconname',
	'action-icon-name',
	'iconname',
	'icon-name',
])

/**
 *
 */
function findUnwrapped(vueFiles, keys) {
	const hits = []
	for (const file of vueFiles) {
		const text = fs.readFileSync(file, 'utf8')
		const tplMatch = text.match(/<template[^>]*>([\s\S]*?)<\/template>/)
		if (!tplMatch) continue
		const tpl = tplMatch[1]
		const tplOffset = tplMatch.index + tplMatch[0].indexOf(tpl)

		const lineStarts = [0]
		for (let i = 0; i < text.length; i++) {
			if (text.charCodeAt(i) === 10) lineStarts.push(i + 1)
		}
		const posToLine = (pos) => {
			let lo = 0
			let hi = lineStarts.length - 1
			while (lo < hi) {
				const mid = (lo + hi + 1) >> 1
				if (lineStarts[mid] <= pos) lo = mid
				else hi = mid - 1
			}
			return lo + 1
		}

		const textRe = />([^<>{}]+)</g
		let tm
		while ((tm = textRe.exec(tpl)) !== null) {
			const raw = tm[1]
			const trimmed = raw.trim()
			if (!trimmed) continue
			if (keys.has(trimmed)) {
				const absPos = tplOffset + tm.index + 1 + raw.indexOf(trimmed)
				hits.push({
					file,
					line: posToLine(absPos),
					key: trimmed,
					context: 'text',
				})
			}
		}

		const tagRe = /<[a-zA-Z][^>]*>/g
		let tag
		while ((tag = tagRe.exec(tpl)) !== null) {
			const tagText = tag[0]
			const tagAbs = tplOffset + tag.index
			const attrRe =
				/(\s)([:@]?[a-zA-Z_][\w-]*|v-[\w:.-]+)\s*=\s*("([^"]*)"|'([^']*)')/g
			let am
			while ((am = attrRe.exec(tagText)) !== null) {
				const name = am[2]
				if (
					name.startsWith(':')
					|| name.startsWith('@')
					|| name.startsWith('v-')
				)
					continue
				if (NON_DISPLAY_ATTRS.has(name.toLowerCase())) continue
				const value = am[4] !== undefined ? am[4] : am[5]
				const trimmed = value.trim()
				if (!trimmed) continue
				if (keys.has(trimmed)) {
					const valueOffsetInTag = am.index + am[0].indexOf(am[3]) + 1
					const absPos = tagAbs + valueOffsetInTag
					hits.push({
						file,
						line: posToLine(absPos),
						key: trimmed,
						context: `attr ${name}`,
					})
				}
			}
		}
	}
	return hits
}

/**
 *
 */
function printSection(title, color, body) {
	console.log(`${color}${BOLD}${title}${RESET}`)
	console.log(body)
	console.log('')
}

/**
 * Strings the SERVER translates, harvested from PHP `$l->t()` / `$l->n()`.
 *
 * WHY THIS IS NOT OPTIONAL.
 *
 * `l10n/<locale>.js` is GENERATED from `l10n/source/<locale>.json` by
 * build-l10n-js.js, which also writes the server slice PHP reads. So a key that
 * only PHP uses is necessarily present in the .js too — and this check, which
 * scanned nothing but src/, reported every one of them as an orphan.
 *
 * That made the two checks mutually unsatisfiable: `check:l10n` demanded those
 * keys be stripped from the .js, and `check:l10n-js` regenerated the .js from
 * the .json and put them straight back. Measured 2026-08-27 on opencatalogi:
 * 24 keys sat in exactly that trap, including "Not logged in" and
 * "Publication not found".
 *
 * Deleting them from the .json instead would have been worse — the server
 * would have rendered them untranslated, silently, in every locale.
 *
 * @return {Set<string>} Strings passed to a server-side translate call.
 */
function collectPhpTranslated() {
	const dirs = [
		path.join(ROOT, 'lib'),
		path.join(ROOT, 'templates'),
		path.join(ROOT, 'appinfo'),
	]
	const used = new Set()

	for (const dir of dirs) {
		if (!fs.existsSync(dir)) {
			continue
		}

		for (const file of walk(dir, ['.php'])) {
			const source = fs.readFileSync(file, 'utf8')
			// ->t('…') / ->n('…') and their double-quoted forms. Escapes are
			// honoured so a string containing a quote is captured whole rather
			// than truncated at it. A key split over lines as `'a' . 'b'` (the
			// 150-column limit forces it on long sentences) is joined back into
			// the one string the server translates.
			const patterns = [
				[
					/->[tn]\(\s*('(?:\\.|[^'\\])*'(?:\s*\.\s*'(?:\\.|[^'\\])*')*)/g,
					/'((?:\\.|[^'\\])*)'/g,
				],
				[
					/->[tn]\(\s*("(?:\\.|[^"\\])*"(?:\s*\.\s*"(?:\\.|[^"\\])*")*)/g,
					/"((?:\\.|[^"\\])*)"/g,
				],
			]
			for (const [re, part] of patterns) {
				let m
				while ((m = re.exec(source)) !== null) {
					const joined = [...m[1].matchAll(part)].map((p) => p[1]).join('')
					used.add(joined.replace(/\\(['"\\])/g, '$1'))
				}
			}
		}
	}

	return used
}

/**
 * Every user-visible string a PHP array DECLARES for the client to render.
 *
 * A third source of used keys, alongside `collectPhpTranslated()` and
 * `collectManifestStrings()`, and it exists for the same reason both of those
 * do: the string is live, and nothing this script scans can see that.
 *
 * The setup wizard's card step is the case that forced it. A `choice` step with
 * `optionsSource` carries NO options in the manifest — the server returns them,
 * so the label and the description of every card are PHP array values, and the
 * wizard translates each one client-side by literal lookup. To this script they
 * looked like orphans in `en.js`, and deleting them is the one outcome that
 * must not happen: the cards would render English inside a Dutch wizard, in
 * every locale, with nothing going red.
 *
 * The fields are the manifest collector's fields, because a PHP array using
 * `label` / `description` is the same kind of thing: data a renderer walks.
 * Adjacent string literals joined by `.` are read as one value — PHP wraps long
 * prose that way and a first-fragment-only match would silently miss it.
 *
 * @return {Set<string>} Strings a PHP array declares for the client.
 */
function collectPhpDeclared() {
	const FIELDS = [
		'title',
		'body',
		'task',
		'label',
		'description',
		'emptyText',
		'placeholder',
		'subtitle',
		'helpText',
	]
	const out = new Set()
	const dir = path.join(ROOT, 'lib')
	if (!fs.existsSync(dir)) {
		return out
	}

	// One quoted PHP string, escapes honoured.
	const PART = String.raw`'((?:\\.|[^'\\])*)'|"((?:\\.|[^"\\])*)"`

	for (const file of walk(dir, ['.php'])) {
		const source = fs.readFileSync(file, 'utf8')
		for (const field of FIELDS) {
			const re = new RegExp(
				String.raw`['"]${field}['"]\s*=>\s*\(?\s*((?:(?:${PART})\s*\.?\s*)+)`,
				'g',
			)
			let m
			while ((m = re.exec(source)) !== null) {
				const parts = [...m[1].matchAll(new RegExp(PART, 'g'))].map((q) =>
					(q[1] ?? q[2] ?? '').replace(/\\(['"\\])/g, '$1'),
				)
				const joined = parts.join('')
				if (joined.trim()) {
					out.add(joined)
				}
			}
		}
	}

	return out
}

/**
 * Every user-visible string the MANIFEST declares.
 *
 * The same shape as collectPhpTranslated(): a source of used keys that lives
 * outside the src/ scan, so a key it covers is not an orphan.
 *
 * Scanning .vue/.js/.ts finds t() calls and nothing else. The manifest is not
 * source the extractor reads; it is data the renderer walks. CnAppNav
 * translates `menu[].label`, CnPageHeader a page's `title` and `description`,
 * CnWalkthrough a step's `title` / `body` / `task` — each through the app's own
 * translate function, each looking up a key this checker could not see.
 *
 * Without this a LIVE manifest string reads as dead weight and gets deleted:
 * "Menu items" is declared by the manifest and was reported unused by this very
 * check, on a list of 113 keys proposed for removal.
 *
 * src/manifest.d/*.json counts too — merged at runtime via require.context, so
 * reading only src/manifest.json is blind to it. `_meta` is skipped: it is
 * per-fragment provenance, never rendered.
 *
 * @return {Set<string>} the manifest's user-visible strings
 */
function collectManifestStrings() {
	const FIELDS = new Set([
		'title',
		'body',
		'task',
		'label',
		'description',
		'emptyText',
		'placeholder',
		'subtitle',
		'helpText',
		// folderSidebar.allLabel, the "All" row of an index page's folder
		// sidebar (adopt-connection-registry's Integrations page).
		'allLabel',
		// An index page's Add button and the line under its list.
		'addLabel',
		'footerNote',
		// A search page's states (CnSearchPage translates them).
		'emptyLabel',
		'idleLabel',
		'loadingLabel',
		// A notice widget's text (CnNoticeWidget translates it).
		'text',
		// A file-pair widget's texts (CnFilePair translates them).
		'switchLabel',
		'openLabel',
		'noFileText',
		'findingsTitle',
		'countsText',
		'findingLinkLabel',
		'successMessage',
		'errorMessage',
	])
	// Widget templates the library translates before it fills them.
	const TEMPLATE_FIELDS = new Set(['caption', 'meta', 'trailing'])
	// A record-list template made of tokens only ("{title}") has no words to translate.
	const TOKENS_ONLY = /^\s*(\{[^{}]+\}\s*)+$/
	const out = new Set()
	const remember = (text) => {
		if (typeof text === 'string' && text.trim() && !TOKENS_ONLY.test(text)) {
			out.add(text)
		}
	}
	const visit = (node) => {
		if (Array.isArray(node)) {
			node.forEach(visit)
			return
		}
		if (node === null || typeof node !== 'object') return
		for (const [key, value] of Object.entries(node)) {
			if (key.startsWith('_')) continue
			if (FIELDS.has(key) && typeof value === 'string' && value.trim()) {
				if (!TOKENS_ONLY.test(value)) {
					out.add(value)
				}
			} else if (
				TEMPLATE_FIELDS.has(key)
				&& (typeof value === 'string' || Array.isArray(value))
			) {
				// A record-list or stat template: one string or a list of them.
				;[value].flat().forEach(remember)
			} else if (
				key === 'deleteDialog'
				&& value
				&& typeof value === 'object'
			) {
				// An index page's delete dialog: title, question and consequence line.
				Object.values(value).forEach(remember)
			} else if (key === 'meta' && value && Array.isArray(value.parts)) {
				value.parts.forEach(remember)
			} else if (
				key === 'pill'
				&& value
				&& value.labels
				&& typeof value.labels === 'object'
			) {
				Object.values(value.labels).forEach(remember)
			} else if (key === 'valueLabels' && value && typeof value === 'object') {
				// `{ field: { storedValue: "Label" } }`: the labels are shown translated.
				Object.values(value).forEach((labels) => {
					if (labels && typeof labels === 'object') {
						Object.values(labels)
							.filter(
								(label) => typeof label === 'string' && label.trim(),
							)
							.forEach((label) => out.add(label))
					}
				})
			} else {
				visit(value)
			}
		}
	}
	const candidates = [path.join(SRC_DIR, 'manifest.json')]
	const fragmentDir = path.join(SRC_DIR, 'manifest.d')
	if (fs.existsSync(fragmentDir)) {
		for (const name of fs.readdirSync(fragmentDir).sort()) {
			if (name.endsWith('.json')) candidates.push(path.join(fragmentDir, name))
		}
	}
	for (const file of candidates) {
		if (!fs.existsSync(file)) continue
		try {
			visit(JSON.parse(fs.readFileSync(file, 'utf8')))
		} catch (e) {
			// An unparseable manifest is check:manifest's finding, not this
			// script's. Say so rather than reporting a translation verdict over a
			// file that was never read.
			console.error(
				`[check-l10n] SKIP ${rel(file)}: unreadable (${e.message})`,
			)
		}
	}
	return out
}

/**
 * Every user-visible string a REGISTER SCHEMA declares.
 *
 * Third source of used keys that lives outside the src/ scan, after
 * collectPhpTranslated() and collectManifestStrings().
 *
 * A schema's `title`, a property's `title` / `description` and an enum's
 * `x-enum-labels` are what OpenRegister's form renderer puts on screen, each
 * looked up through this app's own catalogue. Nothing in src/ calls `t()` on
 * them, so without this every one of them reads as an orphan and gets
 * proposed for deletion: exactly the failure the manifest branch above exists
 * to prevent, one file tree over.
 *
 * Deliberately feeds the UNUSED filter only, never MISSING. Coverage of schema
 * strings is `check:schema-l10n`'s ratchet to hold; this check only owes them
 * the right not to be called dead.
 *
 * The collector mirrors scripts/check-schema-l10n.js so both checks agree on
 * what a schema string is.
 *
 * @return {Set<string>} the strings register schemas put on screen
 */
function collectSchemaStrings() {
	const out = new Set()
	const remember = (value) => {
		if (typeof value === 'string' && value.trim()) out.add(value)
	}
	const visit = (node) => {
		if (Array.isArray(node)) {
			node.forEach(visit)
			return
		}
		if (node === null || typeof node !== 'object') return
		const props = node.properties
		if (props !== null && typeof props === 'object' && !Array.isArray(props)) {
			remember(node.title)
			for (const prop of Object.values(props)) {
				if (prop === null || typeof prop !== 'object') continue
				remember(prop.title)
				remember(prop.description)
				for (const source of [prop, prop.items]) {
					if (source === null || typeof source !== 'object') continue
					const labels = source['x-enum-labels']
					if (labels === null || typeof labels !== 'object') continue
					Object.values(labels).forEach(remember)
				}
			}
		}
		Object.values(node).forEach(visit)
	}
	const files = []
	const gather = (dir) => {
		if (!fs.existsSync(dir)) return
		for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
			const full = path.join(dir, entry.name)
			if (entry.isDirectory()) gather(full)
			else if (entry.name.endsWith('.json')) files.push(full)
		}
	}
	gather(SCHEMA_DIR)
	for (const file of files) {
		try {
			visit(JSON.parse(fs.readFileSync(file, 'utf8')))
		} catch (e) {
			// An unparseable register fragment is check:manifest's finding, not
			// this script's.
			console.error(
				`[check-l10n] SKIP ${rel(file)}: unreadable (${e.message})`,
			)
		}
	}
	return out
}

/**
 *
 */
function main() {
	const { app, translations } = loadSourceCatalogue(path.dirname(L10N_FILE))
	const keys = new Set(Object.keys(translations))
	const files = walk(SRC_DIR, ['.vue', '.js', '.ts'])
	const vueFiles = files.filter((f) => f.endsWith('.vue'))

	const { found, unanalyzable } = extractTCalls(files, app)
	const usedKeys = new Set(found.keys())
	const phpKeys = collectPhpTranslated()
	const manifestKeys = collectManifestStrings()
	const phpDeclared = collectPhpDeclared()
	const schemaKeys = collectSchemaStrings()

	const missing = [...usedKeys, ...manifestKeys].filter((k) => !keys.has(k)).sort()
	// A key the SERVER translates is not an orphan, even though nothing in src/
	// references it — see collectPhpTranslated(). The same is true of a string
	// the MANIFEST declares — see collectManifestStrings() — and of one a
	// REGISTER SCHEMA declares — see collectSchemaStrings().
	const unused = [...keys]
		.filter(
			(k) =>
				!usedKeys.has(k)
				&& !phpKeys.has(k)
				&& !manifestKeys.has(k)
				&& !schemaKeys.has(k)
				&& !phpDeclared.has(k),
		)
		.sort()
	const unwrapped = findUnwrapped(vueFiles, keys)

	console.log(`${BOLD}${CYAN}${app} l10n check${RESET}`)
	console.log(
		`${DIM}Scanned ${files.length} files (${vueFiles.length} .vue), ${keys.size} keys in en.js; ${phpKeys.size} strings also translated server-side${RESET}`,
	)
	console.log('')

	if (missing.length) {
		const body = missing
			.map((k) => {
				// A key reaches MISSING from a t() call the extractor found, or
				// from a manifest field. Only the first has an entry in `found`,
				// so dereferencing it unguarded throws on every manifest string.
				const hits = found.get(k)
				const locs =
					hits === undefined
						? `${DIM}declared in src/manifest.json or src/manifest.d/${RESET}`
						: hits
								.map((l) => `${DIM}${rel(l.file)}:${l.line}${RESET}`)
								.join(', ')
				return `  ${RED}•${RESET} ${JSON.stringify(k)}\n    ${locs}`
			})
			.join('\n')
		printSection(`MISSING from l10n/en.js (${missing.length})`, RED, body)
	} else {
		printSection('MISSING from l10n/en.js (0)', GREEN, '  ✓ none')
	}

	if (unused.length) {
		const body = unused
			.map((k) => `  ${YELLOW}•${RESET} ${JSON.stringify(k)}`)
			.join('\n')
		printSection(`UNUSED keys in l10n/en.js (${unused.length})`, YELLOW, body)
	} else {
		printSection('UNUSED keys in l10n/en.js (0)', GREEN, '  ✓ none')
	}

	if (unwrapped.length) {
		const body = unwrapped
			.map(
				(h) =>
					`  ${YELLOW}•${RESET} ${JSON.stringify(h.key)} ${DIM}[${h.context}]${RESET}\n    ${DIM}${rel(h.file)}:${h.line}${RESET}`,
			)
			.join('\n')
		printSection(
			`UNWRAPPED literals matching an l10n key (${unwrapped.length})`,
			YELLOW,
			body,
		)
	} else {
		printSection(
			'UNWRAPPED literals matching an l10n key (0)',
			GREEN,
			'  ✓ none',
		)
	}

	if (unanalyzable.length) {
		const body = unanalyzable
			.map(
				(u) =>
					`  ${DIM}•${RESET} ${rel(u.file)}:${u.line}\n    ${DIM}${u.snippet}...${RESET}`,
			)
			.join('\n')
		printSection(
			`Unanalyzable t() calls — dynamic args, skipped (${unanalyzable.length})`,
			DIM,
			body,
		)
	}

	const total = missing.length + unused.length + unwrapped.length
	if (total > 0) {
		console.log(`${RED}${BOLD}✗ ${total} issue(s) found${RESET}`)
		process.exit(1)
	} else {
		console.log(`${GREEN}${BOLD}✓ all clean${RESET}`)
	}
}

main()
