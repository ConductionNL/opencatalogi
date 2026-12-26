/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * What the harvest feed page shows, read from OpenRegister's sync records
 * and flow runs: the records counted per status, one row per run with its
 * summary, and the errors per run for the trend.
 */

/** The summary counters a run row shows, in order. */
export const RUN_COUNTERS = [
	'created',
	'updated',
	'unchanged',
	'conflicts',
	'rejected',
	'tombstoned',
	'errors',
]

/** How many runs the error trend covers. */
export const TREND_RUNS = 20

/**
 * A number, or zero.
 *
 * @param {number|string|null|undefined} value The value.
 * @return {number} The number.
 */
function count(value) {
	const number = Number(value)
	return Number.isFinite(number) ? number : 0
}

/**
 * The sync records counted per status, and how many are tombstoned.
 *
 * @param {Array<object>} records OpenRegister's sync records of the source.
 * @return {{byStatus: Array<{status: string, count: number}>, tombstoned: number, total: number}} The counts.
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */
export function recordCounts(records) {
	const list = Array.isArray(records) ? records : []
	const byStatus = new Map()
	let tombstoned = 0
	for (const record of list) {
		const status = String(record?.status || 'unknown')
		byStatus.set(status, (byStatus.get(status) ?? 0) + 1)
		if (record?.tombstoned === true) {
			tombstoned++
		}
	}
	return { byStatus: sortedStatusCounts(byStatus), tombstoned, total: list.length }
}

/**
 * The status counts as a list, ordered by status name.
 *
 * @param {Map<string, number>} byStatus - How many records have each status
 * @return {Array<{status: string, count: number}>} The counts
 */
function sortedStatusCounts(byStatus) {
	return [...byStatus.entries()]
		.sort(([a], [b]) => a.localeCompare(b))
		.map(([status, n]) => ({ status, count: n }))
}

/**
 * The harvest summary a run emitted: its first item. OpenRegister carries a
 * run's items as `{json, binary, pairedItem}`, so the summary is the item's
 * `json` when it has one.
 *
 * @param {object} run The flow run.
 * @return {object} The summary, or an empty one.
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */
export function summaryOf(run) {
	const first = Array.isArray(run?.items) ? run.items[0] : null
	if (!first || typeof first !== 'object') {
		return {}
	}
	return first.json && typeof first.json === 'object' && !Array.isArray(first.json)
		? first.json
		: first
}

/**
 * How long a run took, in whole seconds, or null when it has no end yet.
 *
 * @param {object} run The flow run.
 * @return {number|null} The seconds.
 */
function durationOf(run) {
	const started = Date.parse(run?.created ?? '')
	const ended = Date.parse(run?.updated ?? '')
	if (Number.isNaN(started) || Number.isNaN(ended)) {
		return null
	}
	return Math.max(0, Math.round((ended - started) / 1000))
}

/**
 * The counters of one run's summary, each as a whole number.
 *
 * @param {object} summary The run's summary.
 * @return {object<string, number>} Counter name → value.
 */
function countersOf(summary) {
	return Object.fromEntries(RUN_COUNTERS.map((key) => [key, count(summary[key])]))
}

/**
 * One row of the Runs table: when, how long, status and the counters.
 *
 * @param {object} run The flow run.
 * @return {{id: string, started: string|null, seconds: number|null, status: string, counters: object, errorList: Array<{externalId: string, message: string}>}} The row.
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */
export function runRow(run) {
	const summary = summaryOf(run)
	const counters = countersOf(summary)
	return {
		id: String(run?.uuid ?? run?.id ?? ''),
		started: run?.created ?? null,
		seconds: durationOf(run),
		status: String(summary.status || run?.status || 'unknown'),
		counters,
		errorList: Array.isArray(summary.errorList)
			? summary.errorList.slice(0, 100)
			: [],
	}
}

/**
 * The errors per run over the last runs, oldest first, with each bar's share
 * of the highest count.
 *
 * @param {Array<object>} rows The run rows, newest first.
 * @return {Array<{id: string, started: string|null, errors: number, share: number}>} The trend.
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */
export function errorTrend(rows) {
	const recent = (Array.isArray(rows) ? rows : []).slice(0, TREND_RUNS).reverse()
	const highest = Math.max(0, ...recent.map((row) => row.counters.errors))
	return recent.map((row) => ({
		id: row.id,
		started: row.started,
		errors: row.counters.errors,
		share: highest === 0 ? 0 : row.counters.errors / highest,
	}))
}
