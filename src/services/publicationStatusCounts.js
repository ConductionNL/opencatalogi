/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
/**
 * Publication totals per status, counted by OpenRegister instead of in the browser.
 *
 * The status of a publication is derived from two dates (see publicationStatus.js):
 *   concept     → no publicationDate, or one in the future
 *   published   → publicationDate ≤ now and no depublicationDate ≤ now
 *   depublished → publicationDate ≤ now and depublicationDate ≤ now
 *
 * OpenRegister's ad-hoc aggregation (`.../aggregations/{register}/{schema}/value`)
 * counts with AND-ed operator filters, which cannot say "absent OR in the future"
 * directly. Three counts that only need `lte` give all three statuses exactly:
 *   total, live (publicationDate ≤ now), ended (live and depublicationDate ≤ now)
 *   concept = total − live, published = live − ended, depublished = ended.
 *
 * When OpenRegister advertises `aggregationBatch`, the counts of one call go
 * out as one `POST .../aggregations/batch` instead of one GET each (every
 * request pays Nextcloud's bootstrap and queues for the same php-fpm workers).
 */
import { loadState } from '@nextcloud/initial-state'

/**
 * Whether OpenRegister answers several aggregation reads in one request.
 *
 * @return {boolean} True when the capability says so.
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */
export function aggregationBatchAvailable() {
	try {
		// What @nextcloud/capabilities' getCapabilities() reads.
		return (
			loadState('core', 'capabilities', {})?.openregister?.platform
				?.aggregationBatch === true
		)
	} catch {
		return false
	}
}

/**
 * The query string of one ad-hoc count with optional `lte` filters.
 *
 * @param {object<string, string>} lteFilters Field → upper bound (inclusive).
 * @return {string} The query string, without the leading `?`.
 * @spec openspec/changes/dashboard-consume-or-aggregations/tasks.md
 */
export function countQuery(lteFilters = {}) {
	const params = new URLSearchParams({ metric: 'count' })
	for (const [field, bound] of Object.entries(lteFilters)) {
		params.append(`filter[${field}][lte]`, bound)
	}
	return params.toString()
}

/**
 * The filters of the three counts the statuses are derived from.
 *
 * @param {string} nowIso The moment to measure at, as an ISO 8601 string.
 * @return {{total: object, live: object, ended: object}} Field → `lte` bound per count.
 * @spec openspec/changes/dashboard-consume-or-aggregations/tasks.md
 */
export function statusCountFilters(nowIso) {
	return {
		total: {},
		live: { publicationDate: nowIso },
		ended: { publicationDate: nowIso, depublicationDate: nowIso },
	}
}

/**
 * Derive the per-status totals from the three counts.
 *
 * @param {{total: ?number, live: ?number, ended: ?number}} counts The three counts.
 * @return {{total: number, concept: number, published: number, depublished: number}|null}
 *   The totals, or null when a count is missing or the counts contradict each other.
 * @spec openspec/changes/dashboard-consume-or-aggregations/tasks.md
 */
export function deriveStatusCounts({ total, live, ended }) {
	const valid = [total, live, ended].every((n) => Number.isInteger(n) && n >= 0)
	if (!valid || live > total || ended > live) {
		return null
	}
	return {
		total,
		concept: total - live,
		published: live - ended,
		depublished: ended,
	}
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
 * Read several counts in one batch request.
 *
 * @param {function(string, object): Promise<Response>} fetchFn The fetch implementation.
 * @param {Array<{register: string, schema: string, query: string}>} reads The counts.
 * @param {string} prefix Path prefix, e.g. `/index.php`.
 * @param {object} headers The request headers (with the request token).
 * @return {Promise<Array<number|null>|null>} One count (or null) per read, in order; null when the batch itself fails.
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */
async function readCountsInOneRequest(fetchFn, reads, prefix, headers) {
	try {
		const response = await postBatch(fetchFn, { reads, prefix, headers })
		if (!response.ok) {
			await response.text?.().catch(() => {})
			return null
		}
		return batchValues(await response.json(), reads.length)
	} catch {
		return null
	}
}

/**
 * Sends the batch request.
 *
 * @param {function(string, object): Promise<Response>} fetchFn The fetch implementation.
 * @param {{reads: Array<{register: string, schema: string, query: string}>, prefix: string, headers: object}} batch The counts, the path prefix (e.g. `/index.php`) and the request headers.
 * @return {Promise<Response>} The response.
 */
function postBatch(fetchFn, { reads, prefix, headers }) {
	return fetchFn(`${prefix}/apps/openregister/api/objects/aggregations/batch`, {
		method: 'POST',
		headers: { ...headers, 'Content-Type': 'application/json' },
		body: batchBody(reads),
	})
}

/**
 * The JSON body of a batch request: one value read per count.
 *
 * @param {Array<{register: string, schema: string, query: string}>} reads The counts.
 * @return {string} The JSON body.
 */
function batchBody(reads) {
	return JSON.stringify({
		reads: reads.map(({ register, schema, query }) => ({
			kind: 'value',
			register: String(register),
			schema: String(schema),
			query,
		})),
	})
}

/**
 * The count of each read in a batch answer.
 *
 * @param {object|null} data The answer body.
 * @param {number} expected How many reads were sent.
 * @return {Array<number|null>|null} One count (or null) per read; null when the answer does not carry one per read.
 */
function batchValues(data, expected) {
	const results = Array.isArray(data?.results) ? data.results : null
	if (results === null || results.length !== expected) {
		return null
	}

	return results.map(resultValue)
}

/**
 * The count of one result of a batch answer.
 *
 * @param {object|null} item One result.
 * @return {number|null} The count, or null when that read did not succeed.
 */
function resultValue(item) {
	return item?.status === 200 && typeof item?.data?.value === 'number'
		? item.data.value
		: null
}

/**
 * Read counts: in one batch request when asked and there are several,
 * otherwise (or when the batch fails) one GET each.
 *
 * @param {function(string, object): Promise<Response>} fetchFn The fetch implementation.
 * @param {Array<{register: string, schema: string, query: string}>} reads The counts.
 * @param {object} options The request options.
 * @param {string} options.prefix Path prefix, e.g. `/index.php`.
 * @param {object} options.headers The request headers.
 * @param {boolean} options.batch Whether OpenRegister serves the batch.
 * @return {Promise<Array<number|null>>} One count (or null) per read, in order.
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */
async function readCounts(fetchFn, reads, { prefix, headers, batch }) {
	if (batch && reads.length > 1) {
		const counts = await readCountsInOneRequest(fetchFn, reads, prefix, headers)
		if (counts !== null) {
			return counts
		}
	}
	return Promise.all(
		reads.map((read) =>
			readCount(fetchFn, aggregationUrl(prefix, read), headers).catch(
				() => null,
			),
		),
	)
}

/**
 * The aggregation URL of one count read.
 *
 * @param {string} prefix The webroot prefix.
 * @param {{register: string, schema: string, query: string}} read The read.
 * @return {string} The URL.
 */
function aggregationUrl(prefix, { register, schema, query }) {
	return `${prefix}/apps/openregister/api/objects/aggregations/${encodeURIComponent(register)}/${encodeURIComponent(schema)}/value?${query}`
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
 * @param {boolean} [options.batch] Send the three counts as one batch (default: when OpenRegister advertises it).
 * @return {Promise<{total: number, concept: number, published: number, depublished: number}|null>}
 *   The totals, or null when the register or schema is unknown or a count fails.
 * @spec openspec/changes/dashboard-consume-or-aggregations/tasks.md
 */
export async function fetchPublicationStatusCounts(options) {
	const { register, schema, now = new Date() } = options
	if (!register || !schema) {
		return null
	}
	const filters = statusCountFilters(now.toISOString())
	const { fetchFn, settings } = readSettings(options)
	try {
		const reads = statusReads({ register, schema }, filters)
		const [total, live, ended] = await readCounts(fetchFn, reads, settings)

		return deriveStatusCounts({ total, live, ended })
	} catch {
		return null
	}
}

/**
 * The three reads of a status count: total, live and ended.
 *
 * @param {{register: string, schema: string}} target The publication register and schema ids.
 * @param {object} filters The filter of each count, by key.
 * @return {Array<{register: string, schema: string, query: string}>} The reads.
 */
function statusReads({ register, schema }, filters) {
	return ['total', 'live', 'ended'].map((key) => ({
		register,
		schema,
		query: countQuery(filters[key]),
	}))
}

/**
 * The fetch implementation and the read settings of a counts request, with
 * their defaults.
 *
 * @param {object} options The request options.
 * @return {{fetchFn: function, settings: {prefix: string, headers: object, batch: boolean}}} What readCounts takes.
 */
function readSettings({
	prefix = '',
	headers = {},
	fetchFn = (...args) => fetch(...args),
	batch = aggregationBatchAvailable(),
}) {
	return { fetchFn, settings: { prefix, headers, batch } }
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
	return entries.find((entry) =>
		[entry?.id, entry?.uuid, entry?.slug]
			.filter((key) => key !== undefined && key !== null)
			.some((key) => String(key) === wanted),
	)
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
		addCatalogPairs(pairs, { catalog, installed })
	}
	return [...pairs.values()]
}

/**
 * Adds the countable pairs of one catalogue to the pairs seen so far.
 *
 * @param {Map<string, {register: string, schema: string}>} pairs - The pairs by key, extended in place
 * @param {{catalog: object, installed: Array<object>}} source - The catalogue, with `registers` and `schemas`, and the installed registers (none when unknown)
 */
function addCatalogPairs(pairs, { catalog, installed }) {
	for (const register of listOf(catalog?.registers)) {
		for (const schema of listOf(catalog?.schemas)) {
			const key = `${register}-${schema}`
			if (!pairs.has(key) && countable(installed, register, schema)) {
				pairs.set(key, {
					register: String(register),
					schema: String(schema),
				})
			}
		}
	}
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
 * @param {boolean} [options.batch] - Send the counts as one batch (default: when OpenRegister advertises it)
 * @return {Promise<Array<{register: string, schema: string, count: number}>|null>} The counts
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */
export async function fetchPairCounts(options) {
	const { pairs } = options
	if (!Array.isArray(pairs) || pairs.length === 0) {
		return null
	}
	const { fetchFn, settings } = readSettings(options)
	const counts = await readCounts(fetchFn, countRequests(pairs), settings)
	const read = pairs
		.map((pair, index) => ({ ...pair, count: counts[index] }))
		.filter(({ count }) => Number.isInteger(count) && count >= 0)
	return read.length > 0 ? read : null
}

/**
 * One count request per register/schema pair.
 *
 * @param {Array<{register: string, schema: string}>} pairs - The pairs to count
 * @return {Array<{register: string, schema: string, query: object}>} The requests
 */
function countRequests(pairs) {
	return pairs.map(({ register, schema }) => ({
		register,
		schema,
		query: countQuery(),
	}))
}

/**
 * The status counts and the catalogue pair counts in one read.
 *
 * The Dashboard asked them as two batches: the pair batch waited for the
 * catalogues and went out ~100 ms after the status batch, so the page waited
 * for two batch round trips, and both carried the same unfiltered count of the
 * publication schema. Here every count goes out together and a pair that is
 * the publication register and schema reuses the status `total` read.
 *
 * @param {object} options The request.
 * @param {string} options.register The publication register id.
 * @param {string} options.schema The publication schema id.
 * @param {Array<{register: string, schema: string}>} options.pairs The catalogue pairs.
 * @param {string} [options.prefix] Path prefix, e.g. `/index.php`.
 * @param {object} [options.headers] Request headers.
 * @param {Date} [options.now] The moment to measure at.
 * @param {function(string, object): Promise<Response>} [options.fetchFn] The fetch implementation.
 * @param {boolean} [options.batch] Send the counts as one batch (default: when OpenRegister advertises it).
 * @return {Promise<{status: object|null, pairs: Array<{register: string, schema: string, count: number}>|null}>}
 *   The status totals as fetchPublicationStatusCounts answers them, and the pair counts as fetchPairCounts does.
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */
export async function fetchDashboardCounts(options) {
	const { register, schema, pairs, now = new Date() } = options
	const plan = planDashboardReads({ register, schema, pairs, now })
	if (plan.reads.length === 0) {
		return { status: null, pairs: null }
	}
	const { fetchFn, settings } = readSettings(options)

	let counts
	try {
		counts = await readCounts(fetchFn, plan.reads, settings)
	} catch {
		counts = plan.reads.map(() => null)
	}

	return dashboardFromCounts(plan, counts)
}

/**
 * The reads a dashboard needs: the status counts of the main pair, then one
 * total per other pair (a pair equal to the main one reuses its total).
 *
 * @param {object} args The main register and schema, the pairs and the clock.
 * @return {{reads: object[], statusAt: object, pairList: object[], pairAt: number[]}} The reads and where each answer sits.
 */
function planDashboardReads({ register, schema, pairs, now }) {
	const reads = []
	const statusAt = {}
	if (register && schema) {
		const filters = statusCountFilters(now.toISOString())
		for (const key of ['total', 'live', 'ended']) {
			statusAt[key] = reads.length
			reads.push({ register, schema, query: countQuery(filters[key]) })
		}
	}
	const pairList = Array.isArray(pairs) ? pairs : []
	const pairAt = pairList.map((pair) => {
		if (
			statusAt.total !== undefined
			&& String(pair.register) === String(register)
			&& String(pair.schema) === String(schema)
		) {
			return statusAt.total
		}
		reads.push({
			register: pair.register,
			schema: pair.schema,
			query: countQuery(),
		})
		return reads.length - 1
	})
	return { reads, statusAt, pairList, pairAt }
}

/**
 * The dashboard answer from the counts, laid out as planned.
 *
 * @param {object} plan The plan of planDashboardReads.
 * @param {Array<number|null>} counts The count per read.
 * @return {{status: object|null, pairs: object[]|null}} The status counts and the pairs that have a count.
 */
function dashboardFromCounts({ statusAt, pairList, pairAt }, counts) {
	const status =
		statusAt.total === undefined
			? null
			: deriveStatusCounts({
					total: counts[statusAt.total],
					live: counts[statusAt.live],
					ended: counts[statusAt.ended],
				})
	const read = pairList
		.map((pair, index) => ({ ...pair, count: counts[pairAt[index]] }))
		.filter(({ count }) => Number.isInteger(count) && count >= 0)
	return { status, pairs: read.length > 0 ? read : null }
}
