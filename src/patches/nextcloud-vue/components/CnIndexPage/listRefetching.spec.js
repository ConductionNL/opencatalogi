/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The local CnIndexPage patch: the collection is busy while the list fetches over the rows on screen, and only then.
 */

import { mount } from '@vue/test-utils'
import { h, nextTick } from 'vue'
import listRefetching from './listRefetching.js'

/**
 * A page with the mixin and the loading state CnIndexPage gives it.
 *
 * @param {object} state The page's `effectiveLoading` and `showInitialLoader`.
 * @return {object} The mounted page.
 */
function mountPage(state) {
	return mount({
		mixins: [listRefetching],
		data: () => ({
			effectiveLoading: false,
			showInitialLoader: false,
			...state,
		}),
		render: () =>
			h('div', [
				h('div', { ref: 'listScroll', class: 'cn-index-page__main' }),
			]),
	})
}

/**
 * The page's collection.
 *
 * @param {object} wrapper The mounted page.
 * @return {object} The collection's wrapper.
 */
function collection(wrapper) {
	return wrapper.find('.cn-index-page__main')
}

describe('listRefetching', () => {
	it('marks the collection busy while a sort fetches over the rows, and clears it when they are in', async () => {
		const wrapper = mountPage()
		expect(collection(wrapper).attributes('aria-busy')).toBeUndefined()

		await wrapper.setData({ effectiveLoading: true })
		await nextTick()
		expect(collection(wrapper).attributes('aria-busy')).toBe('true')

		await wrapper.setData({ effectiveLoading: false })
		await nextTick()
		expect(collection(wrapper).attributes('aria-busy')).toBeUndefined()
	})

	it('leaves the first load to the library spinner', () => {
		const wrapper = mountPage({
			effectiveLoading: true,
			showInitialLoader: true,
		})
		expect(collection(wrapper).attributes('aria-busy')).toBeUndefined()
	})

	it('marks a page that mounts during a fetch over rows', () => {
		const wrapper = mountPage({ effectiveLoading: true })
		expect(collection(wrapper).attributes('aria-busy')).toBe('true')
	})
})
