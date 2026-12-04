/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The per-catalog counts start once the catalogs and the settings are in,
 * without waiting for the Dashboard's other reads.
 *
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */

import Dashboard from './Dashboard.vue'
import { objectStore } from '../../store/store.js'

jest.mock('@conduction/nextcloud-vue', () => ({
	...jest.requireActual('@conduction/nextcloud-vue'),
	buildHeaders: () => ({}),
	registerIcons: () => {},
}))
jest.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) => fallback,
}))
jest.mock('../../services/publicationStatusCounts.js', () => ({
	fetchPublicationStatusCounts: jest.fn(),
	fetchPairCounts: jest.fn(),
	catalogPairs: () => [],
}))
jest.mock('../../services/usageStats.js', () => ({
	countingStartNote: () => null,
	fetchInstanceSeries: async () => [],
}))
jest.mock('../../store/store.js', () => ({
	navigationStore: {},
	objectStore: {
		settings: null,
		fetchCollection: jest.fn(async () => {}),
		fetchSettings: jest.fn(async () => {}),
		availableRegisters: [],
	},
}))

global.t = (app, text) => text

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

/**
 * A Dashboard instance with its data and the given reads.
 *
 * @param {object} reads The read methods.
 * @return {object} The instance.
 */
function dashboard(reads) {
	const vm = { ...Dashboard.data.call({}), ...reads }
	vm.loadDashboardData = Dashboard.methods.loadDashboardData.bind(vm)
	return vm
}

describe('Dashboard category counts', () => {
	beforeEach(() => {
		objectStore.settings = null
		objectStore.fetchCollection.mockClear()
		objectStore.fetchSettings.mockClear()
	})

	it('starts the counts while a slower read is still out', async () => {
		let releasePublications
		const vm = dashboard({
			fetchPublicationAggregations: jest.fn(async () => {}),
			fetchAllPublications: jest.fn(
				() =>
					new Promise((resolve) => {
						releasePublications = resolve
					}),
			),
			fetchActivityChart: jest.fn(async () => {}),
			fetchUsageChart: jest.fn(async () => {}),
			fetchPopularSearchTerms: jest.fn(async () => {}),
			fetchCategoryCounts: jest.fn(async () => {}),
		})

		const load = vm.loadDashboardData()
		await flush()

		expect(objectStore.fetchSettings).toHaveBeenCalledTimes(1)
		expect(vm.fetchCategoryCounts).toHaveBeenCalledTimes(1)
		expect(vm.globalLoading).toBe(true)

		releasePublications()
		await load
		expect(vm.loaded.categories).toBe(true)
		expect(vm.globalLoading).toBe(false)
	})

	it('still counts when the catalog read fails, with the settings already loaded', async () => {
		objectStore.settings = {}
		objectStore.fetchCollection.mockRejectedValueOnce(new Error('down'))
		const vm = dashboard({
			fetchPublicationAggregations: jest.fn(async () => {}),
			fetchAllPublications: jest.fn(async () => {}),
			fetchActivityChart: jest.fn(async () => {}),
			fetchUsageChart: jest.fn(async () => {}),
			fetchPopularSearchTerms: jest.fn(async () => {}),
			fetchCategoryCounts: jest.fn(async () => {}),
		})

		await vm.loadDashboardData()

		expect(objectStore.fetchSettings).not.toHaveBeenCalled()
		expect(vm.fetchCategoryCounts).toHaveBeenCalledTimes(1)
		expect(vm.loaded.catalogs).toBe(true)
		expect(vm.loaded.categories).toBe(true)
	})
})
