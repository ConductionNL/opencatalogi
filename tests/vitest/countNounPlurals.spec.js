/**
 * The count nouns of the facet list and the mass publish dialog go through n(), and
 * every locale carries a form for each index its own plural rule asks for: an array
 * shorter than the index getPlural returns renders a blank label.
 *
 * SPDX-License-Identifier: EUPL-1.2
 */
import fs from 'node:fs'
import path from 'node:path'
import vm from 'node:vm'
import { describe, expect, it } from 'vitest'

const L10N_DIR = path.resolve(__dirname, '../../l10n')

// The library's own rule, not the stub vitest aliases `@nextcloud/l10n` to: the
// index it returns is the element that renders.
const { getPlural } = await import(
	path.resolve(__dirname, '../../node_modules/@nextcloud/l10n/dist/index.mjs')
)

const PLURALS = [
	['{count} item', '{count} items', ['{count}']],
	[
		'Publish {count} of {total} publication',
		'Publish {count} of {total} publications',
		['{count}', '{total}'],
	],
	['Publish {count} publication', 'Publish {count} publications', ['{count}']],
]

const COUNTS = [0, 1, 2, 3, 4, 5, 11, 12, 21, 22, 25, 101, 102, 111]

function catalogue(file) {
	let translations = null
	vm.runInNewContext(fs.readFileSync(path.join(L10N_DIR, file), 'utf8'), {
		OC: {
			L10N: {
				register: (app, t) => {
					translations = t
				},
			},
		},
	})
	return translations
}

const locales = fs
	.readdirSync(L10N_DIR)
	.filter((f) => f.endsWith('.js') && f !== 'en.js')

describe('count nouns of the facet list and the mass publish dialog', () => {
	it('ships a browser catalogue per locale', () => {
		expect(locales.length).toBeGreaterThan(30)
	})

	it.each(locales)('%s renders a filled form for every count', (file) => {
		const locale = file.replace(/\.js$/, '')
		const translations = catalogue(file)
		for (const [singular, plural, placeholders] of PLURALS) {
			const forms = translations[`_${singular}_::_${plural}_`]
			expect(Array.isArray(forms), `${locale}: ${singular}`).toBe(true)
			for (const count of COUNTS) {
				const form = forms[getPlural(count, locale)]
				expect(form, `${locale}: ${singular} at ${count}`).toBeTruthy()
				for (const placeholder of placeholders) {
					expect(form).toContain(placeholder)
				}
			}
		}
	})

	it('no longer carries the old plural-only keys in a translated locale', () => {
		const nl = catalogue('nl.js')
		expect(nl['Publish {count} publications']).toBeUndefined()
		expect(nl['Publish {count} of {total} publications']).toBeUndefined()
	})
})
