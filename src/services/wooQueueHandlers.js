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

/**
 * The handlers, bound to the app's router.
 *
 * @param {object} deps The dependencies.
 * @param {(location: object) => unknown} deps.push Pushes a vue-router location.
 * @param {() => object} deps.currentParams Returns the current route's params.
 * @return {{openWooRedaction: (scope: {item: object}) => boolean}} The handlers by registry name.
 */
export function createWooQueueHandlers({ push, currentParams }) {
	return {
		/**
		 * Open the redaction page of one document of the batch in the address.
		 *
		 * @param {{item: object}} scope The row the action was chosen on.
		 * @return {boolean} Whether it navigated: not without a batch id or a document id.
		 * @spec openspec/changes/archive/2026-11-29-woo-document-assessment-screen/specs/woo-transparency/spec.md#requirement-a-partly-public-document-has-a-redaction-page-req-wda-003
		 */
		openWooRedaction({ item }) {
			const batchId = (currentParams() || {}).id
			const docId = item && item.id
			if (!batchId || !docId) {
				return false
			}
			push({ name: 'WooRedaction', params: { id: String(batchId), docId: String(docId) } })
			return true
		},
	}
}
