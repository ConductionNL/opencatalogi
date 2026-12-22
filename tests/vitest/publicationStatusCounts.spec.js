/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for src/services/publicationStatusCounts.js: the ad-hoc count
 * queries, the derivation of the concept / published / depublished totals
 * from three counts, and the requests made to OpenRegister.
 */
import { describe, expect, it, vi } from 'vitest'
import {
	aggregationBatchAvailable,
	catalogPairs,
	countQuery,
	deriveStatusCounts,
	fetchDashboardCounts,
	fetchPairCounts,
	fetchPublicationStatusCounts,
	statusCountFilters,
} from '../../src/services/publicationStatusCounts.js'

const pageState = vi.hoisted(() => ({ capabilities: undefined }))
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) =>
		app === 'core'
		&& key === 'capabilities'
		&& pageState.capabilities !== undefined
			? pageState.capabilities
			: fallback,
}))

const NOW = new Date('2026-11-13T12:00:00.000Z')
const NOW_ISO = '2026-11-13T12:00:00.000Z'

/**
 * A fetch that answers each query with the count mapped to it.
 *
 * @param {object<string, *>} counts Query string → answer: a count, or `{ status }` for a failure.
 * @return {Function} The fetch mock.
 */
function fetchAnswering(counts) {
	return vi.fn(async (url) => {
		const answer = counts[url.split('?')[1]]
		if (answer && typeof answer === 'object') {
			return { ok: false, status: answer.status, json: async () => ({}) }
		}
		return { ok: true, json: async () => ({ value: answer }) }
	})
}

const TOTAL = 'metric=count'
const LIVE = `metric=count&${encodeURIComponent('filter[publicationDate][lte]')}=${encodeURIComponent(NOW_ISO)}`
const ENDED = `${LIVE}&${encodeURIComponent('filter[depublicationDate][lte]')}=${encodeURIComponent(NOW_ISO)}`

describe('countQuery', () => {
	it('asks for a plain count without filters', () => {
		expect(countQuery()).toBe('metric=count')
	})

	it('adds one lte filter per field', () => {
		const params = new URLSearchParams(
			countQuery({ publicationDate: NOW_ISO, depublicationDate: NOW_ISO }),
		)

		expect([...params.entries()]).toEqual([
			['metric', 'count'],
			['filter[publicationDate][lte]', NOW_ISO],
			['filter[depublicationDate][lte]', NOW_ISO],
		])
	})
})

describe('statusCountFilters', () => {
	it('bounds live by the publication date and ended by both dates', () => {
		expect(statusCountFilters(NOW_ISO)).toEqual({
			total: {},
			live: { publicationDate: NOW_ISO },
			ended: { publicationDate: NOW_ISO, depublicationDate: NOW_ISO },
		})
	})
})

describe('deriveStatusCounts', () => {
	it('splits the total into concept, published and depublished', () => {
		expect(deriveStatusCounts({ total: 1500, live: 1200, ended: 200 })).toEqual({
			total: 1500,
			concept: 300,
			published: 1000,
			depublished: 200,
		})
	})

	it('allows every count to be zero', () => {
		expect(deriveStatusCounts({ total: 0, live: 0, ended: 0 })).toEqual({
			total: 0,
			concept: 0,
			published: 0,
			depublished: 0,
		})
	})

	it.each([
		[{ total: null, live: 1, ended: 0 }],
		[{ total: 3, live: undefined, ended: 0 }],
		[{ total: 3, live: 1, ended: 1.5 }],
		[{ total: 3, live: -1, ended: 0 }],
	])('refuses a missing or invalid count %o', (counts) => {
		expect(deriveStatusCounts(counts)).toBeNull()
	})

	it.each([[{ total: 3, live: 4, ended: 0 }], [{ total: 5, live: 2, ended: 3 }]])(
		'refuses counts that contradict each other %o',
		(counts) => {
			expect(deriveStatusCounts(counts)).toBeNull()
		},
	)
})

describe('fetchPublicationStatusCounts', () => {
	it('counts total, live and ended at the same moment and derives the statuses', async () => {
		const fetchFn = fetchAnswering({ [TOTAL]: 10, [LIVE]: 7, [ENDED]: 2 })

		const counts = await fetchPublicationStatusCounts({
			register: 'r 1',
			schema: 's1',
			prefix: '/index.php',
			headers: { requesttoken: 'x' },
			now: NOW,
			fetchFn,
		})

		expect(counts).toEqual({
			total: 10,
			concept: 3,
			published: 5,
			depublished: 2,
		})
		expect(fetchFn).toHaveBeenCalledTimes(3)
		const base =
			'/index.php/apps/openregister/api/objects/aggregations/r%201/s1/value'
		expect(fetchFn.mock.calls.map(([url]) => url)).toEqual([
			`${base}?${TOTAL}`,
			`${base}?${LIVE}`,
			`${base}?${ENDED}`,
		])
		for (const [, init] of fetchFn.mock.calls) {
			expect(init).toEqual({ method: 'GET', headers: { requesttoken: 'x' } })
		}
	})

	it.each([[{ register: '', schema: 's1' }], [{ register: 'r1', schema: '' }]])(
		'makes no request without a register and schema %o',
		async (ids) => {
			const fetchFn = vi.fn()

			expect(
				await fetchPublicationStatusCounts({ ...ids, now: NOW, fetchFn }),
			).toBeNull()
			expect(fetchFn).not.toHaveBeenCalled()
		},
	)

	it('gives up when one count is refused', async () => {
		const fetchFn = fetchAnswering({
			[TOTAL]: 10,
			[LIVE]: { status: 500 },
			[ENDED]: 2,
		})

		expect(
			await fetchPublicationStatusCounts({
				register: 'r1',
				schema: 's1',
				now: NOW,
				fetchFn,
			}),
		).toBeNull()
	})

	it('gives up when a count is not a number', async () => {
		const fetchFn = fetchAnswering({ [TOTAL]: '10', [LIVE]: 7, [ENDED]: 2 })

		expect(
			await fetchPublicationStatusCounts({
				register: 'r1',
				schema: 's1',
				now: NOW,
				fetchFn,
			}),
		).toBeNull()
	})

	it('gives up when the network fails', async () => {
		const fetchFn = vi.fn(async () => {
			throw new Error('offline')
		})

		expect(
			await fetchPublicationStatusCounts({
				register: 'r1',
				schema: 's1',
				now: NOW,
				fetchFn,
			}),
		).toBeNull()
	})
})

describe('catalogPairs', () => {
	it('lists every register and schema pair of the catalogues once', () => {
		expect(
			catalogPairs([
				{ registers: ['26'], schemas: ['40', '41'] },
				{ registers: [26], schemas: [40] },
				{ registers: [], schemas: ['42'] },
			]),
		).toEqual([
			{ register: '26', schema: '40' },
			{ register: '26', schema: '41' },
		])
	})

	it('answers no pairs for no catalogues', () => {
		expect(catalogPairs(undefined)).toEqual([])
	})

	it('keeps only pairs of installed registers that hold the schema, by id, uuid or slug', () => {
		const registers = [
			{
				id: 27,
				uuid: 'reg-uuid',
				slug: 'publication',
				schemas: [
					{ id: 42, slug: 'publication' },
					{ id: 67, uuid: 'sch-uuid', slug: 'page' },
				],
			},
		]
		expect(
			catalogPairs(
				[
					{ registers: ['27'], schemas: ['42', 'sch-uuid', '99'] },
					{ registers: ['publication'], schemas: ['page'] },
					{ registers: ['stackiq'], schemas: ['module', 'usage'] },
					{
						registers: ['Voorbeeld Registers 1'],
						schemas: ['Voorbeeld Schemas 1'],
					},
				],
				registers,
			),
		).toEqual([
			{ register: '27', schema: '42' },
			{ register: '27', schema: 'sch-uuid' },
			{ register: 'publication', schema: 'page' },
		])
	})

	it('keeps every pair while the installed registers are not known', () => {
		expect(
			catalogPairs([{ registers: ['stackiq'], schemas: ['module'] }], []),
		).toEqual([{ register: 'stackiq', schema: 'module' }])
	})
})

describe('fetchPairCounts', () => {
	it('reads each pair from the uncapped count endpoint', async () => {
		const fetchFn = vi.fn(async (url) => ({
			ok: true,
			json: async () => ({ value: url.includes('/40/') ? 1178 : 3 }),
		}))

		const counts = await fetchPairCounts({
			pairs: [
				{ register: '26', schema: '40' },
				{ register: '26', schema: '41' },
			],
			prefix: '/index.php',
			fetchFn,
		})

		expect(fetchFn).toHaveBeenCalledWith(
			'/index.php/apps/openregister/api/objects/aggregations/26/40/value?metric=count',
			{ method: 'GET', headers: {} },
		)
		expect(counts).toEqual([
			{ register: '26', schema: '40', count: 1178 },
			{ register: '26', schema: '41', count: 3 },
		])
	})

	it('leaves out a pair whose count fails and answers null when none can be read', async () => {
		const failing = vi.fn(async (url) =>
			url.includes('/41/')
				? { ok: false, json: async () => ({}) }
				: { ok: true, json: async () => ({ value: 7 }) },
		)
		expect(
			await fetchPairCounts({
				pairs: [
					{ register: '26', schema: '40' },
					{ register: '26', schema: '41' },
				],
				fetchFn: failing,
			}),
		).toEqual([{ register: '26', schema: '40', count: 7 }])

		const down = vi.fn(async () => {
			throw new Error('offline')
		})
		expect(
			await fetchPairCounts({
				pairs: [{ register: '26', schema: '40' }],
				fetchFn: down,
			}),
		).toBeNull()
		expect(await fetchPairCounts({ pairs: [] })).toBeNull()
	})

	it('reads the body of a refused count, so the browser closes the request', async () => {
		const text = vi.fn(async () => '{"status":404}')
		const refused = vi.fn(async () => ({
			ok: false,
			status: 404,
			text,
			json: async () => ({}),
		}))
		expect(
			await fetchPairCounts({
				pairs: [{ register: 'stackiq', schema: 'module' }],
				fetchFn: refused,
			}),
		).toBeNull()
		expect(text).toHaveBeenCalledTimes(1)
	})
})

describe('counts in one batch request', () => {
	/**
	 * A fetch that answers the batch POST with the given body (or status) and
	 * each GET with the count mapped to its query.
	 *
	 * @param {object|number} batchAnswer The batch body, or an HTTP status for a refusal.
	 * @param {object<string, number>} [counts] Query string → count, for the GET fallback.
	 * @return {Function} The fetch mock.
	 */
	function fetchWithBatch(batchAnswer, counts = {}) {
		return vi.fn(async (url) => {
			if (url.endsWith('/aggregations/batch')) {
				if (typeof batchAnswer === 'number') {
					return { ok: false, status: batchAnswer, text: async () => '' }
				}
				return { ok: true, json: async () => batchAnswer }
			}
			return {
				ok: true,
				json: async () => ({ value: counts[url.split('?')[1]] }),
			}
		})
	}
	const value = (n) => ({ status: 200, data: { value: n }, cache: 'miss' })

	it("sends the three status counts as one POST with each read's own query", async () => {
		const fetchFn = fetchWithBatch({ results: [value(10), value(7), value(2)] })

		const counts = await fetchPublicationStatusCounts({
			register: 'r1',
			schema: 's1',
			prefix: '/index.php',
			headers: { requesttoken: 'x' },
			now: NOW,
			fetchFn,
			batch: true,
		})

		expect(counts).toEqual({
			total: 10,
			concept: 3,
			published: 5,
			depublished: 2,
		})
		expect(fetchFn).toHaveBeenCalledTimes(1)
		const [url, init] = fetchFn.mock.calls[0]
		expect(url).toBe(
			'/index.php/apps/openregister/api/objects/aggregations/batch',
		)
		expect(init.method).toBe('POST')
		expect(init.headers).toEqual({
			requesttoken: 'x',
			'Content-Type': 'application/json',
		})
		expect(JSON.parse(init.body)).toEqual({
			reads: [TOTAL, LIVE, ENDED].map((query) => ({
				kind: 'value',
				register: 'r1',
				schema: 's1',
				query,
			})),
		})
	})

	it('gives up on the statuses when one read in the batch is refused', async () => {
		const fetchFn = fetchWithBatch({
			results: [value(10), { status: 403, data: { error: 'no' } }, value(2)],
		})

		expect(
			await fetchPublicationStatusCounts({
				register: 'r1',
				schema: 's1',
				now: NOW,
				fetchFn,
				batch: true,
			}),
		).toBeNull()
		expect(fetchFn).toHaveBeenCalledTimes(1)
	})

	it('falls back to one GET per count when the batch is refused', async () => {
		const fetchFn = fetchWithBatch(404, { [TOTAL]: 10, [LIVE]: 7, [ENDED]: 2 })

		expect(
			await fetchPublicationStatusCounts({
				register: 'r1',
				schema: 's1',
				now: NOW,
				fetchFn,
				batch: true,
			}),
		).toEqual({ total: 10, concept: 3, published: 5, depublished: 2 })
		expect(fetchFn).toHaveBeenCalledTimes(4)
	})

	it('falls back when the batch answer does not match the reads', async () => {
		const fetchFn = fetchWithBatch(
			{ results: [value(10)] },
			{ [TOTAL]: 10, [LIVE]: 7, [ENDED]: 2 },
		)

		expect(
			await fetchPublicationStatusCounts({
				register: 'r1',
				schema: 's1',
				now: NOW,
				fetchFn,
				batch: true,
			}),
		).toEqual({ total: 10, concept: 3, published: 5, depublished: 2 })
	})

	it('reads the pair counts in one POST and leaves out a refused pair', async () => {
		const fetchFn = fetchWithBatch({
			results: [value(4), { status: 404, data: { error: 'gone' } }],
		})

		const counts = await fetchPairCounts({
			pairs: [
				{ register: '27', schema: '42' },
				{ register: '27', schema: '99' },
			],
			fetchFn,
			batch: true,
		})

		expect(counts).toEqual([{ register: '27', schema: '42', count: 4 }])
		expect(fetchFn).toHaveBeenCalledTimes(1)
		expect(JSON.parse(fetchFn.mock.calls[0][1].body).reads).toEqual([
			{ kind: 'value', register: '27', schema: '42', query: countQuery() },
			{ kind: 'value', register: '27', schema: '99', query: countQuery() },
		])
	})

	it('asks a single pair with a GET, not a batch', async () => {
		const fetchFn = fetchWithBatch({ results: [] }, { [countQuery()]: 4 })

		expect(
			await fetchPairCounts({
				pairs: [{ register: '27', schema: '42' }],
				fetchFn,
				batch: true,
			}),
		).toEqual([{ register: '27', schema: '42', count: 4 }])
		expect(fetchFn.mock.calls[0][0]).toContain('/value?')
	})

	it('does not batch when OpenRegister does not advertise it', async () => {
		const fetchFn = fetchWithBatch(
			{ results: [] },
			{ [TOTAL]: 10, [LIVE]: 7, [ENDED]: 2 },
		)

		await fetchPublicationStatusCounts({
			register: 'r1',
			schema: 's1',
			now: NOW,
			fetchFn,
		})

		expect(fetchFn).toHaveBeenCalledTimes(3)
		expect(fetchFn.mock.calls.every(([url]) => url.includes('/value?'))).toBe(
			true,
		)
	})
})

describe('aggregationBatchAvailable', () => {
	it('reads the OpenRegister capability from the page', () => {
		pageState.capabilities = {
			openregister: { platform: { aggregationBatch: true } },
		}
		try {
			expect(aggregationBatchAvailable()).toBe(true)
		} finally {
			pageState.capabilities = undefined
		}
	})

	it('is off when the page carries no such capability', () => {
		expect(aggregationBatchAvailable()).toBe(false)
	})
})

describe('the Dashboard counts in one read', () => {
	const value = (n) => ({ status: 200, data: { value: n }, cache: 'miss' })
	const batchOf = (results) =>
		vi.fn(async () => ({ ok: true, json: async () => ({ results }) }))

	it('sends the status and pair counts as one POST, reusing the total for the publication pair', async () => {
		const fetchFn = batchOf([value(10), value(7), value(2), value(4)])

		const counts = await fetchDashboardCounts({
			register: '28',
			schema: '43',
			pairs: [
				{ register: '28', schema: '43' },
				{ register: '28', schema: '68' },
			],
			prefix: '/index.php',
			now: NOW,
			fetchFn,
			batch: true,
		})

		expect(fetchFn).toHaveBeenCalledTimes(1)
		const reads = JSON.parse(fetchFn.mock.calls[0][1].body).reads
		expect(reads.map(({ schema, query }) => [schema, query])).toEqual([
			['43', TOTAL],
			['43', LIVE],
			['43', ENDED],
			['68', 'metric=count'],
		])
		expect(counts).toEqual({
			status: { total: 10, concept: 3, published: 5, depublished: 2 },
			pairs: [
				{ register: '28', schema: '43', count: 10 },
				{ register: '28', schema: '68', count: 4 },
			],
		})
	})

	it('keeps the pair counts when the status counts contradict each other', async () => {
		const fetchFn = batchOf([value(1), value(7), value(2), value(4)])

		const counts = await fetchDashboardCounts({
			register: '28',
			schema: '43',
			pairs: [{ register: '28', schema: '68' }],
			now: NOW,
			fetchFn,
			batch: true,
		})

		expect(counts.status).toBeNull()
		expect(counts.pairs).toEqual([{ register: '28', schema: '68', count: 4 }])
	})

	it('reads only the pairs when the publication register is unknown, and nothing without pairs', async () => {
		const fetchFn = vi.fn(async () => ({
			ok: true,
			json: async () => ({ value: 3 }),
		}))

		expect(
			await fetchDashboardCounts({
				register: '',
				schema: '',
				pairs: [{ register: '28', schema: '68' }],
				fetchFn,
				batch: true,
			}),
		).toEqual({
			status: null,
			pairs: [{ register: '28', schema: '68', count: 3 }],
		})
		expect(fetchFn).toHaveBeenCalledTimes(1)
		expect(fetchFn.mock.calls[0][0]).toBe(
			'/apps/openregister/api/objects/aggregations/28/68/value?metric=count',
		)

		expect(
			await fetchDashboardCounts({
				register: '',
				schema: '',
				pairs: [],
				fetchFn,
			}),
		).toEqual({ status: null, pairs: null })
		expect(fetchFn).toHaveBeenCalledTimes(1)
	})
})
