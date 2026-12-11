/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The local routeFilters patch, run against the library's own module: the Status filter's keys come back from the
 * address while a page starts, which the library skips with every other `_` key, and only then.
 *
 * @spec openspec/changes/dashboard-kpi-links/specs/dashboard/spec.md#requirement-a-kpi-tile-opens-its-publications-filtered-dkl-001
 */

import * as library from '@conduction/nextcloud-vue/dist/esm/utils/routeFilters.js'
import { createApp } from 'vue'
import { parseSortKeysFromQuery, resolveQueryFilters } from './routeFilters.js'

// Reached through the library's `@`-token grammar, which these filters do not use; the package ships ES modules only.
jest.mock('@nextcloud/browser-storage', () => ({
	getBuilder: () => ({
		persist: () => ({
			build: () => ({ getItem: () => null, setItem: () => {} }),
		}),
		clearOnLogout: () => ({
			build: () => ({ getItem: () => null, setItem: () => {} }),
		}),
		build: () => ({ getItem: () => null, setItem: () => {} }),
	}),
}))

/**
 * Read the filters from a component's setup, as the list does for the filters it starts with.
 *
 * @param {object|null} query The address query.
 * @return {object} The filters.
 */
function atSetup(query) {
	let filters = null
	const app = createApp({
		setup() {
			filters = resolveQueryFilters(query)
			return () => null
		},
	})
	app.mount(document.createElement('div'))
	app.unmount()
	return filters
}

describe('the routeFilters patch', () => {
	it('fixes what the library leaves out: the status filter from the address, as a page starts', () => {
		expect(library.resolveQueryFilters({ _status: 'published' })).toEqual({})
		expect(atSetup({ _status: 'published' })).toEqual({
			_status: ['published'],
		})
	})

	it('leaves the status out of the fixed filter each fetch reads, so a removed status stays removed', () => {
		expect(
			resolveQueryFilters({ 'titel[like]': 'besluit', _status: 'concept' }),
		).toEqual({ 'titel[like]': 'besluit' })
	})

	it('reads the status date range and a list of statuses, as lists, the shape the list sends', () => {
		expect(
			atSetup({
				_status: ['scheduled', 'published'],
				'_statusDate[gte]': '2025-01-01',
				'_statusDate[lte]': '2025-12-31',
			}),
		).toEqual({
			_status: ['scheduled', 'published'],
			'_statusDate[gte]': ['2025-01-01'],
			'_statusDate[lte]': ['2025-12-31'],
		})
	})

	it("keeps the library's filters and still skips its list settings", () => {
		expect(
			atSetup({
				'titel[like]': 'besluit',
				_status: 'concept',
				_order: '[]',
				_page: '2',
				_statusDate: 'x',
				_status_extra: 'y',
				_search: 'woo',
			}),
		).toEqual({ 'titel[like]': 'besluit', _status: ['concept'] })
	})

	it('skips an empty status and passes the other helpers through', () => {
		expect(atSetup({ _status: '' })).toEqual({})
		expect(atSetup(null)).toEqual({})
		expect(parseSortKeysFromQuery).toBe(library.parseSortKeysFromQuery)
	})
})
