/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A KPI tile opens the publications it counts: those of the `publications` catalog, filtered on the tile's status.
 *
 * @spec openspec/changes/dashboard-kpi-links/specs/dashboard/spec.md#requirement-a-kpi-tile-opens-its-publications-filtered-dkl-001
 */

import Dashboard from './Dashboard.vue'
import { navigationStore, objectStore } from '../../store/store.js'

jest.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) => fallback,
}))

jest.mock('../../services/usageStats.js', () => ({
	countingStartNote: () => null,
	fetchInstanceSeries: async () => [],
}))

jest.mock('../../store/store.js', () => ({
	navigationStore: { setModal: jest.fn() },
	objectStore: {
		getCollection: () => ({ results: [] }),
		fetchCollection: jest.fn(async () => {}),
		setActiveObject: jest.fn(),
	},
}))

// Nextcloud provides `t` globally; here it returns the source text.
global.t = (app, text) => text

/**
 * Click a tile with this status and return where the dashboard went.
 *
 * @param {string} [status] The tile's status, none for the total tile.
 * @return {object} The route pushed.
 */
function open(status) {
	const push = jest.fn()
	Dashboard.methods.navigateToPublications.call({ $router: { push } }, status)
	return push.mock.calls[0][0]
}

describe('a KPI tile opens its publications, filtered', () => {
	it.each(['concept', 'scheduled', 'published', 'depublished'])(
		'opens the counted catalog filtered on %s',
		(status) => {
			expect(open(status)).toEqual({
				name: 'Publications',
				params: { catalogSlug: 'publications' },
				query: { _status: status },
			})
		},
	)

	it('opens the total tile unfiltered', () => {
		expect(open()).toEqual({
			name: 'Publications',
			params: { catalogSlug: 'publications' },
			query: {},
		})
	})
})

describe('a status list opens a publication in the object dialog', () => {
	it('opens the dialog on the publication, not a detail page', () => {
		const push = jest.fn()
		const publication = {
			id: 'abc',
			'@self': { register: { id: 1 }, schema: { id: 2 } },
		}

		Dashboard.methods.openPublication.call({ $router: { push } }, publication)

		expect(objectStore.setActiveObject).toHaveBeenCalledWith(
			'publication',
			publication,
		)
		expect(navigationStore.setModal).toHaveBeenCalledWith('viewObject')
		expect(push).not.toHaveBeenCalled()
	})
})
