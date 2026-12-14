/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
/**
 * The newest publications of each status, read by OpenRegister per status
 * instead of filtered in the browser from one large page.
 *
 * The status is derived from two dates (see publicationStatus.js). Each
 * status is one exact query, using OpenRegister's `orNull` modifier for the
 * "absent or" half:
 *   concept     → publicationDate > now, or no publicationDate
 *   published   → publicationDate ≤ now and (depublicationDate > now, or none)
 *   depublished → publicationDate ≤ now and depublicationDate ≤ now
 */

/** How many publications each dashboard status list shows. */
export const NEWEST_PER_STATUS = 10

/** The statuses the dashboard lists, in display order. */
export const LISTED_STATUSES = ['concept', 'published', 'depublished']

/**
 * The filter of one status, as query parameters.
 *
 * @param {string} status One of LISTED_STATUSES.
 * @param {string} nowIso The moment to measure at, as an ISO 8601 string.
 * @return {object<string, string>} Parameter → value.
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-status-lists-show-the-newest-publications-per-status
 */
export function statusListFilter(status, nowIso) {
	switch (status) {
		case 'concept':
			return {
				'publicationDate[gt]': nowIso,
				'publicationDate[orNull]': 'true',
			}
		case 'published':
			return {
				'publicationDate[lte]': nowIso,
				'depublicationDate[gt]': nowIso,
				'depublicationDate[orNull]': 'true',
			}
		case 'depublished':
			return {
				'publicationDate[lte]': nowIso,
				'depublicationDate[lte]': nowIso,
			}
		default:
			throw new Error(`Unknown publication status: ${status}`)
	}
}

/**
 * The query string of one status list: its filter, newest first, one page.
 *
 * @param {string} status One of LISTED_STATUSES.
 * @param {string} nowIso The moment to measure at, as an ISO 8601 string.
 * @param {number} [limit] How many publications to read.
 * @return {string} The query string, without the leading `?`.
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-status-lists-show-the-newest-publications-per-status
 */
export function statusListQuery(status, nowIso, limit = NEWEST_PER_STATUS) {
	const params = new URLSearchParams({
		_page: '1',
		_limit: String(limit),
		'_order[@self.updated]': 'desc',
		_extend: '@self.schema,@self.register',
	})
	for (const [key, value] of Object.entries(statusListFilter(status, nowIso))) {
		params.append(key, value)
	}
	return params.toString()
}

/**
 * Read the newest publications of every listed status, one request each,
 * in parallel. A failed read leaves that status empty with a null total.
 *
 * @param {object} options The request.
 * @param {string} [options.prefix] Path prefix, e.g. `/index.php`.
 * @param {object} [options.headers] Request headers.
 * @param {Date} [options.now] The moment to measure at.
 * @param {number} [options.limit] How many publications per status.
 * @param {function(string, object): Promise<Response>} [options.fetchFn] The fetch implementation.
 * @return {Promise<object<string, {results: Array<object>, total: number|null}>>} Per status.
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-status-lists-show-the-newest-publications-per-status
 */
export async function fetchNewestPerStatus({
	prefix = '',
	headers = {},
	now = new Date(),
	limit = NEWEST_PER_STATUS,
	fetchFn = (...args) => fetch(...args),
} = {}) {
	const nowIso = now.toISOString()
	const lists = await Promise.all(
		LISTED_STATUSES.map(async (status) => {
			try {
				const response = await fetchFn(
					`${prefix}/apps/opencatalogi/api/publications?${statusListQuery(status, nowIso, limit)}`,
					{ method: 'GET', headers },
				)
				if (!response.ok) {
					await response.text?.().catch(() => {})
					return [status, { results: [], total: null }]
				}
				const data = await response.json()
				const results = Array.isArray(data?.results) ? data.results : []
				const total = Number.isInteger(data?.total) ? data.total : null
				return [status, { results: results.slice(0, limit), total }]
			} catch {
				return [status, { results: [], total: null }]
			}
		}),
	)
	return Object.fromEntries(lists)
}
