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
 * Whether the page passed a record rather than nothing or an empty object.
 *
 * @param {object|null} item The value the page passed.
 * @return {boolean} True for a record with an id.
 *
 * @spec openspec/changes/declarative-pages-catalog-detail/specs/catalogs/spec.md#scenario-every-function-of-the-old-page-is-still-reachable
 */
function isRecord(item) {
	return Boolean(item && (item.id || item['@self']))
}

/**
 * The catalog an action runs on: the record the page passes, else the one the
 * current path names, read from the store cache or fetched.
 *
 * @param {object} lookup Where to look.
 * @param {object} lookup.objectStore The app's object store.
 * @param {object|null} lookup.item The record the page passed, if any.
 * @param {string} lookup.path The current location path.
 * @return {Promise<object|null>} The catalog, or null when there is none.
 *
 * @spec openspec/changes/declarative-pages-catalog-detail/specs/catalogs/spec.md#scenario-every-function-of-the-old-page-is-still-reachable
 */
export async function catalogFor({ objectStore, item, path }) {
	if (isRecord(item)) {
		return item
	}
	const id = catalogIdFromPath(path)
	if (!id) {
		return null
	}
	return (
		objectStore.getObject('catalog', id)
		|| (await objectStore.fetchObject('catalog', id))
	)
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
			const catalog = await catalogFor({
				objectStore,
				item,
				path: currentPath(),
			})
			if (catalog) {
				objectStore.setActiveObject('catalog', catalog)
				navigationStore.setModal('catalog')
			}
		},
	}
}
