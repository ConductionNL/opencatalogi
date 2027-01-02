/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Catalogs page's row actions and Add do what the old page's menu did.
 *
 * @spec openspec/changes/declarative-pages-catalogs/specs/catalogs/spec.md#scenario-every-function-of-the-old-page-is-still-reachable
 */

import { createCatalogIndexHandlers } from './catalogIndexActions.js'

/**
 * Handlers over fake stores.
 *
 * @return {{handlers: object, objectStore: object, navigationStore: object, assign: Function}}
 */
function setup() {
	const objectStore = { clearActiveObject: jest.fn(), setActiveObject: jest.fn() }
	const navigationStore = { setModal: jest.fn(), setDialog: jest.fn() }
	const assign = jest.fn()
	return {
		handlers: createCatalogIndexHandlers({ objectStore, navigationStore, assign }),
		objectStore,
		navigationStore,
		assign,
	}
}

describe('catalog index handlers', () => {
	it('opens the detail page of the row', () => {
		const { handlers, assign } = setup()
		handlers.openCatalogDetail({ item: { id: 'a b' } })
		expect(assign).toHaveBeenCalledWith('/apps/opencatalogi/catalogi/a%20b')
	})

	it('opens nothing for a row without an id', () => {
		const { handlers, assign } = setup()
		handlers.openCatalogDetail({ item: {} })
		handlers.openCatalogDetail()
		expect(assign).not.toHaveBeenCalled()
	})

	it('opens the publications of the catalog by its slug', () => {
		const { handlers, assign } = setup()
		handlers.openCatalogPublications({ item: { slug: 'woo' } })
		handlers.openCatalogPublications({ item: {} })
		expect(assign).toHaveBeenCalledTimes(1)
		expect(assign).toHaveBeenCalledWith('/apps/opencatalogi/publications/woo')
	})

	it('Add opens the catalog modal on an empty catalog', () => {
		const { handlers, objectStore, navigationStore } = setup()
		handlers.addCatalog()
		expect(objectStore.clearActiveObject).toHaveBeenCalledWith('catalog')
		expect(navigationStore.setModal).toHaveBeenCalledWith('catalog')
	})

	it('Copy and Delete open their dialogs on the row', () => {
		const { handlers, objectStore, navigationStore } = setup()
		const item = { id: '1' }
		handlers.copyCatalog({ item })
		handlers.deleteCatalog({ item })
		expect(objectStore.setActiveObject).toHaveBeenCalledTimes(2)
		expect(navigationStore.setDialog).toHaveBeenNthCalledWith(1, 'copyObject', { objectType: 'catalog', dialogTitle: 'Catalogus' })
		expect(navigationStore.setDialog).toHaveBeenNthCalledWith(2, 'deleteObject', { objectType: 'catalog', dialogTitle: 'Catalogus' })
	})

	it('does nothing on Copy or Delete without a row', () => {
		const { handlers, navigationStore } = setup()
		handlers.copyCatalog()
		handlers.deleteCatalog({ item: null })
		expect(navigationStore.setDialog).not.toHaveBeenCalled()
	})
})
