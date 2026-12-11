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
 * Where the tile with this status links to.
 *
 * @param {string} [status] The tile's status, none for the total tile.
 * @param {?string} [slug] The catalog the dashboard counts, null for none.
 * @return {object|null} The tile's route.
 */
function open(status, slug = 'publications') {
	return Dashboard.methods.publicationsRoute.call(
		{ countedCatalogSlug: slug },
		status,
	)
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

	it('opens the catalog the dashboard counts when it is another one', () => {
		expect(open('concept', 'woo').params).toEqual({ catalogSlug: 'woo' })
	})

	it('is no link when there is no catalog at all', () => {
		expect(open('concept', null)).toBeNull()
		expect(open(undefined, null)).toBeNull()
	})

	it('links every tile, so it can be opened in a new tab or copied', () => {
		const template = require('fs').readFileSync(
			require('path').join(__dirname, 'Dashboard.vue'),
			'utf8',
		)

		for (const status of ['concept', 'scheduled', 'published', 'depublished']) {
			expect(template).toContain(`:route="publicationsRoute('${status}')"`)
		}
		expect(template).toContain(':route="publicationsRoute()"')
		expect(template).not.toContain('navigateToPublications')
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
