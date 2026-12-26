/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The lines a harvest feed card shows about its last run, and the refusal of
 * a Run now.
 */
import { translate as t } from '@nextcloud/l10n'

/** OpenRegister's reason for a run that found the source's lock held. */
export const ALREADY_RUNNING = 'already-running'

/**
 * The run's status in words.
 *
 * @param {string|null|undefined} status The run or summary status.
 * @return {string} The translated status.
 */
function statusLabel(status) {
	const labels = {
		completed: t('opencatalogi', 'finished'),
		success: t('opencatalogi', 'finished'),
		partial: t('opencatalogi', 'partly finished'),
		failed: t('opencatalogi', 'failed'),
		error: t('opencatalogi', 'failed'),
		stopped: t('opencatalogi', 'stopped'),
		running: t('opencatalogi', 'still running'),
		queued: t('opencatalogi', 'waiting to start'),
		suspended: t('opencatalogi', 'waiting to start'),
	}
	return labels[status] ?? (status ? String(status) : t('opencatalogi', 'unknown'))
}

/** The counters of a harvest summary that add up to what was found. */
const SUMMARY_COUNTERS = [
	'created',
	'updated',
	'unchanged',
	'conflicts',
	'shadowed',
	'rejected',
	'errors',
]

/**
 * The number of datasets the run found, from OpenRegister's run summary.
 *
 * @param {object|null} summary The run summary.
 * @return {number|null} The count, or null when the run reported none.
 */
function foundIn(summary) {
	if (!summary || typeof summary !== 'object') {
		return null
	}
	if (Number.isFinite(summary.gathered)) {
		return summary.gathered
	}
	if (!SUMMARY_COUNTERS.some((key) => Number.isFinite(summary[key]))) {
		return null
	}
	return SUMMARY_COUNTERS.reduce(
		(sum, key) => sum + (Number.isFinite(summary[key]) ? summary[key] : 0),
		0,
	)
}

/**
 * When the last run was: the run's last change, else the source's last sync.
 *
 * @param {object} feed The feed.
 * @param {object|null} latestRun The latest run.
 * @return {string|null} The moment, or null when nothing ran.
 */
function lastRunAt(feed, latestRun) {
	return latestRun?.updated || latestRun?.created || feed?.lastSyncDate || null
}

/**
 * Whether OpenRegister skipped the run because another run held the source.
 *
 * @param {object|null} latestRun The latest run.
 * @return {boolean} True when the run was skipped.
 */
function skippedAsRunning(latestRun) {
	return (
		latestRun?.error === ALREADY_RUNNING
		|| latestRun?.summary?.reason === ALREADY_RUNNING
	)
}

/**
 * The Last run line of a feed card: when the last run was, how it ended and
 * how many datasets it found, or Never run. A run OpenRegister skipped
 * because another run held the source says so.
 *
 * @param {object} feed The feed, as OpenRegister serialises its source.
 * @param {object|null} latestRun The latest run of the feed's flow, from the feed status.
 * @return {string} The translated line.
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
 */
export function feedLastRunLabel(feed, latestRun) {
	const at = lastRunAt(feed, latestRun)
	if (!at && !latestRun) {
		return t('opencatalogi', 'Never run')
	}
	const when = runMoment(at)
	if (skippedAsRunning(latestRun)) {
		return t(
			'opencatalogi',
			'Last run {when}: skipped, because another run of this feed was still going.',
			{ when },
		)
	}

	return lastRunOutcomeLine({ feed, latestRun }, when)
}

/**
 * The moment of a run in the reader's locale, or a words-only fallback.
 *
 * @param {string|number|null|undefined} at When the run was.
 * @return {string} The translated moment.
 */
function runMoment(at) {
	return at
		? new Date(at).toLocaleString()
		: t('opencatalogi', 'at an unknown time')
}

/**
 * The Last run line of a run that was not skipped: its status and, when
 * the run found any, how many datasets.
 *
 * @param {{feed: object, latestRun: object|null}} run The feed and the latest run of the feed's flow.
 * @param {string} when The translated moment of the run.
 * @return {string} The translated line.
 */
function lastRunOutcomeLine({ feed, latestRun }, when) {
	const status = statusLabel(
		latestRun?.summary?.status ?? latestRun?.status ?? feed?.lastSyncStatus,
	)
	const count = foundIn(latestRun?.summary ?? null)
	if (count === null) {
		return t('opencatalogi', 'Last run {when}: {status}.', { when, status })
	}

	return t('opencatalogi', 'Last run {when}: {status}. Datasets found: {count}.', {
		when,
		status,
		count,
	})
}

/**
 * What a refused Run now says: the `already-running` reason in words, else
 * OpenRegister's own message.
 *
 * @param {object|null|undefined} body The refusal's response body.
 * @return {string} The translated refusal.
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
 */
export function runRefusal(body) {
	const message = String(body?.message ?? body?.reason ?? '')
	if (message.includes(ALREADY_RUNNING)) {
		return t(
			'opencatalogi',
			'This feed is already running. Wait for that run to end.',
		)
	}
	return (
		message
		|| body?.error
		|| t('opencatalogi', 'The run could not be started. Try again.')
	)
}
