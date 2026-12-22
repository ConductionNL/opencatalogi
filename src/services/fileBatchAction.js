/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Publishing and depublishing one file of an object.
 *
 * OpenRegister retired its per-file `…/files/{fileId}/publish` and `…/depublish` endpoints; a file is published or
 * depublished through the object's file batch endpoint instead. This sends that batch with the one file only.
 */

import { generateUrl } from '@nextcloud/router'

/**
 * Publish or depublish one file of an object.
 *
 * The batch endpoint answers 207 when a file failed, which `fetch` counts as ok, so the file's own result decides.
 *
 * @param {object} target The file and the object it belongs to.
 * @param {string|number} target.registerId The object's register id.
 * @param {string|number} target.schemaId The object's schema id.
 * @param {string} target.objectId The object's id.
 * @param {string|number} target.fileId The file's id.
 * @param {'publish'|'depublish'} action What to do with the file.
 * @return {Promise<void>} Resolves once the file is published or depublished.
 * @throws {Error} When the request or the file's action fails.
 *
 * @spec openspec/specs/generic-object-modals/spec.md
 */
export async function runSingleFileAction(
	{ registerId, schemaId, objectId, fileId },
	action,
) {
	const endpoint = generateUrl(
		'/apps/openregister/api/objects/{registerId}/{schemaId}/{objectId}/files/batch',
		{ registerId, schemaId, objectId },
	)
	const response = await fetch(endpoint, {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify({ action, fileIds: [Number(fileId)] }),
	})
	if (!response.ok) {
		throw new Error(
			`Failed to ${action} file ${fileId}: ${response.status} ${response.statusText}`,
		)
	}

	const data = await response.json().catch(() => null)
	const result = (data?.results || []).find(
		(entry) => String(entry.fileId) === String(fileId),
	)
	if (!result || result.success !== true) {
		throw new Error(
			`Failed to ${action} file ${fileId}: ${result?.error || 'no result for the file'}`,
		)
	}
}
