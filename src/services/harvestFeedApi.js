/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The requests the harvest feed page makes: the feed's status from this
 * app, and its sync records, flow runs and sync route from OpenRegister.
 */

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

const FEEDS = '/apps/opencatalogi/api/harvest/feeds'

/**
 * The OpenRegister sources page, where a feed is a source.
 *
 * @return {string} The URL.
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */
export function sourcesUrl() {
	return generateUrl('/apps/openregister/sources')
}

/**
 * Read a feed's status: the feed, its flow and its latest run.
 *
 * @param {string|number} id The feed's source id.
 * @return {Promise<object>} The status document.
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */
export async function fetchFeedStatus(id) {
	const { data } = await axios.get(generateUrl(FEEDS + '/{id}/status', { id }))
	return data
}

/**
 * Read a source's sync records.
 *
 * @param {string|number} id The feed's source id.
 * @return {Promise<Array>} The records, empty when the answer has none.
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */
export async function fetchSyncRecords(id) {
	const { data } = await axios.get(
		generateUrl('/apps/openregister/api/sources/{id}/sync-records', { id }),
	)
	return Array.isArray(data?.results) ? data.results : []
}

/**
 * Read one page of a flow's runs, newest first.
 *
 * @param {string|number} flowId The flow's id.
 * @param {number} limit The page size.
 * @param {number} offset The first run to read.
 * @return {Promise<Array>} The runs, empty when the answer has none.
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */
export async function fetchFlowRuns(flowId, limit, offset) {
	const { data } = await axios.get(
		generateUrl('/apps/openregister/api/flow-runs'),
		{
			params: { flowId, limit, offset },
		},
	)
	return Array.isArray(data?.results) ? data.results : []
}

/**
 * Start a run through OpenRegister's sync route.
 *
 * @param {string|number} id The feed's source id.
 * @return {Promise<void>}
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */
export async function startSync(id) {
	await axios.post(generateUrl('/apps/openregister/api/sources/{id}/sync', { id }))
}

/**
 * Switch a feed on or off.
 *
 * @param {string|number} id The feed's source id.
 * @param {boolean} syncEnabled Whether the feed runs.
 * @return {Promise<void>}
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */
export async function setFeedEnabled(id, syncEnabled) {
	await axios.put(generateUrl(FEEDS + '/{id}', { id }), { syncEnabled })
}
