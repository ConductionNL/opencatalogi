/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The publication KPI counts of `Dashboard.vue`: per status from OpenRegister's ad-hoc counts when they can be read, from the fetched page of publications when they cannot.
 *
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */

import Dashboard from './Dashboard.vue'
import { objectStore } from '../../store/store.js'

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

// The publications catalog: one register with one schema.
const CATALOG = { registers: [1], schemas: [2] }

// A schema's date properties under their English and their Dutch (Woo) names.
const ENGLISH = { publicationDate: {}, depublicationDate: {} }
const DUTCH = { publicatiedatum: {}, depublicatiedatum: {} }

/**
 * Answer the publications catalog with `catalog`, each schema with its properties, the aggregation counts by the name of their filter set, and the list of publications with both dates ahead with `upcomingWindows`.
 *
 * @param {object} counts Count name → value, or a status code to refuse with; or `register/schema` → such counts, or 404 for a schema the register does not carry.
 * @param {Array<object>|number} upcomingWindows The publications, or a status code.
 * @param {object} [catalog] The catalog's `@catalog` block.
 * @param {object} [schemas] Schema id → its properties, or a status code; `ENGLISH` where not given.
 * @return {jest.Mock} The fetch mock.
 */
function mockOpenRegister(counts, upcomingWindows, catalog = CATALOG, schemas = {}) {
	const propertiesOf = (id) => schemas[id] ?? ENGLISH
	return jest.fn(async (url) => {
		const query = new URL(url, 'http://nc').searchParams
		if (url.startsWith('/apps/opencatalogi/api/publications?')) {
			return {
				ok: true,
				json: async () => ({ results: [], '@catalog': catalog }),
			}
		}
		const schema = url.match(/\/api\/schemas\/(\d+)$/)
		if (schema) {
			const properties = propertiesOf(schema[1])
			if (typeof properties === 'number') {
				return { ok: false, status: properties }
			}
			return { ok: true, json: async () => ({ id: schema[1], properties }) }
		}
		if (url.includes('/aggregations/')) {
			const pair = url.match(/\/aggregations\/(\d+)\/(\d+)\/value/)
			const pairCounts = counts[`${pair[1]}/${pair[2]}`] ?? counts
			if (pairCounts === 404) {
				return { ok: false, status: 404 }
			}
			const name = countName(query, Object.keys(propertiesOf(pair[2])))
			const value = pairCounts[name]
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
 * Which of the dashboard's counts a query asks for, from its filters on the schema's own date properties; a filter on another property is not seen, as OpenRegister finds no such value.
 *
 * @param {URLSearchParams} query The query.
 * @param {string[]} fields The schema's publication and depublication date property.
 * @return {string} The count name.
 */
function countName(query, [pubField, depubField]) {
	const pub = query.get(`filter[${pubField}][lte]`)
		? 'live'
		: query.get(`filter[${pubField}][gt]`)
			? 'upcoming'
			: query.get(`filter[${pubField}][isnull]`)
				? 'undated'
				: ''
	const withdrawn = query.get(`filter[${depubField}][lte]`) !== null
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
	const state = {
		statusCounts: null,
		publicationTotal: 0,
		undatedTotal: 0,
		countedCatalogSlug: 'publications',
		countedCatalogLookup: null,
		resolveCountedCatalog: Dashboard.methods.resolveCountedCatalog,
	}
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

	it('asks the register and schema of the publications catalog, measured at one moment', async () => {
		global.fetch = mockOpenRegister(ROW_COUNTS, [])

		await fetchCounts()

		const urls = global.fetch.mock.calls.map(([url]) => url)
		const counts = urls.filter((url) =>
			url.startsWith(
				'/apps/openregister/api/objects/aggregations/1/2/value?metric=count',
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
				/^\/apps\/openregister\/api\/objects\/1\/2\?.*_fields=publicationDate%2CdepublicationDate/,
			),
		)
	})

	it('adds up every register/schema pair of the catalog', async () => {
		global.fetch = mockOpenRegister(ROW_COUNTS, [INVALID_WINDOW, OPEN_WINDOW], {
			registers: [1],
			schemas: [2, 3],
		})

		const state = await fetchCounts()

		expect(state.publicationTotal).toBe(18)
		expect(state.statusCounts).toEqual({
			total: 18,
			concept: 4,
			scheduled: 4,
			published: 4,
			depublished: 4,
			invalid: 2,
		})
	})

	it('counts a Woo schema on its Dutch date properties', async () => {
		const dutchWindow = {
			publicatiedatum: INVALID_WINDOW.publicationDate,
			depublicatiedatum: INVALID_WINDOW.depublicationDate,
		}
		global.fetch = mockOpenRegister(
			ROW_COUNTS,
			[dutchWindow],
			{ registers: [1], schemas: [2, 3] },
			{ 3: DUTCH },
		)

		const state = await fetchCounts()

		expect(state.statusCounts).toEqual({
			total: 18,
			concept: 4,
			scheduled: 4,
			published: 4,
			depublished: 4,
			invalid: 2,
		})
		const urls = global.fetch.mock.calls.map(([url]) => url)
		expect(
			urls.some((url) =>
				url.includes(
					'/aggregations/1/3/value?metric=count&filter%5Bpublicatiedatum%5D',
				),
			),
		).toBe(true)
		expect(urls).toContainEqual(
			expect.stringMatching(
				/^\/apps\/openregister\/api\/objects\/1\/3\?.*_fields=publicatiedatum%2Cdepublicatiedatum/,
			),
		)
	})

	it('leaves out only a schema that cannot be read, and names it', async () => {
		global.fetch = mockOpenRegister(
			ROW_COUNTS,
			[INVALID_WINDOW],
			{ registers: [1], schemas: [2, 3] },
			{ 3: 404 },
		)

		const state = await fetchCounts()

		expect(state.statusCounts).toEqual({
			total: 9,
			concept: 2,
			scheduled: 2,
			published: 2,
			depublished: 2,
			invalid: 1,
		})
		expect(console.warn).toHaveBeenCalledWith(
			expect.stringContaining('leave out schema 3'),
		)
		const urls = global.fetch.mock.calls.map(([url]) => url)
		expect(urls.some((url) => url.includes('/aggregations/1/3/'))).toBe(false)
	})

	it('counts a schema without dates toward the total only, as the list gives it no status', async () => {
		global.fetch = mockOpenRegister(
			{ '1/2': ROW_COUNTS, '1/4': { total: 5 } },
			[INVALID_WINDOW],
			{ registers: [1], schemas: [2, 4] },
			{ 4: { name: {} } },
		)

		const state = await fetchCounts()

		expect(state.publicationTotal).toBe(14)
		expect(state.undatedTotal).toBe(5)
		expect(state.statusCounts.total).toBe(9)
		expect(state.statusCounts.published).toBe(2)
		const undatedCounts = global.fetch.mock.calls
			.map(([url]) => url)
			.filter((url) => url.includes('/aggregations/1/4/'))
		expect(undatedCounts).toEqual([
			'/apps/openregister/api/objects/aggregations/1/4/value?metric=count',
		])
	})

	it('counts the first catalog there is when there is no publications catalog, and opens that one', async () => {
		const openRegister = mockOpenRegister(ROW_COUNTS, [])
		global.fetch = jest.fn(async (url) => {
			if (url.startsWith('/apps/opencatalogi/api/publications?')) {
				return { ok: false, status: 404 }
			}
			if (url.startsWith('/apps/opencatalogi/api/woo?')) {
				return openRegister('/apps/opencatalogi/api/publications?_page=1')
			}
			return openRegister(url)
		})
		objectStore.fetchCollection = jest.fn(async () => {})
		objectStore.getCollection = () => ({ results: [{ slug: 'woo' }] })

		const state = await fetchCounts()

		expect(state.countedCatalogSlug).toBe('woo')
		expect(state.statusCounts).not.toBeNull()
		delete objectStore.fetchCollection
		delete objectStore.getCollection
	})

	it('names no catalog when there is none at all', async () => {
		global.fetch = jest.fn(async () => ({ ok: false, status: 404 }))
		objectStore.fetchCollection = jest.fn(async () => {})
		objectStore.getCollection = () => ({ results: [] })

		const state = await fetchCounts()

		expect(state.countedCatalogSlug).toBeNull()
		expect(state.statusCounts).toBeNull()
		delete objectStore.fetchCollection
		delete objectStore.getCollection
	})

	it('asks a count OpenRegister sheds under load once more', async () => {
		const openRegister = mockOpenRegister(ROW_COUNTS, [])
		// Every count is shed the first time it is asked.
		const shed = new Set()
		global.fetch = jest.fn(async (url) => {
			if (url.includes('/aggregations/') && !shed.has(url)) {
				shed.add(url)
				return { ok: false, status: 503 }
			}
			return openRegister(url)
		})

		const state = await fetchCounts()

		expect(shed.size).toBe(8)
		expect(state.statusCounts).not.toBeNull()
	})

	it('measures the counts at the moment the server says, which the Status filter uses', async () => {
		const openRegister = mockOpenRegister(ROW_COUNTS, [])
		global.fetch = jest.fn(async (url) => {
			const response = await openRegister(url)
			return url.startsWith('/apps/opencatalogi/api/publications?')
				? {
						...response,
						headers: {
							get: (name) =>
								name === 'Date'
									? 'Fri, 11 Dec 2026 10:15:42 GMT'
									: null,
						},
					}
				: response
		})

		await fetchCounts()

		const moments = global.fetch.mock.calls
			.map(([url]) => new URL(url, 'http://nc').searchParams)
			.flatMap((params) =>
				[...params]
					.filter(([key]) => key.endsWith('[lte]') || key.endsWith('[gt]'))
					.map(([, value]) => value),
			)
		expect(new Set(moments)).toEqual(new Set(['2026-12-11T10:15:00.000Z']))
	})

	it('names the publications without a status on the total tile', () => {
		const breakdown = Dashboard.computed.publicationBreakdown.call({
			kpis: { invalidPublicationCount: 2 },
			undatedTotal: 5,
		})

		expect(breakdown).toEqual({ 'Never go live': 2, 'Without a status': 5 })
	})

	it('has at most five count requests open at once', async () => {
		const openRegister = mockOpenRegister(ROW_COUNTS, [INVALID_WINDOW], {
			registers: [1, 5],
			schemas: [2, 3, 6],
		})
		let open = 0
		let mostOpen = 0
		global.fetch = jest.fn(async (url) => {
			open++
			mostOpen = Math.max(mostOpen, open)
			await new Promise((resolve) => setTimeout(resolve, 1))
			open--
			return openRegister(url)
		})

		const state = await fetchCounts()

		expect(state.statusCounts).not.toBeNull()
		expect(mostOpen).toBeLessThanOrEqual(5)
		expect(global.fetch.mock.calls.length).toBeGreaterThan(20)
	})

	it('counts the page when a schema of the catalog cannot be read, and says why', async () => {
		global.fetch = mockOpenRegister(ROW_COUNTS, [], CATALOG, { 2: 500 })

		const state = await fetchCounts()

		expect(state.statusCounts).toBeNull()
		expect(console.warn).toHaveBeenCalledWith(
			expect.stringContaining(
				'date properties of a catalog schema could not be read',
			),
		)
	})

	it('reads the catalog ids from a JSON string, as the catalog endpoint does', async () => {
		global.fetch = mockOpenRegister(ROW_COUNTS, [], {
			registers: '["1"]',
			schemas: '[2]',
		})

		const state = await fetchCounts()

		expect(state.statusCounts.total).toBe(9)
	})

	it('counts a pair the register does not carry as none, after asking only its total', async () => {
		global.fetch = mockOpenRegister({ '1/2': ROW_COUNTS, '1/3': 404 }, [], {
			registers: [1],
			schemas: [2, 3],
		})

		const state = await fetchCounts()

		expect(state.statusCounts.total).toBe(9)
		const urls = global.fetch.mock.calls.map(([url]) => url)
		expect(
			urls.filter((url) => url.includes('/objects/aggregations/1/3/')),
		).toHaveLength(1)
		expect(urls.some((url) => url.includes('/objects/1/3?'))).toBe(false)
	})

	it('asks an empty pair only its total', async () => {
		const empty = Object.fromEntries(
			Object.keys(ROW_COUNTS).map((name) => [name, 0]),
		)
		global.fetch = mockOpenRegister({ '1/2': ROW_COUNTS, '1/3': empty }, [], {
			registers: [1],
			schemas: [2, 3],
		})

		const state = await fetchCounts()

		expect(state.statusCounts.total).toBe(9)
		const urls = global.fetch.mock.calls.map(([url]) => url)
		expect(
			urls.filter((url) => url.includes('/objects/aggregations/1/3/')),
		).toHaveLength(1)
		expect(urls.some((url) => url.includes('/objects/1/3?'))).toBe(false)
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

	it('counts the page when the catalog names no register, and says why', async () => {
		global.fetch = mockOpenRegister(ROW_COUNTS, [], {
			registers: [],
			schemas: [2],
		})

		const state = await fetchCounts()

		expect(state.statusCounts).toBeNull()
		expect(state.publicationTotal).toBe(0)
		expect(console.warn).toHaveBeenCalledWith(
			expect.stringContaining(
				'names no register and schema OpenRegister can count',
			),
		)
	})

	it('counts the page when the register carries none of the schemas', async () => {
		global.fetch = mockOpenRegister({ '1/2': 404 }, [])

		const state = await fetchCounts()

		expect(state.statusCounts).toBeNull()
	})

	it('keeps zero counts when the catalog holds no publications', async () => {
		const empty = Object.fromEntries(
			Object.keys(ROW_COUNTS).map((name) => [name, 0]),
		)
		global.fetch = mockOpenRegister(empty, [])

		const state = await fetchCounts()

		expect(state.statusCounts).toEqual({
			total: 0,
			concept: 0,
			scheduled: 0,
			published: 0,
			depublished: 0,
			invalid: 0,
		})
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
