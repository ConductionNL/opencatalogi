/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Catalogs page's Add and row-action handlers open the modal and dialogs
 * the old custom view opened.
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
	const objectStore = {
		setActiveObject: jest.fn(),
		clearActiveObject: jest.fn(),
	}
	const navigationStore = { setModal: jest.fn(), setDialog: jest.fn() }
	const assign = jest.fn()
	const handlers = createCatalogIndexHandlers({
		objectStore,
		navigationStore,
		generateUrl: (path) => `/index.php${path}`,
		assign,
	})
	return { handlers, objectStore, navigationStore, assign }
}

describe('addCatalog', () => {
	it('clears the active catalog and opens the catalog modal', () => {
		const { handlers, objectStore, navigationStore } = setup()

		handlers.addCatalog()

		expect(objectStore.clearActiveObject).toHaveBeenCalledWith('catalog')
		expect(navigationStore.setModal).toHaveBeenCalledWith('catalog')
	})
})

describe.each([
	['copyCatalog', 'copyObject'],
	['deleteCatalog', 'deleteObject'],
])('%s', (name, dialog) => {
	it(`makes the row active and opens the ${dialog} dialog`, () => {
		const { handlers, objectStore, navigationStore } = setup()
		const catalog = { id: 2 }

		handlers[name]({ item: catalog })

		expect(objectStore.setActiveObject).toHaveBeenCalledWith('catalog', catalog)
		expect(navigationStore.setDialog).toHaveBeenCalledWith(dialog, {
			objectType: 'catalog',
			dialogTitle: 'Catalogus',
		})
	})

	it('does nothing without a row', () => {
		const { handlers, objectStore, navigationStore } = setup()

		handlers[name]({ item: null })
		handlers[name]()

		expect(objectStore.setActiveObject).not.toHaveBeenCalled()
		expect(navigationStore.setDialog).not.toHaveBeenCalled()
	})
})

describe('openCatalogPublications', () => {
	it("leaves for the catalog's publications by slug", () => {
		const { handlers, assign } = setup()

		handlers.openCatalogPublications({ item: { slug: 'woo' } })

		expect(assign).toHaveBeenCalledWith('/index.php/apps/opencatalogi/publications/woo')
	})

	it('encodes a slug that is not URL-safe', () => {
		const { handlers, assign } = setup()

		handlers.openCatalogPublications({ item: { slug: 'a/b c' } })

		expect(assign).toHaveBeenCalledWith('/index.php/apps/opencatalogi/publications/a%2Fb%20c')
	})

	it('does nothing for a row without a slug', () => {
		const { handlers, assign } = setup()

		handlers.openCatalogPublications({ item: {} })
		handlers.openCatalogPublications()

		expect(assign).not.toHaveBeenCalled()
	})
})
