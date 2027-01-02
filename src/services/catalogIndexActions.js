/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

/**
 * Named add and row-action handlers of the Catalogs page.
 *
 * The index resolves a manifest action's `handler` string against the
 * `customComponents` map and calls it with `{ actionId, item }`, where `item`
 * is the row the action was picked on. Edit is `editCatalog` from the catalog
 * detail handlers; it opens the same modal.
 *
 * @param {object} deps What the handlers drive.
 * @param {object} deps.objectStore The app's object store.
 * @param {object} deps.navigationStore The app's navigation store.
 * @param {(path: string) => string} deps.generateUrl Builds an app URL.
 * @param {(url: string) => void} deps.assign Leaves the page for a URL.
 * @return {object} Handlers keyed by the name the manifest uses.
 *
 * @spec openspec/changes/declarative-pages-catalogs/specs/catalogs/spec.md#requirement-the-catalogs-page-is-manifest-configuration-cat-mf-002
 */
export function createCatalogIndexHandlers({
	objectStore,
	navigationStore,
	generateUrl,
	assign,
}) {
	return {
		/**
		 * Open the catalog modal on an empty catalog.
		 *
		 * @return {void}
		 * @spec openspec/changes/declarative-pages-catalogs/specs/catalogs/spec.md#scenario-every-function-of-the-old-page-is-still-reachable
		 */
		addCatalog() {
			objectStore.clearActiveObject('catalog')
			navigationStore.setModal('catalog')
		},

		/**
		 * Open the publications of the catalog the row names.
		 *
		 * @param {{item: object|null}} payload The action payload.
		 * @return {void}
		 * @spec openspec/changes/declarative-pages-catalogs/specs/catalogs/spec.md#scenario-every-function-of-the-old-page-is-still-reachable
		 */
		openCatalogPublications({ item } = {}) {
			if (!item?.slug) {
				return
			}
			assign(
				generateUrl(
					`/apps/opencatalogi/publications/${encodeURIComponent(item.slug)}`,
				),
			)
		},

		/**
		 * Ask whether to copy the catalog the row names.
		 *
		 * @param {{item: object|null}} payload The action payload.
		 * @return {void}
		 * @spec openspec/changes/declarative-pages-catalogs/specs/catalogs/spec.md#scenario-every-function-of-the-old-page-is-still-reachable
		 */
		copyCatalog({ item } = {}) {
			if (!item) {
				return
			}
			objectStore.setActiveObject('catalog', item)
			navigationStore.setDialog('copyObject', {
				objectType: 'catalog',
				dialogTitle: 'Catalogus',
			})
		},

		/**
		 * Ask whether to delete the catalog the row names.
		 *
		 * @param {{item: object|null}} payload The action payload.
		 * @return {void}
		 * @spec openspec/changes/declarative-pages-catalogs/specs/catalogs/spec.md#scenario-every-function-of-the-old-page-is-still-reachable
		 */
		deleteCatalog({ item } = {}) {
			if (!item) {
				return
			}
			objectStore.setActiveObject('catalog', item)
			navigationStore.setDialog('deleteObject', {
				objectType: 'catalog',
				dialogTitle: 'Catalogus',
			})
		},
	}
}
