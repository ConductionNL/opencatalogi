/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The formatters the catalog detail page's data widgets and the Catalogs page's
 * columns use.
 */
import { translate as t } from '@nextcloud/l10n'
import { staffAccessLine } from './catalogStaffAccess.js'
import {
	fetchOrganisations,
	findOrganisation,
	organisations,
} from './organisations.js'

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
 * Whether a catalog is listed, as the word a reader sees.
 *
 * @param {unknown} value The catalog's `listed`.
 * @return {string} Public or Private.
 */
function listingOf(value) {
	return value ? t('opencatalogi', 'Public') : t('opencatalogi', 'Private')
}

/**
 * The name of the organisation a catalog stores, '-' when it has none.
 * The organisations are read once, so the first cells show the name a moment
 * later (the list is reactive).
 *
 * @param {unknown} value The catalog's `organization`.
 * @return {string} The name.
 */
function organisationNameOf(value) {
	if (!value) {
		return '-'
	}
	fetchOrganisations().catch(() => {})
	return (
		findOrganisation(organisations(), value)?.name
		|| t('opencatalogi', 'Unknown Organization')
	)
}

/**
 * The formatters the app adds to the library's built-in ones for a catalog.
 *
 * @spec openspec/changes/declarative-pages-catalog-detail/specs/catalogs/spec.md#requirement-the-catalog-detail-page-is-manifest-configuration-cat-mf-001
 * @spec openspec/changes/declarative-pages-catalogs/specs/catalogs/spec.md#requirement-the-catalogs-page-is-manifest-configuration-cat-mf-002
 */
export const CATALOG_FORMATTERS = {
	catalogCount: (value) => countOf(value),
	catalogListing: (value) => listingOf(value),
	catalogOrganisation: (value) => organisationNameOf(value),
	catalogStaffAccess: (value) => staffAccessLine(value),
}
