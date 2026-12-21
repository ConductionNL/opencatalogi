/**
 * SPDX-FileCopyrightText: 2026 Conduction / OpenCatalogi Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * No lodash module is reachable from this app's own imports (FEP-001): no file
 * under src/ imports it by barrel or by module path, and it is not a declared
 * dependency. A module reached only through a shared dependency is outside the
 * requirement.
 *
 * @spec openspec/specs/frontend-performance/spec.md
 */

import { readdirSync, readFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const ROOT = resolve(__dirname, '..', '..')
const SOURCE = /\.(vue|js|ts)$/
const LODASH_IMPORT =
	/(\bfrom\s+|\brequire\(\s*|\bimport\(\s*)['"]lodash(\/[\w-]+)?['"]/

/**
 * Every source file under a directory.
 *
 * @param {string} dir The directory to walk.
 * @return {Array<string>} Absolute paths of the .vue, .js and .ts files.
 */
function walk(dir) {
	return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
		const path = join(dir, entry.name)
		if (entry.isDirectory()) {
			return walk(path)
		}
		return SOURCE.test(entry.name) ? [path] : []
	})
}

describe("lodash in this app's own source", () => {
	const files = walk(join(ROOT, 'src'))

	it('walks a real source tree', () => {
		expect(files.length).toBeGreaterThan(50)
	})

	it('imports lodash from no file, by barrel, module path, require or dynamic import', () => {
		const offenders = files
			.filter((file) => LODASH_IMPORT.test(readFileSync(file, 'utf8')))
			.map((file) => file.slice(ROOT.length + 1))
		expect(offenders).toEqual([])
	})

	it('recognises each way of importing lodash', () => {
		for (const line of [
			"import _ from 'lodash'",
			"import cloneDeep from 'lodash/cloneDeep'",
			"const _ = require('lodash')",
			"await import('lodash/debounce')",
		]) {
			expect(LODASH_IMPORT.test(line), line).toBe(true)
		}
		expect(LODASH_IMPORT.test("import x from 'lodash-es'")).toBe(false)
	})

	it('is not a declared dependency', () => {
		const pkg = JSON.parse(readFileSync(join(ROOT, 'package.json'), 'utf8'))
		const declared = { ...pkg.dependencies, ...pkg.devDependencies }
		expect(Object.keys(declared).length).toBeGreaterThan(10)
		expect(declared).not.toHaveProperty('lodash')
		expect(declared).not.toHaveProperty('@types/lodash')
	})
})
