/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The local CnIndexPage patch: the collection is busy while the list fetches over the rows on screen, and only then.
 */

import { mount } from '@vue/test-utils'
import { h, nextTick } from 'vue'
import listRefetching, { LIVE_JUMP_HOLD_MS } from './listRefetching.js'

const ROWS = [{ id: 'a' }, { id: 'b' }]

/**
 * A page with the mixin and the loading state and rows CnIndexPage gives it.
 *
 * @param {object} state The page's `effectiveLoading`, `showInitialLoader` and `listFetchedObjects`.
 * @return {object} The mounted page.
 */
function mountPage(state) {
	return mount({
		mixins: [listRefetching],
		data: () => ({
			effectiveLoading: false,
			showInitialLoader: false,
			selfObjectStore: { liveLastEventAt: null },
			listFetchedObjects: ROWS,
			rowKey: 'id',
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

/**
 * A live-updates refetch as the store runs it: the event, the fetch, then the rows and the end of the fetch at once.
 *
 * @param {object} wrapper The mounted page.
 * @param {Array<object>} rows The rows the refetch brings.
 * @return {Promise<void>}
 */
async function pollRefetch(wrapper, rows) {
	wrapper.vm.selfObjectStore.liveLastEventAt = new Date()
	await wrapper.setData({ effectiveLoading: true })
	wrapper.vm.listFetchedObjects = rows
	wrapper.vm.effectiveLoading = false
	await nextTick()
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

	it('leaves the rows alone while the live-updates poll refetches them', async () => {
		const wrapper = mountPage()

		wrapper.vm.selfObjectStore.liveLastEventAt = new Date()
		await wrapper.setData({ effectiveLoading: true })
		await nextTick()
		expect(collection(wrapper).attributes('aria-busy')).toBeUndefined()

		await wrapper.setData({ effectiveLoading: false })
		await nextTick()
		expect(collection(wrapper).attributes('aria-busy')).toBeUndefined()
	})

	it("marks the collection busy again for the user's next fetch after a poll", async () => {
		const wrapper = mountPage()

		wrapper.vm.selfObjectStore.liveLastEventAt = new Date()
		await wrapper.setData({ effectiveLoading: true })
		await wrapper.setData({ effectiveLoading: false })
		await nextTick()

		await wrapper.setData({ effectiveLoading: true })
		await nextTick()
		expect(collection(wrapper).attributes('aria-busy')).toBe('true')
	})

	describe('a background refetch that moves the rows', () => {
		beforeEach(() => {
			jest.useFakeTimers()
		})

		afterEach(() => {
			jest.useRealTimers()
		})

		it('updates rows in place when the same rows come back', async () => {
			const wrapper = mountPage()

			await pollRefetch(wrapper, [{ id: 'a', title: 'New' }, { id: 'b' }])
			expect(wrapper.vm.listHeldObjects).toBeNull()
			expect(collection(wrapper).attributes('aria-busy')).toBeUndefined()
		})

		it('holds the old rows, busy, when a publication is added, then shows the new ones', async () => {
			const wrapper = mountPage()

			await pollRefetch(wrapper, [{ id: 'c' }, ...ROWS])
			expect(wrapper.vm.listHeldObjects).toEqual(ROWS)
			expect(collection(wrapper).attributes('aria-busy')).toBe('true')

			jest.advanceTimersByTime(LIVE_JUMP_HOLD_MS)
			await nextTick()
			expect(wrapper.vm.listHeldObjects).toBeNull()
			expect(collection(wrapper).attributes('aria-busy')).toBeUndefined()
		})

		it('holds the old rows when the same rows come back in another order', async () => {
			const wrapper = mountPage()

			await pollRefetch(wrapper, [{ id: 'b' }, { id: 'a' }])
			expect(wrapper.vm.listHeldObjects).toEqual(ROWS)
		})

		it('lets a fetch the user starts replace the held rows at once', async () => {
			const wrapper = mountPage()

			await pollRefetch(wrapper, [{ id: 'c' }, ...ROWS])
			await wrapper.setData({ effectiveLoading: true })
			expect(wrapper.vm.listHeldObjects).toBeNull()
			await nextTick()
			expect(collection(wrapper).attributes('aria-busy')).toBe('true')
		})
	})
})
