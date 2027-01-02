/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for the search results list (`SearchResults.vue`): it asks the
 * store for the `search` collection and renders the results OpenRegister
 * returned as they came, in their order, without filtering, sorting or
 * scoring them itself. The object store is the boundary and is replaced by
 * a plain double.
 *
 * Proves search::search-ui-renders-or-results-without-local-computation
 * (openspec/specs/search/spec.md) for the results list; the facet picker's
 * half is proven by FacetComponent.spec.js.
 */

import { flushPromises, mount } from '@vue/test-utils'
import SearchResults from './SearchResults.vue'

const mockStore = {
	collection: { results: [] },
	fetchCollection: jest.fn(() => Promise.resolve()),
	getCollection: jest.fn(function() {
		return this.collection
	}),
	getSearchTerm: jest.fn(() => ''),
	setSearchTerm: jest.fn(),
	clearSearchTerm: jest.fn(),
}

jest.mock('../store/store.js', () => ({
	get objectStore() {
		return mockStore
	},
}))
jest.mock('@nextcloud/l10n', () => ({ translate: (app, text) => text }))

/**
 * Mount the list (the Nextcloud components come from tests/mocks/nextcloud-vue.js) and let its fetch settle.
 *
 * @return {Promise<object>} The wrapper.
 */
async function mountResults() {
	const wrapper = mount(SearchResults)
	await flushPromises()
	return wrapper
}

beforeEach(() => {
	jest.clearAllMocks()
	mockStore.collection = { results: [] }
})

describe('SearchResults', () => {
	it('asks the store for the search collection when it mounts', async () => {
		await mountResults()

		expect(mockStore.fetchCollection).toHaveBeenCalledWith('search')
		expect(mockStore.getCollection).toHaveBeenCalledWith('search')
	})

	it('renders every result in the order OpenRegister returned it, without filtering or sorting', async () => {
		mockStore.collection = {
			results: [
				{ id: 'c', type: 'publication', title: 'Zaak C', summary: 'third by title', _score: 0.1 },
				{ id: 'a', type: 'catalog', title: 'Archief A', summary: 'first by title', _score: 0.9 },
				{ id: 'b', type: 'publication', title: 'Besluit B', summary: '', _score: 0.5 },
			],
		}

		const wrapper = await mountResults()
		const items = wrapper.findAll('.nc-list-item-stub')

		expect(items.map((item) => item.find('.nc-list-item-stub__name').text())).toEqual(['Zaak C', 'Archief A', 'Besluit B'])
		expect(items.map((item) => item.attributes('data-to'))).toEqual(['/publications/c', '/catalogs/a', '/publications/b'])
		expect(items[0].text()).toContain('third by title')
	})

	it('shows the empty state when OpenRegister returns no results', async () => {
		const wrapper = await mountResults()

		expect(wrapper.findAll('.nc-list-item-stub')).toHaveLength(0)
		expect(wrapper.find('.nc-empty-content-stub').text()).toBe('No results found')
	})
})
