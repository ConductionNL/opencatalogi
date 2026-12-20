/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Test for the publication KPI counts of `Dashboard.vue`: the counts come
 * from OpenRegister's aggregation when it answers, and from the fetched page
 * of publications when it does not.
 */

import Dashboard from './Dashboard.vue'
import { fetchDashboardCounts } from '../../services/publicationStatusCounts.js'

jest.mock('@conduction/nextcloud-vue', () => ({
	...jest.requireActual('@conduction/nextcloud-vue'),
	buildHeaders: () => ({ requesttoken: 'token-1' }),
	registerIcons: () => {},
}))
jest.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) =>
		({ publication_register: 'reg-1', publication_schema: 'sch-1' })[key]
		?? fallback,
}))
jest.mock('../../services/publicationStatusCounts.js', () => ({
	fetchDashboardCounts: jest.fn(),
	catalogPairs: (catalogs) =>
		catalogs.map((c) => ({ register: c.registers[0], schema: c.schemas[0] })),
}))
jest.mock('../../services/usageStats.js', () => ({
	countingStartNote: () => null,
	fetchInstanceSeries: async () => [],
}))
jest.mock('../../store/store.js', () => ({ navigationStore: {}, objectStore: {} }))

// Nextcloud provides `t` globally; here it returns the source text.
global.t = (app, text) => text

/**
 * The KPIs for a state.
 *
 * @param {object} state The component state.
 * @return {object} The KPIs.
 */
function kpis(state) {
	return Dashboard.computed.kpis.call({
		catalogs: [],
		allPublications: ['a', 'b', 'c', 'd'],
		conceptPublications: ['a'],
		publishedPublications: ['b', 'c'],
		depublishedPublications: ['d'],
		publicationTotal: 0,
		statusCounts: null,
		...state,
	})
}

beforeEach(() => {
	fetchDashboardCounts.mockReset()
	jest.spyOn(console, 'warn').mockImplementation(() => {})
})

afterEach(() => console.warn.mockRestore())

describe('Dashboard publication KPIs', () => {
	it('reads every count from the aggregation totals', () => {
		expect(
			kpis({
				publicationTotal: 1500,
				statusCounts: {
					total: 1500,
					concept: 300,
					published: 1000,
					depublished: 200,
				},
			}),
		).toEqual({
			catalogCount: 0,
			publicationCount: 1500,
			conceptPublicationCount: 300,
			publishedPublicationCount: 1000,
			depublishedPublicationCount: 200,
		})
	})

	it('keeps a zero aggregation count instead of the list count', () => {
		const result = kpis({
			publicationTotal: 2,
			statusCounts: { total: 2, concept: 0, published: 2, depublished: 0 },
		})

		expect(result.conceptPublicationCount).toBe(0)
		expect(result.depublishedPublicationCount).toBe(0)
	})

	it('falls back to the fetched page without aggregation totals', () => {
		expect(kpis({})).toMatchObject({
			publicationCount: 4,
			conceptPublicationCount: 1,
			publishedPublicationCount: 2,
			depublishedPublicationCount: 1,
		})
	})

	it('stores the aggregation totals for the configured register and schema', async () => {
		const counts = { total: 9, concept: 1, published: 7, depublished: 1 }
		fetchDashboardCounts.mockResolvedValue({ status: counts, pairs: null })
		const state = {
			catalogs: [],
			statusCounts: null,
			publicationTotal: 0,
			categoryCounts: null,
		}

		await Dashboard.methods.fetchCounts.call(state)

		expect(fetchDashboardCounts).toHaveBeenCalledWith({
			register: 'reg-1',
			schema: 'sch-1',
			pairs: [],
			prefix: '',
			headers: { requesttoken: 'token-1' },
		})
		expect(state).toEqual({
			catalogs: [],
			statusCounts: counts,
			publicationTotal: 9,
			categoryCounts: null,
		})
	})

	it('leaves the state alone when the aggregation is unavailable', async () => {
		fetchDashboardCounts.mockResolvedValue({ status: null, pairs: null })
		const state = {
			catalogs: [],
			statusCounts: null,
			publicationTotal: 4,
			categoryCounts: null,
		}

		await Dashboard.methods.fetchCounts.call(state)

		expect(state).toMatchObject({ statusCounts: null, publicationTotal: 4 })
		expect(console.warn).toHaveBeenCalledWith(
			'Failed to load publication count aggregations',
		)
	})
})

/**
 * The category chart data for a state.
 *
 * @param {object} state The component state.
 * @return {object} The labels and series.
 */
function categories(state) {
	return Dashboard.computed.publicationsByCategoryData.call({
		allPublications: [
			{ '@self': { schema: { id: 40, title: 'Publication' } } },
			{ '@self': { schema: { id: 40, title: 'Publication' } } },
		],
		categoryCounts: null,
		...state,
	})
}

describe('Dashboard publications by category', () => {
	it('counts each category from the uncapped pair counts, not the fetched page', () => {
		expect(
			categories({
				categoryCounts: [{ register: '26', schema: '40', count: 1178 }],
			}),
		).toEqual({
			labels: ['Publication'],
			series: [1178],
		})
	})

	it('leaves out a pair without publications', () => {
		expect(
			categories({
				categoryCounts: [
					{ register: '26', schema: '40', count: 3 },
					{ register: '26', schema: '41', count: 0 },
				],
			}).labels,
		).toEqual(['Publication'])
	})

	it('counts the fetched page when no pair count could be read', () => {
		expect(categories({})).toEqual({ labels: ['Publication'], series: [2] })
	})

	it('asks for the counts of the catalogue pairs in the same read', async () => {
		fetchDashboardCounts.mockResolvedValue({
			status: null,
			pairs: [{ register: '26', schema: '40', count: 5 }],
		})
		const state = {
			catalogs: [{ registers: ['26'], schemas: ['40'] }],
			categoryCounts: null,
			statusCounts: null,
			publicationTotal: 0,
		}

		await Dashboard.methods.fetchCounts.call(state)

		expect(fetchDashboardCounts).toHaveBeenCalledWith({
			register: 'reg-1',
			schema: 'sch-1',
			pairs: [{ register: '26', schema: '40' }],
			prefix: '',
			headers: { requesttoken: 'token-1' },
		})
		expect(state.categoryCounts).toEqual([
			{ register: '26', schema: '40', count: 5 },
		])
	})
})

describe('Dashboard counts an officer sees', () => {
	it('shows 3 catalogues and 40 publications for an officer who can see them', () => {
		const result = kpis({
			catalogs: [{ id: 1 }, { id: 2 }, { id: 3 }],
			publicationTotal: 40,
			statusCounts: { total: 40, concept: 10, published: 25, depublished: 5 },
		})

		expect(result.catalogCount).toBe(3)
		expect(result.publicationCount).toBe(40)
	})

	it('shows 0 for every count on a new installation without catalogues', () => {
		expect(
			kpis({
				catalogs: [],
				allPublications: [],
				conceptPublications: [],
				publishedPublications: [],
				depublishedPublications: [],
				publicationTotal: 0,
				statusCounts: { total: 0, concept: 0, published: 0, depublished: 0 },
			}),
		).toEqual({
			catalogCount: 0,
			publicationCount: 0,
			conceptPublicationCount: 0,
			publishedPublicationCount: 0,
			depublishedPublicationCount: 0,
		})
	})
})
