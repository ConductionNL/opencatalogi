/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Whether search can read each attachment of a publication: the Text column
 * and the "Read again" action of its file list (scanned-attachments-become-searchable,
 * REQ-SOCR-004). The reading job and its states are the backend's; this module
 * only reads them, names them, and asks for a new reading.
 */

import { getRequestToken } from '@nextcloud/auth'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

/**
 * The label of each reading state, in the order of design D4.
 *
 * @return {Record<string, string>} The labels by state
 */
function stateLabels() {
	return {
		typed: t('opencatalogi', 'Typed text'),
		ocr: t('opencatalogi', 'Read by OCR'),
		waiting: t('opencatalogi', 'Reading'),
		none: t('opencatalogi', 'No text found'),
		unavailable: t('opencatalogi', 'No text: OCR is not installed'),
		failed: t('opencatalogi', 'Failed'),
	}
}

/**
 * The Text column's label for one reading, or an empty string when the
 * attachment has not been read (not published yet) or the state is unknown.
 *
 * @param {{state?: string}|undefined|null} reading - The reading state
 * @return {string} The label
 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-the-file-list-shows-whether-search-can-read-each-attachment-req-socr-004
 */
export function readingLabel(reading) {
	return stateLabels()[reading?.state] ?? ''
}

/**
 * The tooltip of a reading: its reason, shown for a failed reading and for any
 * reading whose label alone does not say why.
 *
 * @param {{state?: string, reason?: string}|undefined|null} reading - The reading state
 * @return {string} The reason, or an empty string
 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-the-file-list-shows-whether-search-can-read-each-attachment-req-socr-004
 */
export function readingReason(reading) {
	const reason = typeof reading?.reason === 'string' ? reading.reason : ''
	return reason !== '' && reason !== readingLabel(reading) ? reason : ''
}

/**
 * Read a publication's reading states, keyed by file id. A failed read answers
 * no states and no Read again, so the column stays empty rather than wrong.
 *
 * @param {string} publicationId - The publication's uuid
 * @param {typeof fetch} [fetchFn] - The fetch to use
 * @return {Promise<{readings: Record<string, object>, canReadAgain: boolean}>} The states
 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-the-file-list-shows-whether-search-can-read-each-attachment-req-socr-004
 */
export async function fetchAttachmentReadings(
	publicationId,
	fetchFn = (...args) => fetch(...args),
) {
	if (!publicationId) {
		return noReadings()
	}
	try {
		const response = await fetchReadings(publicationId, fetchFn)
		return response.ok ? await readingsAnswer(response) : noReadings()
	} catch {
		return noReadings()
	}
}

/**
 * The answer when nothing could be read.
 *
 * @return {{readings: Record<string, object>, canReadAgain: boolean}} No readings
 */
function noReadings() {
	return { readings: {}, canReadAgain: false }
}

/**
 * The readings of a successful response, by file id.
 *
 * @param {Response} response - The response
 * @return {Promise<{readings: Record<string, object>, canReadAgain: boolean}>} The states
 */
async function readingsAnswer(response) {
	const answer = await response.json()
	return {
		readings: readingsByFileId(answer?.readings),
		canReadAgain: answer?.canReadAgain === true,
	}
}

/**
 * Ask for the readings of a publication's attachments.
 *
 * @param {string} publicationId - The publication's uuid
 * @param {typeof fetch} fetchFn - The fetch to use
 * @return {Promise<Response>} The response
 */
function fetchReadings(publicationId, fetchFn) {
	return fetchFn(
		generateUrl(
			'/apps/opencatalogi/api/publications/{id}/attachment-readings',
			{ id: publicationId },
		),
		// The route checks the session's request token on a read too; without it
		// the answer is 412 and the Text column stays empty (live, 25 Nov 2026).
		{
			headers: {
				Accept: 'application/json',
				requesttoken: getRequestToken() ?? '',
			},
		},
	)
}

/**
 * Index the readings the server sent by their file id, skipping rows without one.
 *
 * @param {unknown} list - The `readings` of the answer, when it is a list
 * @return {Object<string, object>} The readings, keyed by file id
 */
function readingsByFileId(list) {
	const readings = {}
	for (const reading of Array.isArray(list) ? list : []) {
		if (reading && reading.fileId !== undefined) {
			readings[String(reading.fileId)] = reading
		}
	}
	return readings
}

/**
 * Ask for a new reading of one attachment.
 *
 * @param {string} publicationId - The publication's uuid
 * @param {string|number} fileId - The Nextcloud file id
 * @param {string} requestToken - The CSRF token
 * @param {typeof fetch} [fetchFn] - The fetch to use
 * @return {Promise<{ok: boolean, message: string}>} Whether it was queued, and the server's message when not
 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-the-file-list-shows-whether-search-can-read-each-attachment-req-socr-004
 */
export async function requestReadAgain(
	publicationId,
	fileId,
	requestToken,
	fetchFn = (...args) => fetch(...args),
) {
	const failed = readAgainFailedMessage()
	try {
		const url = readAgainUrl(publicationId, fileId)
		const response = await fetchFn(url, postOptions(requestToken))
		return await readAgainResult(response, failed)
	} catch {
		return { ok: false, message: failed }
	}
}

/**
 * The message when an attachment could not be queued for reading and the server gave no reason.
 *
 * @return {string} The message
 */
function readAgainFailedMessage() {
	return t('opencatalogi', 'The attachment could not be queued for reading.')
}

/**
 * The fetch options of a read-again request.
 *
 * @param {string} requestToken - The CSRF token
 * @return {object} The options
 */
function postOptions(requestToken) {
	return {
		method: 'POST',
		headers: { Accept: 'application/json', requesttoken: requestToken },
	}
}

/**
 * What a read-again response means: queued, or the server's reason it was not.
 *
 * @param {Response} response - The response
 * @param {string} failed - The message when the server gave no reason
 * @return {Promise<{ok: boolean, message: string}>} Whether it was queued, and why not
 */
async function readAgainResult(response, failed) {
	if (response.ok) {
		return { ok: true, message: '' }
	}
	const answer = await response.json().catch(() => ({}))
	return { ok: false, message: refusalMessage(answer, failed) }
}

/**
 * The route that asks for a new reading of one attachment.
 *
 * @param {string} publicationId - The publication's uuid
 * @param {string|number} fileId - The Nextcloud file id
 * @return {string} The URL
 */
function readAgainUrl(publicationId, fileId) {
	return generateUrl(
		'/apps/opencatalogi/api/publications/{id}/attachment-readings/{fileId}/read-again',
		{ id: publicationId, fileId },
	)
}

/**
 * The server's reason for a refused reading, or the general one when it gave none.
 *
 * @param {object} answer - The decoded refusal
 * @param {string} failed - The general reason
 * @return {string} The reason
 */
function refusalMessage(answer, failed) {
	return typeof answer?.message === 'string' && answer.message !== ''
		? answer.message
		: failed
}
