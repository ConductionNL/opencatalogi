/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Local addition to `@conduction/nextcloud-vue` 2.129.0 `utils/columnFilters.js`, swapped in at build time by
 * webpack.config.js (`libraryPatches`) so this release does not take a library update.
 *
 * The library gives a column a header filter only when a schema property backs it, so the publications table's
 * metadata columns (Name, Updated) had none, and an enum filter on a column without a property showed its raw values.
 * This module keeps the library's filters and adds two things:
 *
 * - A column whose `filterField` names a metadata field, `@self.<field>` as the manifest spells it, filters by its own
 *   hints: a date range for a `date` or `date-time` format, a number range for a number type, else text on contains.
 *   It sends OpenRegister's metadata filter, `@self[<field>]`: `@self[name][like]`, `@self[updated][gte]`.
 * - A column's `enumLabels` ({ value: label }) labels the options of its enum filter, so the filter can send ids
 *   (the backend's `_status=concept`) and show words.
 *
 * Drop it, and its entry in webpack.config.js, once the library offers both.
 *
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-name-and-update-time-phf-002
 */

import * as library from '@conduction/nextcloud-vue/dist/esm/utils/columnFilters.js'

export * from '@conduction/nextcloud-vue/dist/esm/utils/columnFilters.js'

/** A metadata field as the manifest names it: `@self.name`, `@self.updated`. */
const METADATA_FIELD = /^@self\.([A-Za-z][A-Za-z0-9_]*)$/

/**
 * The filter of a column whose `filterField` names a metadata field, from the column's own hints, keyed as OpenRegister's metadata filter.
 *
 * @param {object} column The column definition.
 * @return {object|null} The filter definition, or null for any other column.
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-name-and-update-time-phf-002
 */
export function metadataFilterDef(column) {
	const match =
		typeof column?.filterField === 'string'
			? METADATA_FIELD.exec(column.filterField)
			: null
	if (!match) {
		return null
	}
	const base = {
		key: `@self[${match[1]}]`,
		label: column.label || column.key,
		options: [],
		reference: null,
		dateTime: false,
	}
	const type = String(column.type || '').toLowerCase()
	const format = String(column.format || '').toLowerCase()
	if (format === 'date' || format === 'date-time') {
		return { ...base, kind: 'date', dateTime: format === 'date-time' }
	}
	if (type === 'number' || type === 'integer') {
		return { ...base, kind: 'number' }
	}
	return { ...base, kind: 'string' }
}

/**
 * The library's columnFilterDef, with metadata columns filtering and an enum's options labelled by the column's `enumLabels`.
 *
 * @param {object} column The column definition.
 * @param {object|null} schema The table's schema.
 * @return {object|null} The filter definition.
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-name-and-update-time-phf-002
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
 */
export function columnFilterDef(column, schema) {
	if (column?.filterable === false) {
		return null
	}
	const def = library.columnFilterDef(column, schema) ?? metadataFilterDef(column)
	const labels = column?.enumLabels
	if (def?.kind !== 'enum' || !labels || typeof labels !== 'object') {
		return def
	}
	return {
		...def,
		options: def.options.map((option) => ({
			...option,
			label: labels[option.value] ?? option.label,
		})),
	}
}
