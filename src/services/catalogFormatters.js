/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The formatters the catalog detail page's data widgets use.
 */
import { staffAccessLine } from './catalogStaffAccess.js'

/**
 * The number of entries in a list, zero when it is absent.
 *
 * @param {unknown} value The stored list.
 * @return {number} The count.
 */
function countOf(value) {
	return Array.isArray(value) ? value.length : 0
}

/**
 * The formatters the app adds to the library's built-in ones for a catalog.
 *
 * @spec openspec/changes/declarative-pages-catalog-detail/specs/catalogs/spec.md#requirement-the-catalog-detail-page-is-manifest-configuration-cat-mf-001
 */
export const CATALOG_FORMATTERS = {
	catalogCount: (value) => countOf(value),
	catalogStaffAccess: (value) => staffAccessLine(value),
}
