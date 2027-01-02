/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The catalog detail page's Edit opens the catalog modal on the open catalog.
 *
 * @spec openspec/changes/declarative-pages-catalog-detail/specs/catalogs/spec.md#scenario-every-function-of-the-old-page-is-still-reachable
 */

import {
	catalogIdFromPath,
	createCatalogDetailHandlers,
} from './catalogDetailActions.js'

/**
 * Handlers over fake stores.
 *
 * @param {object} options What the stores answer.
 * @return {{handlers: object, objectStore: object, navigationStore: object}}
 */
function setup({
	cached = null,
	fetched = null,
	path = '/apps/opencatalogi/catalogi/7',
} = {}) {
	const objectStore = {
		getObject: jest.fn(() => cached),
		fetchObject: jest.fn(async () => fetched),
		setActiveObject: jest.fn(),
	}
	const navigationStore = { setModal: jest.fn() }
	const handlers = createCatalogDetailHandlers({
		objectStore,
		navigationStore,
		currentPath: () => path,
	})
	return { handlers, objectStore, navigationStore }
}

describe('catalogIdFromPath', () => {
	it('reads the id of a catalog path', () => {
		expect(
			catalogIdFromPath('/index.php/apps/opencatalogi/catalogi/abc-1'),
		).toBe('abc-1')
	})

	it('answers empty for another path', () => {
		expect(catalogIdFromPath('/apps/opencatalogi/publications/x')).toBe('')
	})
})

describe('editCatalog', () => {
	it('opens the modal on the record the page passes', async () => {
		const { handlers, objectStore, navigationStore } = setup()
		const catalog = { id: '3', title: 'Open data' }

		await handlers.editCatalog({ item: catalog })

		expect(objectStore.setActiveObject).toHaveBeenCalledWith('catalog', catalog)
		expect(navigationStore.setModal).toHaveBeenCalledWith('catalog')
		expect(objectStore.fetchObject).not.toHaveBeenCalled()
	})

	it('falls back to the catalog the route names', async () => {
		const fetched = { id: '7', title: 'Woo' }
		const { handlers, objectStore, navigationStore } = setup({ fetched })

		await handlers.editCatalog({ item: null })

		expect(objectStore.fetchObject).toHaveBeenCalledWith('catalog', '7')
		expect(objectStore.setActiveObject).toHaveBeenCalledWith('catalog', fetched)
		expect(navigationStore.setModal).toHaveBeenCalledWith('catalog')
	})

	it('opens nothing when no catalog can be found', async () => {
		const { handlers, navigationStore } = setup({
			path: '/apps/opencatalogi/dashboard',
		})

		await handlers.editCatalog({})

		expect(navigationStore.setModal).not.toHaveBeenCalled()
	})
})
