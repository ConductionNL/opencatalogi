/**
 * SPDX-FileCopyrightText: 2026 Conduction / OpenCatalogi Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Theming rules (THM-001, THM-002): stylelint refuses a hex literal in a Vue
 * style block unless the line carries the documented exception, and the JSON
 * modals take their highlight tokens from the one shared stylesheet with no
 * hex palette of their own.
 *
 * @spec openspec/specs/frontend-theming/spec.md
 */

import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { join, resolve } from 'node:path'
import stylelint from 'stylelint'
import { describe, expect, it } from 'vitest'

const ROOT = resolve(__dirname, '..', '..')
const require = createRequire(import.meta.url)
const config = require(join(ROOT, 'stylelint.config.js'))

const JSON_MODALS = [
	'DownloadObject',
	'ObjectModal',
	'UploadObject',
	'MergeObject',
	'MigrationObject',
].map((name) => `src/modals/object/${name}.vue`)

/**
 * Lint one Vue file's source with the repository's stylelint config.
 *
 * @param {string} code The file source.
 * @return {Promise<Array<{rule: string, line: number}>>} The warnings.
 */
async function lint(code) {
	const result = await stylelint.lint({
		code,
		codeFilename: join(ROOT, 'src/Example.vue'),
		config,
		configBasedir: ROOT,
	})
	return result.results.flatMap((entry) => entry.warnings)
}

describe('stylelint refuses new hex literals', () => {
	it('fails a hex colour in a Vue style block', async () => {
		const warnings = await lint(
			'<template><div /></template>\n<style scoped>\n.a {\n\tcolor: #123456;\n}\n</style>\n',
		)
		expect(warnings.map((warning) => warning.rule)).toContain('color-no-hex')
	})

	it('accepts the documented var() fallback exception, and a variable', async () => {
		const warnings = await lint(
			'<template><div /></template>\n<style scoped>\n.a {\n\t/* stylelint-disable-next-line color-no-hex */\n\tcolor: var(--color-main-text, #222222);\n\tbackground: var(--color-main-background);\n}\n</style>\n',
		)
		expect(
			warnings.filter((warning) => warning.rule === 'color-no-hex'),
		).toEqual([])
	})
})

describe('one source of truth for highlight tokens', () => {
	it('holds the tokens in the shared stylesheet', () => {
		expect(
			readFileSync(join(ROOT, 'src/css/json-highlight.css'), 'utf8').length,
		).toBeGreaterThan(0)
	})

	for (const file of JSON_MODALS) {
		it(`${file} imports it and keeps no hex palette of its own`, () => {
			const source = readFileSync(join(ROOT, file), 'utf8')
			expect(source).toContain("import '../../css/json-highlight.css'")
			const styles = [...source.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)]
				.map((match) => match[1])
				.join('\n')
			expect(styles.match(/#[0-9a-fA-F]{3,8}\b/g) ?? []).toEqual([])
		})
	}
})
