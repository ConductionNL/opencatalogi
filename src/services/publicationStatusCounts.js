/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
/**
 * Publication totals per status, counted by OpenRegister instead of in the browser.
 *
 * The status of a publication is derived from two dates (see publicationStatus.js).
 * OpenRegister's ad-hoc aggregation (`.../aggregations/{register}/{schema}/value`)
 * counts with AND-ed operator filters, so each status is a difference of counts:
 *   depublished = withdrawn (depublicationDate ≤ now)
 *   published   = live (publicationDate ≤ now) − ended (live and withdrawn)
 *   concept     = undated (no publicationDate) − undated and withdrawn
 *   scheduled   = upcoming (publicationDate > now) − upcoming and withdrawn − invalid
 * An invalid window (depublicationDate ≤ publicationDate, both ahead) compares two
 * fields, which no filter can, so those few publications are read and checked here.
 * When the statuses do not add up to the total, a date the filters cannot place
 * (an empty or unparsable one) is in none of them, and the counts are refused.
 */

/** The most pages of upcoming windows read before giving up. */
const MAX_WINDOW_PAGES = 20

/**
 * The filter parameters of a query.
 *
 * @param {Object<string, Object<string, string>>} filters Field → operator → value.
 * @param {URLSearchParams} [params] The parameters to add them to.
 * @return {URLSearchParams} The parameters.
 * @spec openspec/changes/dashboard-consume-or-aggregations/tasks.md
 */
function withFilters(filters, params = new URLSearchParams()) {
	for (const [field, operators] of Object.entries(filters)) {
		for (const [operator, value] of Object.entries(operators)) {
			params.append(`filter[${field}][${operator}]`, value)
		}
	}
	return params
}

/**
 * The query string of one ad-hoc count with optional filters.
 *
 * @param {Object<string, Object<string, string>>} filters Field → operator → value.
 * @return {string} The query string, without the leading `?`.
 * @spec openspec/changes/dashboard-consume-or-aggregations/tasks.md
 */
export function countQuery(filters = {}) {
	return withFilters(filters, new URLSearchParams({ metric: 'count' })).toString()
}

/**
 * The filters of the counts the statuses are derived from.
 *
 * @param {string} nowIso The moment to measure at, as an ISO 8601 string.
 * @return {Object<string, Object>} Count name → its filters.
 * @spec openspec/changes/dashboard-consume-or-aggregations/tasks.md
 */
export function statusCountFilters(nowIso) {
	const passed = { lte: nowIso }
	const absent = { isnull: 'true' }
	return {
		total: {},
		live: { publicationDate: passed },
		ended: { publicationDate: passed, depublicationDate: passed },
		withdrawn: { depublicationDate: passed },
		undated: { publicationDate: absent },
		undatedWithdrawn: { publicationDate: absent, depublicationDate: passed },
		upcoming: { publicationDate: { gt: nowIso } },
		upcomingWithdrawn: { publicationDate: { gt: nowIso }, depublicationDate: passed },
	}
}

/**
 * Whether a value is a count: a whole number, zero or more.
 *
 * @param {number|null|undefined} n The value.
 * @return {boolean} True for a count.
 */
function isCount(n) {
	return Number.isInteger(n) && n >= 0
}

/**
 * Whether the counts cannot be split into statuses: a count is missing or not a
 * count, or a part is larger than the whole it is part of.
 *
 * @param {Object<string, ?number>} counts The counts of `statusCountFilters`, plus `invalid`.
 * @return {boolean} True when the counts must be refused.
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */
function countsContradict(counts) {
	const { live, ended, withdrawn, undated, undatedWithdrawn, upcoming, upcomingWithdrawn, invalid } = counts
	const missing = !Object.keys(statusCountFilters('')).every((name) => isCount(counts[name]))
		|| (invalid !== null && !isCount(invalid))
	return missing || ended > live || undatedWithdrawn > undated || upcomingWithdrawn > upcoming
		|| ended + undatedWithdrawn + upcomingWithdrawn > withdrawn
		|| invalid > upcoming - upcomingWithdrawn
}

/**
 * Derive the per-status totals from the counts.
 *
 * Without the invalid-window count (`invalid: null`) the other statuses still
 * hold, and only scheduled and invalid are left null.
 *
 * @param {Object<string, ?number>} counts The counts of `statusCountFilters`, plus `invalid`.
 * @return {{total: number, concept: number, scheduled: ?number, published: number, depublished: number, invalid: ?number}|null}
 *   The totals, or null when a count is missing or the counts contradict each other.
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */
export function deriveStatusCounts(counts) {
	if (countsContradict(counts)) {
		return null
	}
	const { total, live, ended, withdrawn, undated, undatedWithdrawn, upcoming, upcomingWithdrawn, invalid } = counts
	const published = live - ended
	const concept = undated - undatedWithdrawn
	const notYetLive = upcoming - upcomingWithdrawn
	if (concept + notYetLive + published + withdrawn !== total) {
		return null
	}
	const scheduled = invalid === null ? null : notYetLive - invalid
	return { total, concept, scheduled, published, depublished: withdrawn, invalid }
}

/**
 * Read one ad-hoc count.
 *
 * @param {function(string, object): Promise<Response>} fetchFn The fetch implementation.
 * @param {string} url The aggregation URL, query included.
 * @param {object} headers The request headers.
 * @return {Promise<number|null>} The count, or null when the request or its answer fails.
 * @spec openspec/changes/dashboard-consume-or-aggregations/tasks.md
 */
async function readCount(fetchFn, url, headers) {
	const response = await fetchFn(url, { method: 'GET', headers })
	if (!response.ok) {
		// Read the refusal's body: left unread, the browser keeps the request
		// open until the page is collected (a 404 for a missing register stayed
		// "in flight" for the whole visit).
		await response.text?.().catch(() => {})
		return null
	}
	const data = await response.json()
	return typeof data?.value === 'number' ? data.value : null
}

/**
 * Whether a window closes on or before it opens.
 *
 * @param {object} publication A publication with both dates.
 * @return {boolean} True for an invalid window.
 */
function closesBeforeOpening(publication) {
	const opens = new Date(publication?.publicationDate).getTime()
	const closes = new Date(publication?.depublicationDate).getTime()
	return !Number.isNaN(opens) && !Number.isNaN(closes) && closes <= opens
}

/**
 * Count the invalid windows among the publications whose both dates lie ahead.
 *
 * @param {function(string, object): Promise<Response>} fetchFn The fetch implementation.
 * @param {string} listUrl The objects list URL, without query.
 * @param {string} nowIso The moment to measure at.
 * @param {object} headers The request headers.
 * @return {Promise<number|null>} The count, or null when a page cannot be read.
 */
async function countInvalidWindows(fetchFn, listUrl, nowIso, headers) {
	const filters = { publicationDate: { gt: nowIso }, depublicationDate: { gt: nowIso } }
	let invalid = 0
	for (let page = 1; page <= MAX_WINDOW_PAGES; page++) {
		const params = withFilters(filters)
		params.append('_fields', 'publicationDate,depublicationDate')
		params.append('_limit', '500')
		params.append('_page', String(page))
		const response = await fetchFn(`${listUrl}?${params}`, { method: 'GET', headers })
		if (!response.ok) {
			return null
		}
		const data = await response.json()
		if (!Array.isArray(data?.results)) {
			return null
		}
		invalid += data.results.filter(closesBeforeOpening).length
		if (!(page < Number(data.pages))) {
			return invalid
		}
	}
	return null
}

/**
 * Count the publications per status through OpenRegister's ad-hoc aggregation.
 *
 * @param {object} options The request.
 * @param {string} options.register The publication register id.
 * @param {string} options.schema The publication schema id.
 * @param {string} [options.prefix] Path prefix, e.g. `/index.php`.
 * @param {object} [options.headers] Request headers.
 * @param {Date} [options.now] The moment to measure at.
 * @param {function(string, object): Promise<Response>} [options.fetchFn] The fetch implementation.
 * @return {Promise<{total: number, concept: number, scheduled: ?number, published: number, depublished: number, invalid: ?number}|null>}
 *   The totals, or null when the register or schema is unknown or a count fails.
 * @spec openspec/changes/dashboard-consume-or-aggregations/tasks.md
 */
export async function fetchPublicationStatusCounts({
	register,
	schema,
	prefix = '',
	headers = {},
	now = new Date(),
	fetchFn = (...args) => fetch(...args),
}) {
	if (!register || !schema) {
		return null
	}
	const pair = `${encodeURIComponent(register)}/${encodeURIComponent(schema)}`
	const base = `${prefix}/apps/openregister/api/objects`
	const nowIso = now.toISOString()
	const filters = statusCountFilters(nowIso)
	try {
		const names = Object.keys(filters)
		const values = await Promise.all(
			names.map((name) =>
				readCount(fetchFn, `${base}/aggregations/${pair}/value?${countQuery(filters[name])}`, headers),
			),
		)
		const counts = Object.fromEntries(names.map((name, i) => [name, values[i]]))
		counts.invalid = await countInvalidWindows(fetchFn, `${base}/${pair}`, nowIso, headers)
		return deriveStatusCounts(counts)
	} catch {
		return null
	}
}

/**
 * Whether a catalogue's register or schema reference names one of the given
 * entries, by id, uuid or slug (a catalogue may store any of the three).
 *
 * @param {Array<object>} entries - Registers, or one register's schemas
 * @param {string|number} reference - The catalogue's reference
 * @return {object|undefined} The entry it names
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */
function named(entries, reference) {
	const wanted = String(reference)
	return entries.find((entry) => [entry?.id, entry?.uuid, entry?.slug].filter((key) => key !== undefined && key !== null).some((key) => String(key) === wanted))
}

/**
 * The distinct (register, schema) pairs the catalogues show publications from.
 *
 * With the installed registers (`settings.availableRegisters`, each with its
 * schemas) a pair is kept only when its register is installed and holds that
 * schema: a catalogue that names an app's register which is not installed here
 * (a shipped catalogue for stackiq, an example catalogue) would only be asked
 * for a count OpenRegister answers 404, on every Dashboard load. Without the
 * registers every pair is kept, as before.
 *
 * @param {Array<object>} catalogs - The catalogues, each with `registers` and `schemas`
 * @param {Array<object>} [registers] - The installed registers, each with `schemas`
 * @return {Array<{register: string, schema: string}>} The pairs, each once
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */
export function catalogPairs(catalogs, registers = []) {
	const installed = listOf(registers)
	const pairs = new Map()
	for (const catalog of listOf(catalogs)) {
		for (const register of listOf(catalog?.registers)) {
			for (const schema of listOf(catalog?.schemas)) {
				const key = `${register}-${schema}`
				if (!pairs.has(key) && countable(installed, register, schema)) {
					pairs.set(key, { register: String(register), schema: String(schema) })
				}
			}
		}
	}
	return [...pairs.values()]
}

/**
 * The value when it is an array, else none.
 *
 * @param {Array|undefined|null|object} value - Anything
 * @return {Array} The array, or an empty one
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */
function listOf(value) {
	return Array.isArray(value) ? value : []
}

/**
 * Whether a catalogue pair can be counted: both references set and, when the
 * installed registers are known, the register installed and holding the schema.
 *
 * @param {Array<object>} installed - The installed registers, or none when unknown
 * @param {string|number} register - The catalogue's register reference
 * @param {string|number} schema - The catalogue's schema reference
 * @return {boolean} Whether to ask its count
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */
function countable(installed, register, schema) {
	if (String(register) === '' || String(schema) === '') {
		return false
	}
	if (installed.length === 0) {
		return true
	}
	const known = named(installed, register)
	return known !== undefined && named(listOf(known.schemas), schema) !== undefined
}

/**
 * The publication count of each pair from OpenRegister's uncapped count endpoint.
 *
 * A pair whose count cannot be read is left out; when none can be read the
 * answer is null, so the caller keeps its own (possibly truncated) counts.
 *
 * @param {object} options - The options
 * @param {Array<{register: string, schema: string}>} options.pairs - The pairs to count
 * @param {string} [options.prefix] - `/index.php` when the app runs behind it
 * @param {object} [options.headers] - The request headers
 * @param {function(string, object): Promise<Response>} [options.fetchFn] - The fetch implementation
 * @return {Promise<Array<{register: string, schema: string, count: number}>|null>} The counts
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */
export async function fetchPairCounts({
	pairs,
	prefix = '',
	headers = {},
	fetchFn = (...args) => fetch(...args),
}) {
	if (!Array.isArray(pairs) || pairs.length === 0) {
		return null
	}
	const counts = await Promise.all(
		pairs.map(({ register, schema }) =>
			readCount(
				fetchFn,
				`${prefix}/apps/openregister/api/objects/aggregations/${encodeURIComponent(register)}/${encodeURIComponent(schema)}/value?${countQuery()}`,
				headers,
			).catch(() => null),
		),
	)
	const read = pairs
		.map((pair, index) => ({ ...pair, count: counts[index] }))
		.filter(({ count }) => Number.isInteger(count) && count >= 0)
	return read.length > 0 ? read : null
}
