/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
/**
 * The id of the catalog a `/catalogi/:id` path names.
 *
 * @param {string} path A location path.
 * @return {string} The id, or '' when the path names no catalog.
 *
 * @spec openspec/changes/declarative-pages-catalog-detail/specs/catalogs/spec.md#requirement-the-catalog-detail-page-is-manifest-configuration-cat-mf-001
 */
export function catalogIdFromPath(path) {
	const match = /\/catalogi\/([^/?#]+)/.exec(String(path || ''))
	return match ? decodeURIComponent(match[1]) : ''
}

/**
 * Named header-action handlers of the catalog detail page.
 *
 * The detail page resolves a manifest header action's `handler` string against
 * the `customComponents` map and calls it with `{ actionId, item }`, where
 * `item` is the open record when the page passes one.
 *
 * @param {object} deps What the handlers drive.
 * @param {object} deps.objectStore The app's object store.
 * @param {object} deps.navigationStore The app's navigation store.
 * @param {() => string} deps.currentPath Returns the current location path.
 * @return {object} Handlers keyed by the name the manifest uses.
 *
 * @spec openspec/changes/declarative-pages-catalog-detail/specs/catalogs/spec.md#requirement-the-catalog-detail-page-is-manifest-configuration-cat-mf-001
 */
export function createCatalogDetailHandlers({
	objectStore,
	navigationStore,
	currentPath,
}) {
	return {
		/**
		 * Open the catalog modal on the open catalog, as the old page's Edit did.
		 *
		 * @param {{item: object|null}} payload The action payload.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/changes/declarative-pages-catalog-detail/specs/catalogs/spec.md#scenario-every-function-of-the-old-page-is-still-reachable
		 */
		async editCatalog({ item } = {}) {
			let catalog = item && (item.id || item['@self']) ? item : null
			if (!catalog) {
				const id = catalogIdFromPath(currentPath())
				if (!id) {
					return
				}
				catalog =
					objectStore.getObject('catalog', id)
					|| (await objectStore.fetchObject('catalog', id))
			}
			if (!catalog) {
				return
			}
			objectStore.setActiveObject('catalog', catalog)
			navigationStore.setModal('catalog')
		},
	}
}
