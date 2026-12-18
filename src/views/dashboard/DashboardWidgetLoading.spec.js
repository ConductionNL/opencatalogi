/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Dashboard grid shows at once; each widget shows its own loading state
 * until the read behind it has answered, whether that read succeeds or fails.
 *
 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
 */

import Dashboard from './Dashboard.vue'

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
		fetchCollection: jest.fn(async () => {}),
		availableRegisters: [],
	},
}))

global.t = (app, text) => text

/**
 * A Dashboard instance with its data and the given reads.
 *
 * @param {object} reads The read methods, each resolving or rejecting.
 * @return {object} The instance.
 */
function dashboard(reads) {
	const vm = { ...Dashboard.data.call({}), ...reads }
	vm.loadDashboardData = Dashboard.methods.loadDashboardData.bind(vm)
	return vm
}

describe('Dashboard widget loading', () => {
	it('starts with every widget loading and the grid itself not gated', () => {
		const vm = dashboard({})

		expect(Object.values(vm.loaded).every((value) => value === false)).toBe(true)
	})

	it('marks each read loaded once it answers, also when it fails', async () => {
		jest.spyOn(console, 'error').mockImplementation(() => {})
		const vm = dashboard({
			fetchPublicationAggregations: jest.fn(async () => {}),
			fetchStatusLists: jest.fn(async () => {}),
			fetchActivityChart: jest.fn(async () => {
				throw new Error('down')
			}),
			fetchUsageChart: jest.fn(async () => {}),
			fetchPopularSearchTerms: jest.fn(async () => {}),
			fetchCategoryCounts: jest.fn(async () => {}),
		})

		await vm.loadDashboardData()

		expect(vm.loaded).toEqual({
			catalogs: true,
			publications: true,
			activity: true,
			usage: false,
			searches: false,
			categories: true,
		})
		console.error.mockRestore()
	})

	it('does not fetch the usage and search data while those widgets are hidden', async () => {
		const vm = dashboard({
			fetchPublicationAggregations: jest.fn(async () => {}),
			fetchAllPublications: jest.fn(async () => {}),
			fetchActivityChart: jest.fn(async () => {}),
			fetchUsageChart: jest.fn(async () => {}),
			fetchPopularSearchTerms: jest.fn(async () => {}),
			fetchCategoryCounts: jest.fn(async () => {}),
		})

		await vm.loadDashboardData()

		expect(vm.fetchUsageChart).not.toHaveBeenCalled()
		expect(vm.fetchPopularSearchTerms).not.toHaveBeenCalled()
	})

	it('shows the publication counts once the uncapped counts or the publication page have answered', () => {
		const ready = (state) =>
			Dashboard.computed.countsReady.call({
				statusCounts: null,
				loaded: { publications: false },
				...state,
			})

		expect(ready({})).toBe(false)
		expect(ready({ statusCounts: { total: 3 } })).toBe(true)
		expect(ready({ loaded: { publications: true } })).toBe(true)
	})
})
