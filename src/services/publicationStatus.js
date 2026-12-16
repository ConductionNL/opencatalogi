/**
 * Centralised publication-status helpers.
 *
 * Status is derived purely from the object's own properties:
 *   publicationDate   – the date the publication goes (or went) live
 *   depublicationDate – the date the publication was (or will be) withdrawn
 * A schema that keeps its dates under the Dutch names (`publicatiedatum`,
 * `depublicatiedatum`) is read through those, the English name first, as
 * publicationWindow.js does.
 *
 * Rules, checked in this order:
 *   depublished → depublicationDate ≤ now, whatever publicationDate is
 *   concept     → no publicationDate (and no depublicationDate ≤ now)
 *   published   → publicationDate ≤ now (and no depublicationDate ≤ now)
 *   invalid     → publicationDate > now and depublicationDate ≤ publicationDate: the window closes before it opens, so it never goes live
 *   scheduled   → any other publicationDate > now
 */

/** A date without a time, such as `2024-01-01`. */
export const DATE_ONLY = /^\d{4}-\d{2}-\d{2}$/

/**
 * A publication or depublication date as a moment. A date-only value is the start of that day in UTC, as OpenRegister compares it when the list filters on a status and the dashboard counts, so a row's status matches the filter that finds it. Show such a value with `timeZone: 'UTC'` to show the day as stored.
 *
 * @param {string|null|undefined} value The date.
 * @return {Date|null} The moment, or null for none or a value that is no date.
 * @spec openspec/specs/publications/spec.md
 */
export function readDate(value) {
	if (!value) return null
	const d = new Date(value)
	return isNaN(d.getTime()) ? null : d
}

/** The publication and depublication date properties, under their English and their Dutch names. */
const DATE_PROPERTIES = [
	'publicationDate',
	'publicatiedatum',
	'depublicationDate',
	'depublicatiedatum',
]

/**
 * An object to store with an emptied publication or depublication date as null. A cleared date input gives '', which the table reads as no date (Concept) but OpenRegister stores as a value, so the Status filter's Concept (`isnull`) would not find it.
 *
 * @param {object} data The object to store.
 * @return {object} The object, a copy when a date was emptied.
 * @spec openspec/specs/publications/spec.md
 */
export function withEmptyDatesAsNull(data) {
	if (!data || typeof data !== 'object') {
		return data
	}
	const emptied = DATE_PROPERTIES.filter((key) => data[key] === '')
	if (emptied.length === 0) {
		return data
	}
	return {
		...data,
		...Object.fromEntries(emptied.map((key) => [key, null])),
	}
}

/**
 * Returns 'concept', 'scheduled', 'published', 'depublished' or 'invalid'.
 *
 * @param {object} obj Publication object
 * @return {string} The status.
 * @spec openspec/specs/publications/spec.md
 */
export function getPublicationStatus(obj) {
	const now = new Date()
	const pub = readDate(obj?.publicationDate ?? obj?.publicatiedatum)
	const depub = readDate(obj?.depublicationDate ?? obj?.depublicatiedatum)
	if (depub && depub <= now) return 'depublished'
	if (!pub) return 'concept'
	if (pub <= now) return 'published'
	if (depub && depub <= pub) return 'invalid'
	return 'scheduled'
}

/**
 * @param obj
 * @spec openspec/specs/publications/spec.md
 */
export function isPublished(obj) {
	return getPublicationStatus(obj) === 'published'
}

/**
 * @param obj
 * @spec openspec/specs/publications/spec.md
 */
export function isDepublished(obj) {
	return getPublicationStatus(obj) === 'depublished'
}

/**
 * @param obj
 * @spec openspec/specs/publications/spec.md
 */
export function isConcept(obj) {
	return getPublicationStatus(obj) === 'concept'
}

/**
 * @param {object} obj Publication object
 * @return {boolean} True when it goes live on a coming publication date.
 * @spec openspec/specs/publications/spec.md
 */
export function isScheduled(obj) {
	return getPublicationStatus(obj) === 'scheduled'
}

/**
 * Whether the publication window closes on or before it opens while both dates lie ahead, so the publication never goes live. Once the depublication date has passed the publication is depublished instead.
 *
 * @param {object} obj Publication object
 * @return {boolean} True for an invalid window.
 * @spec openspec/specs/publications/spec.md
 */
export function hasInvalidWindow(obj) {
	return getPublicationStatus(obj) === 'invalid'
}

/**
 * The OpenRegister count filters the dashboard derives the statuses from.
 *
 * Each status is a difference of these counts:
 *   depublished = withdrawn
 *   published   = live − ended
 *   concept     = undated − undatedWithdrawn
 *   scheduled   = upcoming − upcomingWithdrawn − invalid windows
 *
 * @param {string} nowIso The moment to measure at, as an ISO 8601 string.
 * @param {{publication?: ?string, depublication?: ?string}} [fields] The schema's date properties (`schemaDateFields`); `publicationDate` and `depublicationDate` where not given.
 * @return {Object<string, Object>} Count name → field → operator → value.
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */
export function statusCountFilters(nowIso, fields = {}) {
	const pub = fields.publication || 'publicationDate'
	const depub = fields.depublication || 'depublicationDate'
	const passed = { lte: nowIso }
	const absent = { isnull: 'true' }
	const ahead = { gt: nowIso }
	return {
		total: {},
		live: { [pub]: passed },
		ended: { [pub]: passed, [depub]: passed },
		withdrawn: { [depub]: passed },
		undated: { [pub]: absent },
		undatedWithdrawn: { [pub]: absent, [depub]: passed },
		upcoming: { [pub]: ahead },
		upcomingWithdrawn: { [pub]: ahead, [depub]: passed },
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
 * Whether the counts cannot be split into statuses: a count is missing, or a part is larger than the whole it is part of.
 *
 * @param {Object<string, ?number>} counts The counts of `statusCountFilters`, plus `invalid`.
 * @return {boolean} True when the counts must be refused.
 */
function countsContradict(counts) {
	const {
		live,
		ended,
		withdrawn,
		undated,
		undatedWithdrawn,
		upcoming,
		upcomingWithdrawn,
		invalid,
	} = counts
	const missing =
		!Object.keys(statusCountFilters('')).every((name) => isCount(counts[name]))
		|| (invalid !== null && !isCount(invalid))
	return (
		missing
		|| ended > live
		|| undatedWithdrawn > undated
		|| upcomingWithdrawn > upcoming
		|| ended + undatedWithdrawn + upcomingWithdrawn > withdrawn
		|| invalid > upcoming - upcomingWithdrawn
	)
}

/**
 * The publications per status, from the counts of `statusCountFilters` and the number of invalid windows (null when that could not be read, which leaves `scheduled` and `invalid` null).
 *
 * A date the filters cannot place, such as an empty string, is in none of the counts, so the statuses then do not add up to the total and are refused.
 *
 * @param {Object<string, ?number>} counts The counts, plus `invalid`.
 * @return {{total: number, concept: number, scheduled: ?number, published: number, depublished: number, invalid: ?number}|null} The totals, or null when the counts are missing or contradict each other.
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */
export function deriveStatusCounts(counts) {
	if (countsContradict(counts)) {
		return null
	}
	const {
		total,
		live,
		ended,
		withdrawn,
		undated,
		undatedWithdrawn,
		upcoming,
		upcomingWithdrawn,
		invalid,
	} = counts
	const published = live - ended
	const concept = undated - undatedWithdrawn
	const notYetLive = upcoming - upcomingWithdrawn
	if (concept + notYetLive + published + withdrawn !== total) {
		return null
	}
	const scheduled = invalid === null ? null : notYetLive - invalid
	return { total, concept, scheduled, published, depublished: withdrawn, invalid }
}
