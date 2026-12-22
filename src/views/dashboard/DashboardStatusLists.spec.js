/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Test for the status publication lists of `Dashboard.vue`: one widget per
 * publication status with its publications, empty text and status badge.
 */

import Dashboard from './Dashboard.vue'

jest.mock('@conduction/nextcloud-vue', () => ({
	...jest.requireActual('@conduction/nextcloud-vue'),
	registerIcons: () => {},
}))
jest.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) => fallback,
}))
jest.mock('../../services/usageStats.js', () => ({
	countingStartNote: () => null,
	fetchInstanceSeries: async () => [],
}))
jest.mock('../../store/store.js', () => ({ navigationStore: {}, objectStore: {} }))

// Nextcloud provides `t` globally; here it returns the source text.
global.t = (app, text) => text

describe('Dashboard statusPublicationLists', () => {
	it('lists the concept, published and depublished publications with their badges', () => {
		const ctx = {
			conceptPublications: ['c'],
			publishedPublications: ['p'],
			depublishedPublications: ['d'],
			newest: {
				concept: { total: 14 },
				published: { total: 1 },
				depublished: { total: null },
			},
		}
		expect(Dashboard.computed.statusPublicationLists.call(ctx)).toEqual([
			{
				id: 'concept-publications',
				publications: ['c'],
				total: 14,
				emptyText: 'No concept publications',
				statusClass: 'concept-item-status',
				statusLabel: 'Concept',
			},
			{
				id: 'published-publications',
				publications: ['p'],
				total: 1,
				emptyText: 'No published publications',
				statusClass: 'published-item-status',
				statusLabel: 'Published',
			},
			{
				id: 'depublished-publications',
				publications: ['d'],
				total: null,
				emptyText: 'No depublished publications',
				statusClass: 'depublished-item-status',
				statusLabel: 'Depublished',
			},
		])
	})

	it('shows a status total as the KPI when the aggregation is unavailable', () => {
		const kpis = Dashboard.computed.kpis.call({
			catalogs: [],
			publicationTotal: 0,
			listedTotal: 1020,
			statusCounts: null,
			newest: {
				concept: { total: 206 },
				published: { total: 608 },
				depublished: { total: 206 },
			},
			allPublications: [],
			conceptPublications: [],
			publishedPublications: [],
			depublishedPublications: [],
		})
		expect(kpis).toEqual(
			expect.objectContaining({
				publicationCount: 1020,
				conceptPublicationCount: 206,
				publishedPublicationCount: 608,
				depublishedPublicationCount: 206,
			}),
		)
	})

	it('sums the status totals only when every one is known', () => {
		const listedTotal = (newest) =>
			Dashboard.computed.listedTotal.call({ newest })
		expect(
			listedTotal({
				concept: { total: 2 },
				published: { total: 3 },
				depublished: { total: 0 },
			}),
		).toBe(5)
		expect(
			listedTotal({
				concept: { total: 2 },
				published: { total: null },
				depublished: { total: 0 },
			}),
		).toBeNull()
	})
})
