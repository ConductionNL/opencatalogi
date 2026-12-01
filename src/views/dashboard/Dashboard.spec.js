/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Publication views and Popular Search Terms widgets are hidden from the dashboard (#3221): no definition, no layout entry and no fetch.
 *
 * @spec openspec/specs/publication-usage-analytics/spec.md#requirement-dashboard-usage-card-shows-publication-views-and-downloads-ana-009
 */

import Dashboard from './Dashboard.vue'

jest.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) => fallback,
}))

jest.mock('../../services/usageStats.js', () => ({
	countingStartNote: () => null,
	fetchInstanceSeries: async () => [],
}))

jest.mock('../../store/store.js', () => ({
	navigationStore: {},
	objectStore: {
		getCollection: () => ({ results: [] }),
		fetchCollection: jest.fn(async () => {}),
	},
}))

// Nextcloud provides `t` globally; here it returns the source text.
global.t = (app, text) => text

const HIDDEN = ['usage', 'popular-searches']

describe('Dashboard hides the usage and search widgets', () => {
	it('defines neither widget', () => {
		const ids = Dashboard.computed.widgetDefs.call({}).map((def) => def.id)
		expect(ids).toEqual(
			expect.arrayContaining(['activity', 'concept-publications']),
		)
		expect(ids).toEqual(expect.not.arrayContaining(HIDDEN))
	})

	it('lays out neither widget and moves the status lists into the freed row', () => {
		const layout = Dashboard.data.call({}).dashboardLayout
		expect(layout.map((item) => item.widgetId)).toEqual(
			expect.not.arrayContaining(HIDDEN),
		)
		const lists = layout.filter((item) =>
			/^(concept|scheduled|published|depublished)-publications$/.test(
				item.widgetId,
			),
		)
		expect(lists.map((item) => [item.widgetId, item.gridX, item.gridY])).toEqual(
			[
				['concept-publications', 0, 11],
				['scheduled-publications', 3, 11],
				['published-publications', 6, 11],
				['depublished-publications', 9, 11],
			],
		)
	})

	it("fetches neither widget's data", async () => {
		const vm = {
			fetchPublicationAggregations: jest.fn(async () => {}),
			fetchAllPublications: jest.fn(async () => {}),
			fetchActivityChart: jest.fn(async () => {}),
			fetchUsageChart: jest.fn(async () => {}),
			fetchPopularSearchTerms: jest.fn(async () => {}),
		}
		await Dashboard.methods.loadDashboardData.call(vm)
		expect(vm.fetchActivityChart).toHaveBeenCalled()
		expect(vm.fetchUsageChart).not.toHaveBeenCalled()
		expect(vm.fetchPopularSearchTerms).not.toHaveBeenCalled()
	})
})
