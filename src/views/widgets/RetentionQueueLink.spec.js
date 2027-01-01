/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The retention widget's links land on the queue filtered to the clicked
 * count: each link's query chooses one of the queue page's queryPresets, whose
 * only lens is that count's filter, so the page's default "Both" lens no
 * longer overrides it. Runs the library's own preset matcher over the real
 * manifest fragment.
 *
 * @spec openspec/specs/publication-retention-lifecycle/spec.md#requirement-retention-review-queue-and-dashboard-widget-ret-007
 */

import { applyQueryPreset, matchQueryPreset } from '@conduction/nextcloud-vue/src/utils/queryPresets.js'
import RetentionWidget from './RetentionWidget.vue'
import queue from '../../manifest.d/retention-review-queue.json'

jest.mock('@nextcloud/l10n', () => ({
	translate: (app, text) => text,
	t: (app, text) => text,
}))
jest.mock('@nextcloud/axios', () => ({ __esModule: true, default: {} }))
jest.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))
jest.mock('@nextcloud/vue', () => ({}))
jest.mock('@conduction/nextcloud-vue', () => ({}))

const page = queue.pages.find((entry) => entry.id === 'RetentionReview')

/**
 * The route query the widget opens for one row.
 *
 * @param {string|undefined} rowId The clicked row.
 * @return {object} The query as vue-router reads it.
 */
function linkQuery(rowId) {
	const open = jest.fn()
	window.open = open
	RetentionWidget.methods.onEntryClick.call({}, rowId)
	const url = new URL(open.mock.calls[0][0], 'http://nc.test')
	expect(url.pathname).toBe('/apps/opencatalogi/retention')
	return Object.fromEntries(url.searchParams)
}

/**
 * The lens the queue opens on for a query: the first default tab of the
 * effective quick filters, else the first.
 *
 * @param {object} query The route query.
 * @return {object} The opening lens.
 */
function openingLens(query) {
	const presets = page.config.queryPresets
	const index = matchQueryPreset(presets, query)
	const config = applyQueryPreset(page.config, index >= 0 ? presets[index] : null)
	const tabs = config.quickFilters
	return tabs.find((tab) => tab.default === true) || tabs[0]
}

describe('retention widget link opens the queue filtered to its count', () => {
	it('opens the expiring count on the expiring window only', () => {
		const lens = openingLens(linkQuery('expiring'))

		expect(lens.label).toBe('Expiring soon')
		expect(lens.filter).toEqual({
			retentionExpiresAt: { gt: '@now', lte: '@today+30d' },
		})
	})

	it('opens the review count on the review-required publications only', () => {
		const lens = openingLens(linkQuery('review'))

		expect(lens.label).toBe('Review needed')
		// Not the Both lens's @today+30d, which would also list rows whose term has not ended.
		expect(lens.filter).toEqual({
			retentionAction: 'review',
			retentionExpiresAt: { lte: '@now' },
		})
	})

	it('opens the archived count on archived publications only', () => {
		const lens = openingLens(linkQuery('archived'))

		expect(lens.label).toBe('Archived')
		// No expiry bound: an archived publication whose term ends later still shows.
		expect(lens.filter).toEqual({ status: 'archived' })
	})

	it('opens the whole queue as before without a count', () => {
		const query = linkQuery(undefined)

		expect(query).toEqual({})
		expect(matchQueryPreset(page.config.queryPresets, query)).toBe(-1)
		expect(openingLens(query).label).toBe('Both')
	})

	it('keeps the page lenses when the queue is opened from its menu', () => {
		const config = applyQueryPreset(page.config, null)

		expect(config.quickFilters.map((tab) => tab.label)).toEqual([
			'Expiring soon',
			'Review needed',
			'Both',
			'Archived',
		])
	})
})
