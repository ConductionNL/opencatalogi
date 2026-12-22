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
	if (!Object.hasOwn(STATUS_FILTERS, status)) {
		throw new Error(`Unknown publication status: ${status}`)
	}

	return STATUS_FILTERS[status](nowIso)
}

/** Every listed status with its filter, measured at one moment. */
const STATUS_FILTERS = {
	concept: (nowIso) => ({
		'publicationDate[gt]': nowIso,
		'publicationDate[orNull]': 'true',
	}),
	published: (nowIso) => ({
		'publicationDate[lte]': nowIso,
		'depublicationDate[gt]': nowIso,
		'depublicationDate[orNull]': 'true',
	}),
	depublished: (nowIso) => ({
		'publicationDate[lte]': nowIso,
		'depublicationDate[lte]': nowIso,
	}),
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

const EMPTY_LIST = () => ({ results: [], total: null })

/**
 * Read one status list; a failed read leaves it empty with a null total.
 *
 * @param {function(string, object): Promise<Response>} fetchFn The fetch implementation.
 * @param {string} url The request URL.
 * @param {object} headers Request headers.
 * @param {number} limit How many publications to keep.
 * @return {Promise<{results: Array<object>, total: number|null}>} The list.
 */
async function readStatusList(fetchFn, url, headers, limit) {
	try {
		const response = await fetchFn(url, { method: 'GET', headers })
		if (!response.ok) {
			await response.text?.().catch(() => {})
			return EMPTY_LIST()
		}
		return parseStatusList(await response.json(), limit)
	} catch {
		return EMPTY_LIST()
	}
}

/**
 * The results and total of one status response.
 *
 * @param {object} data The parsed response body.
 * @param {number} limit How many publications to keep.
 * @return {{results: Array<object>, total: number|null}} The list.
 */
function parseStatusList(data, limit) {
	const results = Array.isArray(data?.results) ? data.results : []
	const total = Number.isInteger(data?.total) ? data.total : null
	return { results: results.slice(0, limit), total }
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
			const url = `${prefix}/apps/opencatalogi/api/publications?${statusListQuery(status, nowIso, limit)}`
			return [status, await readStatusList(fetchFn, url, headers, limit)]
		}),
	)
	return Object.fromEntries(lists)
}
