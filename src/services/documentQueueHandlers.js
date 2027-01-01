/**
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Row-action handlers of the WOO batch document queue (the board page
 * `WooBatchQueue`). An assessment carries the case reference, not the batch
 * id, so the redaction page's batch id comes from the queue's own address.
 *
 * @spec openspec/changes/declarative-pages-woo-batch-detail/specs/woo-transparency/spec.md#requirement-the-woo-batch-detail-is-manifest-configuration-wbd-mf-001
 */

import { translate as t } from '@nextcloud/l10n'

/**
 * The handlers, bound to the app's router.
 *
 * @param {object} deps The dependencies.
 * @param {(location: object) => unknown} deps.push Pushes a vue-router location.
 * @param {() => object} deps.currentParams Returns the current route's params.
 * @param {(path: string) => string} [deps.generateUrl] Turns an app path into a URL.
 * @param {(url: string) => unknown} [deps.open] Opens a URL in a new tab.
 * @param {(message: string) => unknown} [deps.notify] Tells the reader why nothing opened.
 * @spec openspec/changes/declarative-pages-woo-batch-detail/specs/woo-transparency/spec.md#requirement-the-woo-batch-detail-is-manifest-configuration-wbd-mf-001
 * @return {{openDocumentRedaction: (scope: {item: object}) => boolean, openDocumentFile: (scope: {item: object}) => boolean}} The handlers by registry name.
 */
export function createDocumentQueueHandlers({
	push,
	currentParams,
	generateUrl = (path) => path,
	open = () => null,
	notify = () => null,
}) {
	return {
		/**
		 * Open the file of a card in Files, as the old queue's Preview did. Only
		 * a numeric document reference is a file id.
		 *
		 * @param {{item: object}} scope The row the action was chosen on.
		 * @return {boolean} Whether a file was opened.
		 * @spec openspec/changes/declarative-pages-woo-batch-detail/specs/woo-transparency/spec.md#requirement-the-woo-batch-detail-is-manifest-configuration-wbd-mf-001
		 */
		openDocumentFile({ item }) {
			const reference = String((item && item.documentReference) || '')
			if (!/^\d+$/.test(reference)) {
				notify(t('opencatalogi', 'This document is not a file in Files'))
				return false
			}
			open(generateUrl(`/f/${reference}`))
			return true
		},

		/**
		 * Open the redaction page of one document of the batch in the address.
		 *
		 * @param {{item: object}} scope The row the action was chosen on.
		 * @return {boolean} Whether it navigated: not without a batch id or a document id, and only for a partly public document.
		 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-partly-public-document-has-a-redaction-page-req-wda-003
		 */
		openDocumentRedaction({ item }) {
			const batchId = (currentParams() || {}).id
			const docId = item && item.id
			if (!batchId || !docId || item.assessment !== 'deels_openbaar') {
				return false
			}
			push({ name: 'WooRedaction', params: { id: String(batchId), docId: String(docId) } })
			return true
		},
	}
}
