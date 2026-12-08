/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The publication KPI counts of `Dashboard.vue`: per status from OpenRegister's ad-hoc counts when they can be read, from the fetched page of publications when they cannot.
 *
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */

import Dashboard from './Dashboard.vue'

jest.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) =>
		({ publication_register: 'reg-1', publication_schema: 'sch-1' })[key]
		?? fallback,
}))
jest.mock('../../services/usageStats.js', () => ({
	countingStartNote: () => null,
	fetchInstanceSeries: async () => ({}),
}))
jest.mock('../../store/store.js', () => ({ navigationStore: {}, objectStore: {} }))

global.t = (app, text) => text

// One publication per row of the status table (rows 1-9), as OpenRegister counts them with the date filters.
const ROW_COUNTS = {
	total: 9,
	live: 3,
	ended: 1,
	withdrawn: 2,
	undated: 3,
	undatedWithdrawn: 1,
	upcoming: 3,
	upcomingWithdrawn: 0,
}

/**
 * Answer the aggregation counts by the name of their filter set, and the list of publications with both dates ahead with `upcomingWindows`.
 *
 * @param {object} counts Count name → value, or a status code to refuse with.
 * @param {Array<object>|number} upcomingWindows The publications, or a status code.
 * @return {jest.Mock} The fetch mock.
 */
function mockOpenRegister(counts, upcomingWindows) {
	return jest.fn(async (url) => {
		const query = new URL(url, 'http://nc').searchParams
		if (url.includes('/aggregations/')) {
			const name = countName(query)
			const value = counts[name]
			if (typeof value === 'string') {
				return { ok: false, status: Number(value) }
			}
			return { ok: true, json: async () => ({ value }) }
		}
		if (typeof upcomingWindows === 'number') {
			return { ok: false, status: upcomingWindows }
		}
		return {
			ok: true,
			json: async () => ({ results: upcomingWindows, pages: 1 }),
		}
	})
}

/**
 * Which of the dashboard's counts a query asks for, from its filters.
 *
 * @param {URLSearchParams} query The query.
 * @return {string} The count name.
 */
function countName(query) {
	const pub = query.get('filter[publicationDate][lte]')
		? 'live'
		: query.get('filter[publicationDate][gt]')
			? 'upcoming'
			: query.get('filter[publicationDate][isnull]')
				? 'undated'
				: ''
	const withdrawn = query.get('filter[depublicationDate][lte]') !== null
	const names = {
		'': withdrawn ? 'withdrawn' : 'total',
		live: withdrawn ? 'ended' : 'live',
		upcoming: withdrawn ? 'upcomingWithdrawn' : 'upcoming',
		undated: withdrawn ? 'undatedWithdrawn' : 'undated',
	}
	return names[pub]
}

const INVALID_WINDOW = {
	publicationDate: '2999-12-02T00:00:00Z',
	depublicationDate: '2999-12-01T00:00:00Z',
}
const OPEN_WINDOW = {
	publicationDate: '2999-12-01T00:00:00Z',
	depublicationDate: '2999-12-02T00:00:00Z',
}

/**
 * Run the aggregation fetch on a fresh state.
 *
 * @return {Promise<object>} The state after the fetch.
 */
async function fetchCounts() {
	const state = { statusCounts: null, publicationTotal: 0 }
	await Dashboard.methods.fetchPublicationAggregations.call(state)
	return state
}

/**
 * The KPIs for a state, with a fetched page of five publications.
 *
 * @param {object} state The component state.
 * @return {object} The KPIs.
 */
function kpis(state) {
	return Dashboard.computed.kpis.call({
		catalogs: [],
		allPublications: [{}, {}, {}, {}, {}],
		conceptPublications: ['a'],
		scheduledPublications: ['e'],
		publishedPublications: ['b', 'c'],
		depublishedPublications: ['d'],
		publicationTotal: 0,
		statusCounts: null,
		...state,
	})
}

beforeEach(() => {
	jest.spyOn(console, 'warn').mockImplementation(() => {})
})

afterEach(() => {
	console.warn.mockRestore()
	delete global.fetch
})

describe('Dashboard publication counts', () => {
	it('counts every status with OpenRegister, the invalid window in none', async () => {
		global.fetch = mockOpenRegister(ROW_COUNTS, [INVALID_WINDOW, OPEN_WINDOW])

		const state = await fetchCounts()

		expect(state.publicationTotal).toBe(9)
		expect(state.statusCounts).toEqual({
			total: 9,
			concept: 2,
			scheduled: 2,
			published: 2,
			depublished: 2,
			invalid: 1,
		})
	})

	it('asks the configured register and schema, measured at one moment', async () => {
		global.fetch = mockOpenRegister(ROW_COUNTS, [])

		await fetchCounts()

		const urls = global.fetch.mock.calls.map(([url]) => url)
		const counts = urls.filter((url) =>
			url.startsWith(
				'/apps/openregister/api/objects/aggregations/reg-1/sch-1/value?metric=count',
			),
		)
		expect(counts).toHaveLength(8)
		const moments = new Set(
			urls.flatMap((url) =>
				[...new URL(url, 'http://nc').searchParams]
					.filter(([key]) => key.endsWith('[lte]') || key.endsWith('[gt]'))
					.map(([, value]) => value),
			),
		)
		expect(moments.size).toBe(1)
		expect(urls).toContainEqual(
			expect.stringMatching(
				/^\/apps\/openregister\/api\/objects\/reg-1\/sch-1\?.*_fields=publicationDate%2CdepublicationDate/,
			),
		)
	})

	it('keeps the other statuses when only the invalid windows cannot be read', async () => {
		global.fetch = mockOpenRegister(ROW_COUNTS, 500)

		const state = await fetchCounts()

		expect(state.statusCounts).toEqual({
			total: 9,
			concept: 2,
			scheduled: null,
			published: 2,
			depublished: 2,
			invalid: null,
		})
	})

	it('drops the status counts when a count is refused', async () => {
		global.fetch = mockOpenRegister({ ...ROW_COUNTS, upcoming: '500' }, [])

		const state = await fetchCounts()

		expect(state.publicationTotal).toBe(9)
		expect(state.statusCounts).toBeNull()
	})

	it('drops the status counts when they do not add up to the total', async () => {
		global.fetch = mockOpenRegister({ ...ROW_COUNTS, total: 10 }, [])

		const state = await fetchCounts()

		expect(state.statusCounts).toBeNull()
	})

	it('measures every count at the start of the current minute', async () => {
		jest.useFakeTimers({ now: new Date('2026-11-30T14:23:45.678Z') })
		global.fetch = mockOpenRegister(ROW_COUNTS, [])

		try {
			await fetchCounts()
		} finally {
			jest.useRealTimers()
		}

		const moments = global.fetch.mock.calls.flatMap(([url]) =>
			[...new URL(url, 'http://nc').searchParams]
				.filter(([key]) => key.endsWith('[lte]') || key.endsWith('[gt]'))
				.map(([, value]) => value),
		)
		expect(moments.length).toBeGreaterThan(0)
		expect(new Set(moments)).toEqual(new Set(['2026-11-30T14:23:00.000Z']))
	})

	it('says which count was refused when it falls back to the page', async () => {
		global.fetch = mockOpenRegister({ ...ROW_COUNTS, upcoming: '500' }, [])

		await fetchCounts()

		expect(console.warn).toHaveBeenCalledWith(
			expect.stringContaining('OpenRegister refused the count of upcoming'),
			expect.anything(),
		)
	})

	it('says the counts do not add up when it falls back to the page', async () => {
		global.fetch = mockOpenRegister({ ...ROW_COUNTS, total: 10 }, [])

		await fetchCounts()

		expect(console.warn).toHaveBeenCalledWith(
			expect.stringContaining('do not add up to the total'),
			expect.anything(),
		)
	})

	it('says when only the invalid windows could not be read', async () => {
		global.fetch = mockOpenRegister(ROW_COUNTS, 500)

		await fetchCounts()

		expect(console.warn).toHaveBeenCalledWith(
			expect.stringContaining('both dates ahead could not be read'),
		)
	})

	it('drops the status counts when the publication pair holds no publications, and says why', async () => {
		const empty = Object.fromEntries(
			Object.keys(ROW_COUNTS).map((name) => [name, 0]),
		)
		global.fetch = mockOpenRegister(empty, [])

		const state = await fetchCounts()

		expect(state.statusCounts).toBeNull()
		expect(console.warn).toHaveBeenCalledWith(
			expect.stringContaining('hold no publications'),
		)
	})

	it('stays quiet when every count is read', async () => {
		global.fetch = mockOpenRegister(ROW_COUNTS, [])

		await fetchCounts()

		expect(console.warn).not.toHaveBeenCalled()
	})
})

describe('Dashboard publication KPIs', () => {
	it('reads every KPI from the status counts', () => {
		expect(
			kpis({
				publicationTotal: 1500,
				statusCounts: {
					total: 1500,
					concept: 250,
					scheduled: 40,
					published: 1000,
					depublished: 200,
					invalid: 10,
				},
			}),
		).toEqual({
			catalogCount: 0,
			publicationCount: 1500,
			conceptPublicationCount: 250,
			scheduledPublicationCount: 40,
			publishedPublicationCount: 1000,
			depublishedPublicationCount: 200,
			invalidPublicationCount: 10,
		})
	})

	it('keeps a zero count instead of the page count', () => {
		const result = kpis({
			statusCounts: {
				total: 2,
				concept: 0,
				scheduled: 0,
				published: 2,
				depublished: 0,
				invalid: 0,
			},
		})

		expect(result).toMatchObject({
			conceptPublicationCount: 0,
			scheduledPublicationCount: 0,
			depublishedPublicationCount: 0,
		})
	})

	it('takes Scheduled and the invalid windows from the page when only their split is unknown', () => {
		const result = kpis({
			allPublications: [{}, INVALID_WINDOW],
			statusCounts: {
				total: 1500,
				concept: 250,
				scheduled: null,
				published: 1000,
				depublished: 200,
				invalid: null,
			},
		})

		expect(result).toMatchObject({
			conceptPublicationCount: 250,
			scheduledPublicationCount: 1,
			invalidPublicationCount: 1,
		})
	})

	it('counts the fetched page without status counts', () => {
		expect(kpis({})).toMatchObject({
			publicationCount: 5,
			conceptPublicationCount: 1,
			scheduledPublicationCount: 1,
			publishedPublicationCount: 2,
			depublishedPublicationCount: 1,
			invalidPublicationCount: 0,
		})
	})

	it('names the publications that never go live on the total tile, and only when there are any', () => {
		const breakdown = (invalidPublicationCount) =>
			Dashboard.computed.publicationBreakdown.call({
				kpis: { invalidPublicationCount },
			})

		expect(breakdown(3)).toEqual({ 'Never go live': 3 })
		expect(breakdown(0)).toBeNull()
	})

	it('has a Scheduled tile and a Scheduled list', () => {
		const ids = Dashboard.computed.widgetDefs.call({}).map((widget) => widget.id)

		expect(ids).toEqual(
			expect.arrayContaining([
				'count-scheduled-publications',
				'scheduled-publications',
			]),
		)
	})
})
