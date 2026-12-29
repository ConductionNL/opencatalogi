/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The settings lines for the Woo requests handed to dossiq
 * (woo-request-intake-hands-over-to-dossiq, REQ-WHD-003 and REQ-WHD-005):
 * whether dossiq is there to take them, and what the hand-over left.
 */

/**
 * Where an administrator installs dossiq.
 */
export const DOSSIQ_APP_STORE_URL = 'https://apps.nextcloud.com/apps/dossiq'

/**
 * Whether the settings must say that dossiq, which handles the Woo requests, is not installed.
 *
 * @param {object|null} state The hand-over state from the server.
 * @return {boolean} True when dossiq is missing.
 * @spec openspec/changes/archive/2026-12-07-woo-request-intake-hands-over-to-dossiq/specs/woo-request-intake/spec.md#requirement-without-dossiq-opencatalogi-takes-no-woo-requests-req-whd-005
 */
export function dossiqMissing(state) {
	return !!state && state.dossiqInstalled === false
}

/**
 * The sentences about the hand-over: how many requests are not moved yet,
 * how many dossiq could not move, when that was counted, and whether the
 * stored requests are read-only.
 *
 * @param {{unmigrated: ?number, failed: ?number, checkedAt: string, readOnly: boolean, dossiqInstalled: boolean}|null} state The hand-over state, null when it could not be read.
 * @param {function(string, string, object=): string} t The translate function.
 * @param {function(string): string} formatDate Formats the moment.
 * @return {Array<string>} The sentences, in reading order.
 * @spec openspec/changes/archive/2026-12-07-woo-request-intake-hands-over-to-dossiq/specs/woo-request-intake/spec.md#requirement-every-stored-request-is-migrated-with-its-term-and-opencatalogis-timer-is-stopped-after-req-whd-003
 */
export function wooRequestHandoverLines(state, t, formatDate) {
	if (!state || state.dossiqInstalled === false) {
		return []
	}
	if (state.unmigrated === null || state.unmigrated === undefined) {
		return [notHandedOverLine(t)]
	}

	return [
		...countLines(state, t),
		...checkedLines(state, { t, formatDate }),
		...readOnlyLines(state, t),
	]
}

/**
 * The sentence for a hand-over that has not started counting.
 *
 * @param {function(string, string, object=): string} t The translate function.
 * @return {string} The sentence.
 */
function notHandedOverLine(t) {
	return t(
		'opencatalogi',
		'The Woo requests stored here have not been handed to dossiq yet.',
	)
}

/**
 * The two count sentences: not yet moved, and could not be moved.
 *
 * @param {{unmigrated: number, failed: ?number}} state The hand-over state.
 * @param {function(string, string, object=): string} t The translate function.
 * @return {Array<string>} The sentences.
 */
function countLines(state, t) {
	return [
		t('opencatalogi', 'Woo requests not yet moved to dossiq: {count}', {
			count: state.unmigrated,
		}),
		t('opencatalogi', 'Of those, dossiq could not move: {count}', {
			count: state.failed ?? 0,
		}),
	]
}

/**
 * The sentence naming when the counts were taken; none without a moment.
 *
 * @param {{checkedAt: string}} state The hand-over state.
 * @param {{t: function(string, string, object=): string, formatDate: function(string): string}} format The translate function and the moment formatter.
 * @return {Array<string>} The sentence, or none.
 */
function checkedLines(state, { t, formatDate }) {
	if (!state.checkedAt) {
		return []
	}

	return [
		t('opencatalogi', 'Counted on {date}', {
			date: formatDate(state.checkedAt),
		}),
	]
}

/**
 * The sentence saying the stored requests are read-only; none while they are not.
 *
 * @param {{readOnly: boolean}} state The hand-over state.
 * @param {function(string, string, object=): string} t The translate function.
 * @return {Array<string>} The sentence, or none.
 */
function readOnlyLines(state, t) {
	if (state.readOnly !== true) {
		return []
	}

	return [
		t(
			'opencatalogi',
			'Every Woo request has moved to dossiq; the requests stored here are read-only.',
		),
	]
}
