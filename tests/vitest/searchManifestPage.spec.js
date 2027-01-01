/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * /search is a manifest `type: "search"` page over the federation endpoint,
 * not the hand-written FederationSearch view (opencatalogi#4124). Every
 * function the old view offered is declared here: the federation request,
 * the first results on open, paging, the source line, and a click that opens
 * a local result on PublicationDetail and a federated one on
 * FederatedPublication.
 *
 * @spec openspec/changes/declarative-pages-own-gap/specs/search/spec.md
 */

import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'

const page = manifest.pages.find((entry) => entry.id === 'Search')
const source = page.config.sources[0]

describe('the Search page', () => {
	it('is a search page on /search, not a custom page', () => {
		expect(page.route).toBe('/search')
		expect(page.type).toBe('search')
		expect(page.component).toBeUndefined()
	})

	it('searches the federation endpoint with 20 rows a page', () => {
		expect(page.config.sources).toHaveLength(1)
		expect(source.url).toBe('/apps/opencatalogi/api/federation/publications')
		expect(source.limit).toBe(20)
	})

	it('shows the first results on open and pages through them', () => {
		expect(page.config.searchOnOpen).toBe(true)
		expect(page.config.paged).toBe(true)
	})

	it('shows the title, the summary and the source of a result', () => {
		expect(source.titleField).toBe('title')
		expect(source.snippetField).toBe('summary')
		expect(source.subtitleField).toBe('@self.directory')
	})

	it('opens a local result on PublicationDetail and a federated one on FederatedPublication', () => {
		const { nameField, nameMap } = source.route
		expect(nameField).toBe('@self.directory')
		for (const local of ['', 'local']) {
			expect(nameMap[local].name).toBe('PublicationDetail')
			expect(nameMap[local].params).toEqual({ catalogSlug: '{@self.catalogs.0.slug}', id: '{id}' })
		}
		expect(nameMap['*']).toBe('FederatedPublication')
		expect(source.route.query).toEqual({ catalog: '{@self.catalogs.0.slug}' })
	})

	it('names pages that exist with the params their routes need', () => {
		const routes = Object.fromEntries(manifest.pages.map((entry) => [entry.id, entry.route]))
		expect(routes.PublicationDetail).toBe('/publications/:catalogSlug/:id')
		expect(routes.FederatedPublication).toBe('/federation/publications/:id')
	})

	it('no longer registers the FederationSearch view', () => {
		const registry = readFileSync(new URL('../../src/registry.js', import.meta.url), 'utf8')
		expect(registry).not.toMatch(/FederationSearch/)
	})
})
