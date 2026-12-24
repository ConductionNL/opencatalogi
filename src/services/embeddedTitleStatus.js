/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * What the publish wrote into each published file: the outcome
 * `EmbeddedTitleWriter` stored per file name on the batch's `wooPublication`
 * (`embeddedTitles`), as the sentence the officer reads
 * (published-file-carries-its-facts REQ-PFF-002).
 *
 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/tasks.md#task-2.3
 */

import { translate as t } from '@nextcloud/l10n'

/**
 * The sentence for one outcome: written, or not written with the reason.
 *
 * @param {object|null} outcome `{status, reason?}` as the writer answered it.
 * @return {string} The sentence.
 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/tasks.md#task-2.3
 */
export function embeddedTitleLabel(outcome) {
	const status = outcomeField(outcome, 'status')
	if (status === 'written') {
		return t('opencatalogi', 'Title written into the file')
	}

	const reason = notWrittenReasons()[outcomeField(outcome, 'reason')]

	return reason ?? t('opencatalogi', 'Title not written')
}

/**
 * One field of an outcome as a string; empty when there is none.
 *
 * @param {object|null} outcome The writer's answer.
 * @param {string} field `status` or `reason`.
 * @return {string} The field, or an empty string.
 */
function outcomeField(outcome, field) {
	if (!outcome || typeof outcome !== 'object') {
		return ''
	}

	return String(outcome[field] || '')
}

/**
 * The sentence for each reason a title was not written.
 *
 * @return {object<string, string>} Reason → translated sentence.
 */
function notWrittenReasons() {
	return {
		signed: t('opencatalogi', 'Title not written: the file is signed'),
		encrypted: t('opencatalogi', 'Title not written: the file is encrypted'),
		...unreadableReasons(),
	}
}

/**
 * The sentences for a file whose content blocked the title.
 *
 * @return {object<string, string>} Reason → translated sentence.
 */
function unreadableReasons() {
	return {
		unparseable: t(
			'opencatalogi',
			'Title not written: the file could not be read',
		),
		'unsupported-type': t(
			'opencatalogi',
			'Title not written: this file type has no title',
		),
		...redactionReason(),
	}
}

/**
 * The sentence for a file whose redaction check did not pass.
 *
 * @return {object<string, string>} Reason → translated sentence.
 */
function redactionReason() {
	return {
		verifier: t(
			'opencatalogi',
			'Title not written: the redaction check did not pass',
		),
	}
}

/**
 * One row per published file, by name, with its sentence and whether the
 * title was written; empty when the publish stored no outcomes.
 *
 * @param {object|null} wooPublication The batch's `wooPublication`.
 * @return {Array<{name: string, label: string, written: boolean}>} The rows, by name.
 * @spec openspec/changes/archive/2026-11-29-published-file-carries-its-facts/tasks.md#task-2.3
 */
export function embeddedTitleRows(wooPublication) {
	const outcomes =
		wooPublication
		&& typeof wooPublication.embeddedTitles === 'object'
		&& !Array.isArray(wooPublication.embeddedTitles)
			? wooPublication.embeddedTitles
			: {}

	return Object.keys(outcomes)
		.sort((a, b) => a.localeCompare(b))
		.map((name) => ({
			name,
			label: embeddedTitleLabel(outcomes[name]),
			written: Boolean(outcomes[name]) && outcomes[name].status === 'written',
		}))
}
