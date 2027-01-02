/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */
import { resolveObjectId } from './resolveObjectId.js'

/**
 * Named row-action handlers of the Catalogs page.
 *
 * The index page resolves a manifest row action's `handler` string against the
 * registry and calls it with `{ actionId, item }`, where `item` is the row.
 * Each handler does what the same menu entry of the old hand-written page did.
 *
 * @param {object} deps What the handlers drive.
 * @param {object} deps.objectStore The app's object store.
 * @param {object} deps.navigationStore The app's navigation store.
 * @param {(path: string) => void} deps.assign Opens an app path.
 * @return {object} Handlers keyed by the name the manifest uses.
 *
 * @spec openspec/changes/declarative-pages-catalogs/specs/catalogs/spec.md#requirement-the-catalogs-page-is-manifest-configuration-cat-mf-002
 */
export function createCatalogIndexHandlers({ objectStore, navigationStore, assign }) {
	return {
		/**
		 * Open a catalog's detail page.
		 *
		 * @param {{item: object|null}} payload The action payload.
		 * @return {void}
		 */
		openCatalogDetail({ item } = {}) {
			const id = resolveObjectId(item)
			if (id) {
				assign(`/apps/opencatalogi/catalogi/${encodeURIComponent(String(id))}`)
			}
		},

		/**
		 * Open the publications the catalog lists, by its slug.
		 *
		 * @param {{item: object|null}} payload The action payload.
		 * @return {void}
		 */
		openCatalogPublications({ item } = {}) {
			if (item?.slug) {
				assign(`/apps/opencatalogi/publications/${encodeURIComponent(String(item.slug))}`)
			}
		},

		/**
		 * Start the create flow: an empty catalog in the catalog modal.
		 *
		 * @return {void}
		 */
		addCatalog() {
			objectStore.clearActiveObject('catalog')
			navigationStore.setModal('catalog')
		},

		/**
		 * Open the copy dialog on a catalog.
		 *
		 * @param {{item: object|null}} payload The action payload.
		 * @return {void}
		 */
		copyCatalog({ item } = {}) {
			if (!item) return
			objectStore.setActiveObject('catalog', item)
			navigationStore.setDialog('copyObject', {
				objectType: 'catalog',
				dialogTitle: 'Catalogus',
			})
		},

		/**
		 * Open the delete dialog on a catalog.
		 *
		 * @param {{item: object|null}} payload The action payload.
		 * @return {void}
		 */
		deleteCatalog({ item } = {}) {
			if (!item) return
			objectStore.setActiveObject('catalog', item)
			navigationStore.setDialog('deleteObject', {
				objectType: 'catalog',
				dialogTitle: 'Catalogus',
			})
		},
	}
}
