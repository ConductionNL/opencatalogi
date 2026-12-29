#!/usr/bin/env node
// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// build-l10n-js.js — generate l10n/<locale>.js and l10n/<locale>.json from
// the source catalogue l10n/source/<locale>.json.
//
// WHY THIS EXISTS
//
//   Nextcloud loads a locale catalogue in TWO formats and neither substitutes
//   for the other:
//
//     l10n/<locale>.json — read server-side by PHP `$l->t()`.
//     l10n/<locale>.js   — an `OC.L10N.register(<appId>, {…}, <pluralForm>)`
//                          call, the ONLY thing the browser ever sees. Raw
//                          JSON is not served from an app directory at all:
//                          `/custom_apps/humaniq/l10n/nl.json` is a 404.
//
//   The pair was hand-maintained, which is exactly the shape of drift the
//   parity guard exists to catch: a key added to the .json and forgotten in
//   the .js renders in English for every browser while every server-rendered
//   string is Dutch, and nothing throws. Deriving the .js removes the chance
//   to forget.
//
//   `npm run check:l10n` still asserts the two carry identical pairs — this
//   script makes that assertion cheap to satisfy rather than replacing it.
//
//   Both are generated from l10n/source/<locale>.json, the one file a human
//   edits. The server's l10n/<locale>.json holds only the BACKEND SLICE: the
//   keys scripts/backend-l10n-keys.js finds in the server tree, minus every
//   entry equal to its own key (PHP's t() and n() fall back to the key). PHP
//   decodes the whole file the first time a request translates one
//   opencatalogi string, and the dashboard widgets translate their titles on
//   every Dashboard and launchpad render. Decision: FINISH-ORDER.md
//   DECISIONS, 29 Nov 2026, "fleet backend l10n catalogue size", option (a);
//   dossiq, pipelinq, portaliq, learniq and decidiq did the same. Nextcloud
//   lists an app's languages from the *.json files directly in l10n/, so
//   l10n/source/ is never read as a language.
//
// EVERY locale in l10n/source/ is generated, not just en/nl. larpinq ships 37 locale
// catalogues and had .js for none of them, so 35 languages' translations were
// unreachable on top of the two this script was first written for.
//
// pluralForm: taken from the catalogue when it declares one. When it does not,
// the fallback is the two-form rule `nplurals=2; plural=(n != 1);` — which is
// what every generated catalogue in this fleet already carries, including for
// languages that genuinely have more forms (cs, pl, ru). That is a known
// simplification, not a verified per-language rule: a catalogue that starts
// using plural strings in such a language needs its real rule declared in the
// JSON, which this script will then honour.
//
// Usage:
//   node scripts/build-l10n-js.js            (npm run l10n:build)
//   node scripts/build-l10n-js.js --check    exit 1 if any generated file is stale
//
// Exit codes:
//   0 — every generated file written (or already current, under --check)
//   1 — a catalogue is malformed, or --check found a stale generated file

'use strict'

const {
	libraryEntries,
} = require('@conduction/nextcloud-vue/scripts/library-l10n-entries.js')
const fs = require('fs')
const path = require('path')

const REPO_ROOT = path.resolve(__dirname, '..')

/** Fallback when a catalogue declares no pluralForm — see the header note. */
const DEFAULT_PLURAL_FORM = 'nplurals=2; plural=(n != 1);'
const L10N_DIR = path.join(REPO_ROOT, 'l10n')
const SOURCE_DIR = path.join(L10N_DIR, 'source')

/**
 * The app id the browser catalogue must register under. Read from
 * appinfo/info.xml rather than hard-coded: this app has already been renamed
 * once (hrmq -> humaniq), and a catalogue registered under the old id is
 * silently ignored by `t()` — every string falls back to its English key with
 * no error anywhere.
 *
 * @return {string} the <id> declared in appinfo/info.xml
 */
function appId() {
	const xml = fs.readFileSync(path.join(REPO_ROOT, 'appinfo', 'info.xml'), 'utf8')
	const match = xml.match(/<id>([^<]+)<\/id>/)
	if (match === null) {
		console.error('appinfo/info.xml declares no <id>')
		process.exit(1)
	}
	return match[1].trim()
}

/**
 * Render one catalogue as the `OC.L10N.register` call the browser expects.
 *
 * @param {string} id - the app id to register under
 * @param {object} translations - key -> translation
 * @param {string} pluralForm - the catalogue's gettext plural rule
 * @return {string} the .js file body
 */
function renderJs(id, translations, pluralForm) {
	const body = Object.keys(translations)
		.map(
			(key) =>
				`        ${JSON.stringify(key)}: ${JSON.stringify(translations[key])}`,
		)
		.join(',\n')
	return [
		'OC.L10N.register(',
		`    ${JSON.stringify(id)},`,
		'    {',
		// An empty catalogue (en.js once every English entry equals its key)
		// renders as `{}` over two lines, without a blank line inside.
		...(body === '' ? [] : [body]),
		'    },',
		`    ${JSON.stringify(pluralForm)}`,
		')',
		'',
	].join('\n')
}

/**
 * The entries a locale's browser catalogue carries.
 *
 * For English (`en` and `en_*`) an entry whose translation equals its key is
 * dropped: `t()` already falls back to the key, so those entries only cost
 * bytes on every page load (in filinq en.js was 469 KB, almost all of it key -> key).
 * Every other locale keeps every entry, identical or not, because there an
 * identical value is a real translation choice. The .json stays complete; it
 * (l10n/source/) is what the parity checks read.
 *
 * @spec ADR-124 (speed budget: page usable <= 300 ms warm)
 * @param {string} locale - the catalogue's locale, e.g. `en`, `en_GB`, `nl`
 * @param {object} translations - key -> translation, as in the .json
 * @return {object} the entries to register in the browser
 */
function browserEntries(locale, translations) {
	if (locale !== 'en' && !locale.startsWith('en_')) {
		return translations
	}
	const kept = {}
	for (const key of Object.keys(translations)) {
		if (translations[key] !== key) {
			kept[key] = translations[key]
		}
	}
	return kept
}

/**
 * Whether an entry renders the same as having no entry: a string equal to its
 * key, or a plural `_<singular>_::_<plural>_` whose forms are exactly that
 * singular and plural (PHP's n() falls back to them).
 *
 * @param {string} key - the catalogue key
 * @param {string|string[]} value - its translation
 * @return {boolean} true when dropping the entry changes nothing PHP renders
 */
function isIdentity(key, value) {
	if (typeof value === 'string') {
		return value === key
	}
	const plural = /^_(.*)_::_(.*)_$/s.exec(key)
	return (
		plural !== null
		&& Array.isArray(value)
		&& value.length === 2
		&& value[0] === plural[1]
		&& value[1] === plural[2]
	)
}

/**
 * The entries the server needs from one catalogue: the backend keys only,
 * without the entries that equal their key.
 *
 * @param {object} translations - key -> translation (the source catalogue)
 * @param {Set<string>} backendKeys - the keys the server tree can translate
 * @return {object} key -> translation, as PHP reads it
 */
function backendEntries(translations, backendKeys) {
	const kept = {}
	for (const key of Object.keys(translations)) {
		if (backendKeys.has(key) && !isIdentity(key, translations[key])) {
			kept[key] = translations[key]
		}
	}
	return kept
}

/**
 * Render the server catalogue, in the layout the source uses.
 *
 * @param {object} doc - the source document (its fields other than `translations` are kept)
 * @param {object} translations - key -> translation
 * @return {string} the .json file body
 */
function renderBackendJson(doc, translations) {
	return JSON.stringify({ ...doc, translations }, null, 4) + '\n'
}

/**
 * Write one generated file, or under --check only record it as stale.
 *
 * @param {string} rel - the path under the repository root
 * @param {string} rendered - what the file must hold
 * @param {number} keys - how many entries it carries
 * @param {{check: boolean, stale: string[]}} run - the mode and the stale list
 */
function syncFile(rel, rendered, keys, run) {
	const file = path.join(REPO_ROOT, rel)
	const current = fs.existsSync(file) ? fs.readFileSync(file, 'utf8') : null
	if (current === rendered) {
		console.log(`  ✓ ${rel} up to date (${keys} keys)`)
	} else if (run.check) {
		run.stale.push(rel)
	} else {
		fs.writeFileSync(file, rendered)
		console.log(`  ✎ ${rel} written (${keys} keys)`)
	}
}

/**
 * Parse l10n/source/<locale>.json; exits 1 when it does not parse or has no
 * `translations`.
 *
 * @param {string} locale - the locale name
 * @return {object} the parsed document
 */
function readCatalogue(locale) {
	let doc
	try {
		doc = JSON.parse(
			fs.readFileSync(path.join(SOURCE_DIR, `${locale}.json`), 'utf8'),
		)
	} catch (error) {
		console.error(`l10n/source/${locale}.json does not parse: ${error.message}`)
		process.exit(1)
	}
	if (doc.translations === undefined) {
		console.error(`l10n/source/${locale}.json is missing "translations"`)
		process.exit(1)
	}
	return doc
}

/**
 * Generate (or under --check verify) the server slice and the browser
 * catalogue of every locale.
 */
function main() {
	const backend = require('./backend-l10n-keys.js')
	const run = { check: process.argv.includes('--check'), stale: [] }
	const id = appId()
	const literals = backend.scan(REPO_ROOT).literals

	const locales = (fs.existsSync(SOURCE_DIR) ? fs.readdirSync(SOURCE_DIR) : [])
		// Dotfiles are never locale catalogues.
		.filter((f) => f.endsWith('.json') && !f.startsWith('.'))
		.map((f) => f.slice(0, -5))
		.sort()
	if (locales.length === 0) {
		console.error(
			'l10n/source/ holds no <locale>.json catalogue to generate from',
		)
		process.exit(1)
	}

	for (const locale of locales) {
		const doc = readCatalogue(locale)

		// Per locale, from that locale's own keys: a catalogue can carry a key
		// English lacks, and PHP translates it all the same.
		const backendKeys = new Set(
			backend.backendKeys(Object.keys(doc.translations), literals),
		)
		const kept = backendEntries(doc.translations, backendKeys)
		syncFile(
			`l10n/${locale}.json`,
			renderBackendJson(doc, kept),
			Object.keys(kept).length,
			run,
		)

		// The library's strings ride in the app's own catalogue, so Nextcloud
		// serves only the reader's language and nothing is bundled. The app wins
		// on a shared key, also where its entry is an identity one that
		// browserEntries drops: in English the app's key is its own text.
		const library = libraryEntries(locale)
		for (const key of Object.keys(doc.translations)) {
			delete library[key]
		}
		const entries = {
			...library,
			...browserEntries(locale, doc.translations),
		}
		syncFile(
			`l10n/${locale}.js`,
			renderJs(id, entries, doc.pluralForm || DEFAULT_PLURAL_FORM),
			Object.keys(entries).length,
			run,
		)
	}

	if (run.stale.length > 0) {
		console.error('')
		console.error(`Stale generated catalogue: ${run.stale.join(', ')}`)
		console.error(
			'Edit l10n/source/<locale>.json only, then run `npm run l10n:build` and commit the result.',
		)
		process.exit(1)
	}
}

if (require.main === module) {
	main()
}

module.exports = { backendEntries, browserEntries, isIdentity, renderJs }
