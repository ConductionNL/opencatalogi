/**
 * SPDX-FileCopyrightText: 2026 Conduction / OpenCatalogi Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The reports are declarative manifest pages: a Reports entry in the settings
 * menu opening a card list, and three dashboards of stat, chart and table
 * widgets over the publication register. These tests pin what each page and
 * widget declares, since OpenRegister's aggregation endpoint does the counting.
 *
 * @spec openspec/specs/reports/spec.md
 */

import { describe, expect, it } from 'vitest'
import manifest from '../../src/manifest.json'

const page = (id) => manifest.pages.find((p) => p.id === id)
function widget (pageId, widgetId) {
  return page(pageId).config.widgets.find((w) => w.id === widgetId)
}

describe('reports list (REP-001)', () => {
	it('has a Reports entry in the settings section that opens the Reports page', () => {
		const entry = manifest.menu.find((item) => item.id === 'ReportsMenu')
		expect(entry).toMatchObject({
			route: 'Reports',
			section: 'settings',
			order: 95,
		})
		expect(page('Reports').route).toBe('/reports')
	})

	it('lists three cards grouped as Publishing and Reach and federation', () => {
		const { cards, categories } = page('Reports').config
		expect(categories).toEqual({
			publishing: 'Publishing',
			reach: 'Reach and federation',
		})
		expect(cards.map((c) => [c.label, c.category])).toEqual([
			['Publications', 'publishing'],
			['Usage', 'reach'],
			['Catalogs and directory', 'reach'],
		])
	})

	it('opens each report through its own page and route', () => {
		const cards = page('Reports').config.cards
		const routes = {
			PublicationsReport: '/reports/publications',
			UsageReport: '/reports/usage',
			FederationReport: '/reports/federation',
		}
		for (const card of cards) {
			expect(card.route).toBe(card.id)
			expect(page(card.route).route).toBe(routes[card.id])
			expect(card.description).not.toBe('')
		}
	})
})

describe('the publications report (REP-002)', () => {
	it('counts published, archived and review-by-retention publications', () => {
		const filters = ['pub-published', 'pub-archived', 'pub-to-review'].map(
			(id) => widget('PublicationsReport', id).content.source,
		)
		expect(filters.map((s) => [s.schema, s.metric, s.filter])).toEqual([
			['publication', 'count', { status: 'published' }],
			['publication', 'count', { status: 'archived' }],
			['publication', 'count', { retentionAction: 'review' }],
		])
	})

	it('links every count to the search page', () => {
		for (const id of ['pub-published', 'pub-archived', 'pub-to-review']) {
			expect(widget('PublicationsReport', id).content.route).toEqual({
				name: 'Search',
			})
		}
	})

	it('groups retention by what retentionAction says, not by a date filter', () => {
		const aggregate = widget('PublicationsReport', 'pub-by-retention').content
			.dataSource.aggregate
		expect(widget('PublicationsReport', 'pub-by-retention').content.chartKind).toBe('donut')
		expect(aggregate).toEqual({ groupBy: 'retentionAction', metric: 'count' })
		expect(widget('PublicationsReport', 'pub-to-review').content.source.filter).toEqual({
			retentionAction: 'review',
		})
	})

	it('draws a donut by status and the ten largest organisations plus an other bucket', () => {
		expect(
			widget('PublicationsReport', 'pub-by-status').content.dataSource.aggregate.groupBy,
		).toBe('status')
		const org = widget('PublicationsReport', 'pub-by-org').content
		expect(org.chartKind).toBe('bar')
		expect(org.dataSource.aggregate).toMatchObject({
			groupBy: 'organization',
			topN: 10,
			otherBucket: true,
			labelResolve: { schema: 'organization', labelField: 'title' },
		})
	})

	it('lists the eight most recent publications by publication date', () => {
		const table = widget('PublicationsReport', 'pub-recent').content
		expect(table.schema).toBe('publication')
		expect(table.sort).toEqual({ field: 'publicationDate', dir: 'desc' })
		expect(table.limit).toBe(8)
	})
})

describe('the usage report (REP-003)', () => {
	it('totals views and downloads as sums of the count field, not row counts', () => {
		for (const [id, kind] of [
			['use-views', 'view'],
			['use-downloads', 'download'],
		]) {
			expect(widget('UsageReport', id).content.source).toMatchObject({
				schema: 'usageCounter',
				metric: 'sum',
				field: 'count',
				filter: { kind },
			})
		}
	})

	it('draws views against downloads as a donut summed on count', () => {
		const chart = widget('UsageReport', 'use-by-kind').content
		expect(chart.chartKind).toBe('donut')
		expect(chart.dataSource.aggregate).toEqual({
			groupBy: 'kind',
			metric: 'sum',
			sumField: 'count',
		})
	})

	it('shows the ten most read publications with their titles and an other bucket', () => {
		const chart = widget('UsageReport', 'use-by-publication').content
		expect(chart.chartKind).toBe('bar')
		expect(chart.dataSource.aggregate).toMatchObject({
			groupBy: 'publication',
			metric: 'sum',
			sumField: 'count',
			topN: 10,
			otherBucket: true,
			labelResolve: { schema: 'publication', labelField: 'title' },
		})
	})

	it('lists the eight most recent counter rows with date, kind and count', () => {
		const table = widget('UsageReport', 'use-recent').content
		expect(table.sort).toEqual({ field: 'date', dir: 'desc' })
		expect(table.limit).toBe(8)
		expect(table.columns.map((c) => c.key)).toEqual(['date', 'kind', 'count'])
	})
})

describe('the catalogs and directory report (REP-004)', () => {
	it('counts stable catalogues, listings and searchable listings', () => {
		const sources = ['cat-stable', 'list-total', 'list-searchable'].map(
			(id) => widget('FederationReport', id).content.source,
		)
		expect(sources.map((s) => [s.schema, s.filter])).toEqual([
			['catalog', { status: 'stable' }],
			['listing', undefined],
			['listing', { integrationLevel: 'search' }],
		])
	})

	it('links the catalogue count to the catalogues page and the listing counts to the directory', () => {
		expect(widget('FederationReport', 'cat-stable').content.route).toEqual({
			name: 'CatalogsMenu',
		})
		for (const id of ['list-total', 'list-searchable']) {
			expect(widget('FederationReport', id).content.route).toEqual({
				name: 'DirectoryMenu',
			})
		}
	})

	it('draws donuts of catalogues by status, listings by status and listings by integration level', () => {
		const groups = [
			['cat-by-status', 'catalog', 'status'],
			['list-by-status', 'listing', 'status'],
			['list-by-integration', 'listing', 'integrationLevel'],
		]
		for (const [id, schema, groupBy] of groups) {
			const chart = widget('FederationReport', id).content
			expect(chart.chartKind).toBe('donut')
			expect(chart.dataSource.schema).toBe(schema)
			expect(chart.dataSource.aggregate.groupBy).toBe(groupBy)
		}
	})

	it('lists the eight most recently synced listings', () => {
		const table = widget('FederationReport', 'list-recent').content
		expect(table.sort).toEqual({ field: 'lastSync', dir: 'desc' })
		expect(table.limit).toBe(8)
		expect(table.columns.map((c) => c.key)).toEqual([
			'lastSync',
			'title',
			'integrationLevel',
		])
	})
})
