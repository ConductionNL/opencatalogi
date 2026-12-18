/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The dashboard's status lists read the newest publications of each status
 * from OpenRegister, one small read per status, instead of one page of up to
 * 1,000 publications filtered in the browser.
 *
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-status-lists-show-the-newest-publications-per-status
 */
import {
	fetchNewestPerStatus,
	LISTED_STATUSES,
	NEWEST_PER_STATUS,
	statusListFilter,
	statusListQuery,
} from './newestPublications.js'

const NOW = '2026-12-07T03:00:00.000Z'

describe('statusListFilter', () => {
	it('asks for a concept as a future or absent publication date', () => {
		expect(statusListFilter('concept', NOW)).toEqual({
			'publicationDate[gt]': NOW,
			'publicationDate[orNull]': 'true',
		})
	})

	it('asks for a published one as live and not (yet) withdrawn', () => {
		expect(statusListFilter('published', NOW)).toEqual({
			'publicationDate[lte]': NOW,
			'depublicationDate[gt]': NOW,
			'depublicationDate[orNull]': 'true',
		})
	})

	it('asks for a depublished one as live and withdrawn', () => {
		expect(statusListFilter('depublished', NOW)).toEqual({
			'publicationDate[lte]': NOW,
			'depublicationDate[lte]': NOW,
		})
	})

	it('refuses an unknown status', () => {
		expect(() => statusListFilter('archived', NOW)).toThrow(
			'Unknown publication status',
		)
	})
})

describe('statusListQuery', () => {
	it('reads one page of the newest, with schema and register', () => {
		const params = new URLSearchParams(statusListQuery('depublished', NOW))
		expect(params.get('_limit')).toBe(String(NEWEST_PER_STATUS))
		expect(params.get('_page')).toBe('1')
		expect(params.get('_order[@self.updated]')).toBe('desc')
		expect(params.get('_extend')).toBe('@self.schema,@self.register')
		expect(params.get('depublicationDate[lte]')).toBe(NOW)
	})
})

describe('fetchNewestPerStatus', () => {
	const ok = (body) => ({ ok: true, json: async () => body })

	it('sends one read per status, in parallel, and keeps each total', async () => {
		const fetchFn = jest.fn(async (url) => {
			const params = new URLSearchParams(url.split('?')[1])
			if (params.has('publicationDate[orNull]')) {
				return ok({ results: [{ id: 'c1' }], total: 206 })
			}
			if (params.has('depublicationDate[orNull]')) {
				return ok({ results: [{ id: 'p1' }, { id: 'p2' }], total: 608 })
			}
			return ok({ results: [], total: 0 })
		})
		const lists = await fetchNewestPerStatus({
			prefix: '/index.php',
			now: new Date(NOW),
			fetchFn,
		})
		expect(fetchFn).toHaveBeenCalledTimes(LISTED_STATUSES.length)
		expect(fetchFn.mock.calls[0][0]).toMatch(
			/^\/index\.php\/apps\/opencatalogi\/api\/publications\?/,
		)
		expect(fetchFn.mock.calls.every(([url]) => url.includes('_limit=10'))).toBe(
			true,
		)
		expect(lists).toEqual({
			concept: { results: [{ id: 'c1' }], total: 206 },
			published: { results: [{ id: 'p1' }, { id: 'p2' }], total: 608 },
			depublished: { results: [], total: 0 },
		})
	})

	it('leaves a status empty with an unknown total when its read fails', async () => {
		const text = jest.fn(async () => '')
		const fetchFn = jest.fn(async (url) => {
			if (url.includes('publicationDate%5BorNull%5D')) {
				return { ok: false, text }
			}
			if (url.includes('depublicationDate%5BorNull%5D')) {
				throw new Error('offline')
			}
			return ok({ results: [{ id: 'd1' }], total: 'many' })
		})
		const lists = await fetchNewestPerStatus({ now: new Date(NOW), fetchFn })
		expect(text).toHaveBeenCalled()
		expect(lists).toEqual({
			concept: { results: [], total: null },
			published: { results: [], total: null },
			depublished: { results: [{ id: 'd1' }], total: null },
		})
	})
})
