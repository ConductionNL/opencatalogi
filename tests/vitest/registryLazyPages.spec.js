/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * The custom page views of src/registry.js load on first render (PERF-HANDOFF
 * lever 2, the opencatalogi registry half of nextcloud-vue's lazyComponent
 * renderer support). A view imported statically again drags itself, and the
 * library modules only it uses, back into the eager entry chunk without any
 * visible change; a lazy entry pointing at a moved file only fails when that
 * page is opened. So this spec reads the source and the manifest and checks
 * both, without bundling.
 */

import * as fs from 'fs'
import * as path from 'path'
import { describe, expect, it } from 'vitest'

const ROOT = path.resolve(__dirname, '../..')
const REGISTRY = fs.readFileSync(path.join(ROOT, 'src/registry.js'), 'utf8')
const MANIFEST = JSON.parse(
	fs.readFileSync(path.join(ROOT, 'src/manifest.json'), 'utf8'),
)
// The fragments main.js merges into the manifest (src/manifest.d/*.json).
const FRAGMENTS = fs
	.readdirSync(path.join(ROOT, 'src/manifest.d'))
	.filter((file) => file.endsWith('.json'))
	.map((file) =>
		JSON.parse(fs.readFileSync(path.join(ROOT, 'src/manifest.d', file), 'utf8')),
	)

// `const Name = lazyComponent(() => import('./views/…'), 'Name')`
const LAZY = [
	...REGISTRY.matchAll(
		/const (\w+) = lazyComponent\(\s*\(\) => import\('(\.\/[^']+)'\),\s*'(\w+)',?\s*\)/g,
	),
].map(([, binding, file, name]) => ({ binding, file, name }))

/**
 * Every `component` a manifest page names (custom pages).
 *
 * @param {object} manifest The parsed manifest.
 * @return {Array<string>} Component names.
 */
function pageComponents(manifest) {
	return (manifest.pages || [])
		.map((page) => page.component)
		.filter((name) => typeof name === 'string' && name !== '')
}

describe('registry page views load lazily', () => {
	it('declares every manifest custom page as a lazy entry', () => {
		const lazyNames = LAZY.map((entry) => entry.binding)
		const pages = [MANIFEST, ...FRAGMENTS].flatMap(pageComponents)
		expect(pages.length).toBeGreaterThan(0)
		for (const name of pages) {
			if (name === 'CnFederationStatus') {
				continue
			}
			expect(
				lazyNames,
				`${name} is a manifest page but not a lazy registry entry`,
			).toContain(name)
		}
	})

	it('imports no page view statically', () => {
		const statics = [
			...REGISTRY.matchAll(/^import \w+ from '(\.\/views\/[^']+)'/gm),
		].map((m) => m[1])
		// The flows sidebar mounts next to the canvas through CnAppRoot, not
		// through CnPageRenderer, so it stays eager.
		expect(statics).toEqual(['./views/flows/FlowDetailSidebar.vue'])
	})

	it('points every lazy entry at an existing file, named after its binding', () => {
		expect(LAZY.length).toBe(11)
		for (const entry of LAZY) {
			expect(
				fs.existsSync(path.join(ROOT, 'src', entry.file)),
				entry.file,
			).toBe(true)
			expect(entry.name).toBe(entry.binding)
		}
	})

	it('exports every lazy entry under its own name', () => {
		const exported = REGISTRY.slice(REGISTRY.indexOf('export default {'))
		for (const entry of LAZY) {
			expect(exported).toMatch(new RegExp(`^\\s+${entry.binding},$`, 'm'))
		}
	})
})
