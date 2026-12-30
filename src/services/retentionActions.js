/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
import { filenameFrom } from './annualReport.js'

/**
 * The slug of the retention report template opencatalogi ships.
 */
export const RETENTION_TEMPLATE = 'retention'

/**
 * The lower date bound of the report: the old report listed every publication date.
 */
export const EARLIEST_PUBLICATION = '1900-01-01'

/**
 * Named handlers for the Retention review page.
 *
 * CnIndexPage calls a row action with `{ actionId, item }`, a bulk action with
 * `{ actionId, selectedIds, count }` and a header action with `{ actionId }`.
 * The action id is the retention decision: `extend`, `depublish` or `archive`.
 *
 * @param {object} deps The stores and helpers the handlers drive.
 * @param {object} deps.navigationStore The app's navigation store.
 * @param {(path: string) => string} deps.generateUrl Builds an app URL.
 * @param {{post: (url: string, body: object, config: object) => Promise<{data: Blob, headers: object}>}} deps.axios The HTTP client.
 * @param {(blob: Blob, filename: string) => void} deps.save Saves a file as a download.
 * @param {() => Date} [deps.now] Today.
 * @return {object} Handlers keyed by the name the manifest uses.
 *
 * @spec openspec/specs/retention-review-queue/spec.md#requirement-a-retention-decision-is-taken-on-one-or-more-publications-with-a-note-rrq-001
 */
export function createRetentionActionHandlers({
	navigationStore,
	generateUrl,
	axios,
	save,
	now = () => new Date(),
}) {
	return {
		/**
		 * Open the decision dialog on the clicked row or on the selection.
		 *
		 * @param {{actionId: string, item?: object, selectedIds?: Array<string>}} payload The action payload.
		 * @return {void}
		 *
		 * @spec openspec/specs/retention-review-queue/spec.md#requirement-a-retention-decision-is-taken-on-one-or-more-publications-with-a-note-rrq-001
		 */
		openRetentionDecision({ actionId, item, selectedIds = [] }) {
			navigationStore.setDialog('retentionDecision', {
				decision: actionId,
				ids: item ? [String(item.id)] : selectedIds.map(String),
				publications: item ? [item] : [],
			})
		},

		/**
		 * Download the retention report: OpenRegister's report engine renders the
		 * `retention` template as csv, over every publication date up to today.
		 *
		 * @return {Promise<string>} The file name.
		 *
		 * @spec openspec/changes/retention-report-template/specs/publication-retention-lifecycle/spec.md
		 */
		async downloadRetentionReport() {
			const response = await axios.post(
				generateUrl('/apps/openregister/api/reports/generate'),
				{
					templateId: RETENTION_TEMPLATE,
					from: EARLIEST_PUBLICATION,
					to: now().toISOString().slice(0, 10),
					format: 'csv',
				},
				{ responseType: 'blob' },
			)
			const filename =
				filenameFrom(response.headers?.['content-disposition'])
				|| 'retention-report.csv'
			save(response.data, filename)
			return filename
		},
	}
}
