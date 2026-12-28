/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Every name src/ imports from @conduction/nextcloud-vue is one the installed
 * package really exports. A missing export does not fail the build: webpack
 * only warns, and the component renders as an unknown element. This happened
 * with CnEmptyContent, which the library keeps internal, in
 * FederatedPublicationView: the "could not be reached" state rendered blank.
 *
 * The suite aliases the library to a stub, so the export list is read from the
 * package's own ESM entry as text, following its `export * from '@nextcloud/vue'`.
 *
 * @spec openspec/specs/federation/spec.md
 */

import fs from 'fs'
import path from 'path'
import { describe, expect, it } from 'vitest'

const ROOT = path.resolve(__dirname, '../..')
const LIBRARY = '@conduction/nextcloud-vue'

/**
 * The names a module's ESM text exports, following `export * from` into
 * packages under node_modules.
 *
 * @param {string} file Absolute path of the ESM file.
 * @param {Set<string>} seen Files already read.
 * @return {Set<string>} The exported names.
 */
function exportedNames(file, seen = new Set()) {
	const names = new Set()
	if (seen.has(file)) return names
	seen.add(file)
	const text = fs.readFileSync(file, 'utf8')
	for (const block of text.matchAll(/export\s*\{([^}]*)\}/g)) {
		for (const spec of block[1].split(',')) {
			const parts = spec.trim().split(/\s+as\s+/)
			const name = parts[parts.length - 1].trim()
			if (name) names.add(name)
		}
	}
	for (const decl of text.matchAll(
		/export\s+(?:const|let|var|function\*?|class|async\s+function)\s+([A-Za-z_$][\w$]*)/g,
	)) {
		names.add(decl[1])
	}
	for (const star of text.matchAll(/export\s*\*\s*from\s*['"]([^'"]+)['"]/g)) {
		const target = star[1].startsWith('.')
			? path.resolve(path.dirname(file), star[1])
			: packageEntry(star[1])
		if (target) exportedNames(target, seen).forEach((name) => names.add(name))
	}
	return names
}

/**
 * The ESM entry file of an installed package.
 *
 * @param {string} name Package name.
 * @return {string|null} Absolute path, or null when it has no ESM entry.
 */
function packageEntry(name) {
	const dir = path.join(ROOT, 'node_modules', name)
	const pkg = JSON.parse(fs.readFileSync(path.join(dir, 'package.json'), 'utf8'))
	const root = pkg.exports?.['.']
	const entry =
		(root && typeof root === 'object' ? root.import : null) || pkg.module
	return entry ? path.join(dir, entry) : null
}

/**
 * Every source file under a directory.
 *
 * @param {string} dir Directory to walk.
 * @return {Array<string>} Files ending in .js, .ts or .vue, specs left out.
 */
function sourceFiles(dir) {
	return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
		const full = path.join(dir, entry.name)
		if (entry.isDirectory()) return sourceFiles(full)
		return /\.(js|ts|vue)$/.test(entry.name)
			&& !/\.spec\.[jt]s$/.test(entry.name)
			? [full]
			: []
	})
}

/**
 * The names a source text imports from the library, as `file: Name` pairs.
 *
 * @param {string} file Absolute path of the source file.
 * @return {Array<{file: string, name: string}>} The imported names.
 */
function libraryImports(file) {
	const text = fs.readFileSync(file, 'utf8')
	const pattern =
		/import\s*\{([^}]*)\}\s*from\s*['"]@conduction\/nextcloud-vue['"]/g
	return [...text.matchAll(pattern)].flatMap((match) =>
		match[1]
			.split(',')
			.map((spec) =>
				spec
					.trim()
					.split(/\s+as\s+/)[0]
					.trim(),
			)
			.filter(Boolean)
			.map((name) => ({ file: path.relative(ROOT, file), name })),
	)
}

describe('named imports from @conduction/nextcloud-vue', () => {
	const exported = exportedNames(packageEntry(LIBRARY))
	const imports = sourceFiles(path.join(ROOT, 'src')).flatMap(libraryImports)

	it('reads a real export list and finds the imports', () => {
		expect(exported.has('CnDetailCard')).toBe(true)
		expect(exported.has('NcEmptyContent')).toBe(true)
		expect(imports.length).toBeGreaterThan(50)
	})

	it('imports only names the package exports', () => {
		const missing = imports
			.filter(({ name }) => !exported.has(name))
			.map(({ file, name }) => `${file}: ${name}`)
		expect(missing).toEqual([])
	})
})
