/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */

import axios from '@nextcloud/axios'
import {
	fetchFeedStatus,
	fetchFlowRuns,
	fetchSyncRecords,
	setFeedEnabled,
	sourcesUrl,
	startSync,
} from './harvestFeedApi.js'

jest.mock('@nextcloud/axios', () => ({
	__esModule: true,
	default: { get: jest.fn(), post: jest.fn(), put: jest.fn() },
}))
jest.mock('@nextcloud/router', () => ({
	generateUrl: (path, vars = {}) =>
		path.replace(/\{(\w+)\}/g, (m, key) => vars[key]),
}))

beforeEach(() => {
	axios.get.mockReset()
	axios.post.mockReset()
	axios.put.mockReset()
})

describe('harvestFeedApi', () => {
	it('links the OpenRegister sources page', () => {
		expect(sourcesUrl()).toBe('/apps/openregister/sources')
	})

	it('reads the feed status from this app', async () => {
		axios.get.mockResolvedValue({ data: { feed: { id: 4 } } })
		await expect(fetchFeedStatus(4)).resolves.toEqual({ feed: { id: 4 } })
		expect(axios.get).toHaveBeenCalledWith(
			'/apps/opencatalogi/api/harvest/feeds/4/status',
		)
	})

	it('reads the sync records, empty when the answer has none', async () => {
		axios.get.mockResolvedValueOnce({
			data: { results: [{ status: 'created' }] },
		})
		await expect(fetchSyncRecords(4)).resolves.toEqual([{ status: 'created' }])
		expect(axios.get).toHaveBeenCalledWith(
			'/apps/openregister/api/sources/4/sync-records',
		)
		axios.get.mockResolvedValueOnce({ data: {} })
		await expect(fetchSyncRecords(4)).resolves.toEqual([])
	})

	it('reads one page of flow runs, empty when the answer has none', async () => {
		axios.get.mockResolvedValueOnce({ data: { results: [{ id: 1 }] } })
		await expect(fetchFlowRuns('flow-7', 20, 40)).resolves.toEqual([{ id: 1 }])
		expect(axios.get).toHaveBeenCalledWith('/apps/openregister/api/flow-runs', {
			params: { flowId: 'flow-7', limit: 20, offset: 40 },
		})
		axios.get.mockResolvedValueOnce({ data: null })
		await expect(fetchFlowRuns('flow-7', 20, 0)).resolves.toEqual([])
	})

	it('starts a run through the sync route', async () => {
		axios.post.mockResolvedValue({})
		await startSync(4)
		expect(axios.post).toHaveBeenCalledWith(
			'/apps/openregister/api/sources/4/sync',
		)
	})

	it('switches the feed on or off', async () => {
		axios.put.mockResolvedValue({})
		await setFeedEnabled(4, false)
		expect(axios.put).toHaveBeenCalledWith(
			'/apps/opencatalogi/api/harvest/feeds/4',
			{ syncEnabled: false },
		)
	})
})
