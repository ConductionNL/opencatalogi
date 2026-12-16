/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Local addition to `@conduction/nextcloud-vue` 2.129.0 `utils/routeFilters.js`, swapped in at build time by
 * webpack.config.js (`libraryPatches`) so this release does not take a library update.
 *
 * The library reads a list's filters back from the address, but skips every key that starts with `_`, taking them all
 * for list settings such as `_page` and `_order`. The Status header filter writes `_status` and `_statusDate[gte]` /
 * `[lte]` to the address, so a reload, a shared link or a dashboard tile lost the filter. This module keeps the
 * library's reading and adds those keys back while a page starts.
 *
 * Only then: the list reads the address twice, once in its setup for the filters it starts with, and again at every
 * fetch, as a fixed filter it cannot take off. Given the status there too, removing the Status chip fetched once
 * still filtered, from the address the page had not yet rewritten, and once without; whichever answered last filled
 * the table. After setup the status lives in the active filters, which the page writes back to the address itself.
 *
 * Drop it, and its entry in webpack.config.js, once the library reads the keys its own header filters write.
 *
 * @spec openspec/changes/dashboard-kpi-links/specs/dashboard/spec.md#requirement-a-kpi-tile-opens-its-publications-filtered-dkl-001
 */

import * as library from '@conduction/nextcloud-vue/dist/esm/utils/routeFilters.js'
import { getCurrentInstance } from 'vue'

export * from '@conduction/nextcloud-vue/dist/esm/utils/routeFilters.js'

/** The address keys of the Status filter, which the catalogue endpoint reads. */
const STATUS_QUERY_KEY = /^_status(Date\[(gte|lte)\])?$/

/**
 * Whether a component is being set up: called from its `setup()`, before it mounts.
 *
 * @return {boolean} True during setup.
 * @spec openspec/changes/dashboard-kpi-links/specs/dashboard/spec.md#requirement-a-kpi-tile-opens-its-publications-filtered-dkl-001
 */
function inSetup() {
	const instance = getCurrentInstance()
	return Boolean(instance && !instance.isMounted)
}

/**
 * The library's filters from the address, plus the Status filter's while a page starts.
 *
 * @param {object} query The `$route.query` object.
 * @param {object} [ctx] Token-resolution context, as the library takes it.
 * @return {object} The query-derived filter map.
 * @spec openspec/changes/dashboard-kpi-links/specs/dashboard/spec.md#requirement-a-kpi-tile-opens-its-publications-filtered-dkl-001
 */
export function resolveQueryFilters(query, ctx) {
	const filters = library.resolveQueryFilters(query, ctx)
	if (!query || typeof query !== 'object' || !inSetup()) {
		return filters
	}
	for (const [key, value] of Object.entries(query)) {
		// As a list, the shape the header filter gives an active filter: the list sends no other.
		const values = (Array.isArray(value) ? value : [value]).filter(
			(item) => item !== undefined && item !== null && item !== '',
		)
		if (STATUS_QUERY_KEY.test(key) && values.length > 0) {
			filters[key] = values
		}
	}
	return filters
}
