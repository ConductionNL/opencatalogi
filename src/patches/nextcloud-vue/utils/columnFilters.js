/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Local addition to `@conduction/nextcloud-vue` 2.129.0 `utils/columnFilters.js`, swapped in at build time by
 * webpack.config.js (`libraryPatches`) so this release does not take a library update.
 *
 * The library gives a column a header filter only when a schema property backs it, so the publications table's
 * metadata columns (Name, Updated) had none, and an enum filter on a column without a property showed its raw values.
 * This module keeps the library's filters and adds three things:
 *
 * - A column whose `filterField` names a metadata field, `@self.<field>` as the manifest spells it, filters by its own
 *   hints: a date range for a `date` or `date-time` format, a number range for a number type, else text on contains.
 *   It sends OpenRegister's metadata filter, `@self[<field>]`: `@self[name][like]`, `@self[updated][gte]`.
 * - A column's `enumLabels` ({ value: label }) labels the options of its enum filter, so the filter can send ids
 *   (the backend's `_status=concept`) and show words. Its `enumIcons` ({ value: { icon, variant } }) gives an option
 *   the icon its rows show, which the patched CnColumnFilterPopover draws before the label.
 * - A column's `filterRange` ({ key, for, label, hint, disabledHint }) adds a date range to its enum filter, sent as
 *   `<key>[gte]` and `<key>[lte]` while one of the chosen values is in `for`. The patched CnColumnFilterPopover
 *   shows it under the options.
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
 * The library's columnFilterDef, with metadata columns filtering, an enum's options labelled by the column's `enumLabels` and given an icon by its `enumIcons`, and the column's `filterRange` as the definition's `range`.
 *
 * @param {object} column The column definition.
 * @param {object|null} schema The table's schema.
 * @return {object|null} The filter definition.
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-name-and-update-time-phf-002
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-the-status-filter-shows-each-statuss-icon-plf-003
 */
export function columnFilterDef(column, schema) {
	if (column?.filterable === false) {
		return null
	}
	const def = library.columnFilterDef(column, schema) ?? metadataFilterDef(column)
	if (def?.kind !== 'enum') {
		return def
	}
	const labels =
		column.enumLabels && typeof column.enumLabels === 'object'
			? column.enumLabels
			: {}
	const icons =
		column.enumIcons && typeof column.enumIcons === 'object'
			? column.enumIcons
			: {}
	const range = column.filterRange
	return {
		...def,
		options: def.options.map((option) => ({
			...option,
			label: labels[option.value] ?? option.label,
			...(typeof icons[option.value]?.icon === 'string'
				? {
						icon: icons[option.value].icon,
						variant: icons[option.value].variant ?? '',
					}
				: {}),
		})),
		...(range && typeof range.key === 'string' ? { range: { ...range } } : {}),
	}
}

/**
 * The query parameters of an enum filter's date range: `<key>[gte]` and `<key>[lte]`.
 *
 * @param {object} def A filter definition.
 * @return {Array<string>} The keys, none without a range.
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
 */
function rangeKeys(def) {
	return def?.range ? [`${def.range.key}[gte]`, `${def.range.key}[lte]`] : []
}

/**
 * Whether a set of chosen values takes the date range: one of them is a value the range is for.
 *
 * @param {object} def A filter definition with a range.
 * @param {Array<string>} values The chosen values.
 * @return {boolean} True when the range applies.
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
 */
export function rangeApplies(def, values) {
	const ranged = Array.isArray(def?.range?.for) ? def.range.for : []
	return (values || []).some((value) => ranged.includes(value))
}

/**
 * The first value of an active-filter entry, as a string.
 *
 * @param {unknown} raw The entry.
 * @return {string} The value, '' when there is none.
 */
function firstValue(raw) {
	const value = Array.isArray(raw) ? raw[0] : raw
	return value === undefined || value === null ? '' : String(value)
}

/**
 * The library's columnFilterParamKeys, with the date range's keys.
 *
 * @param {object} def A filter definition.
 * @return {Array<string>} The keys.
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
 */
export function columnFilterParamKeys(def) {
	return [...library.columnFilterParamKeys(def), ...rangeKeys(def)]
}

/**
 * The library's columnFilterState, with the date range's `from` and `to`.
 *
 * @param {object} def A filter definition.
 * @param {object} activeFilters The active filters.
 * @return {object} The state.
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
 */
export function columnFilterState(def, activeFilters) {
	const state = library.columnFilterState(def, activeFilters)
	if (!def?.range) {
		return state
	}
	const [from, to] = rangeKeys(def).map((key) =>
		firstValue((activeFilters || {})[key]).slice(0, 10),
	)
	return { ...state, from, to }
}

/**
 * The library's columnFilterParams, with the date range: sent while a chosen value takes it, cleared otherwise.
 *
 * @param {object} def A filter definition.
 * @param {object} state The panel state.
 * @return {object} The parameters.
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
 */
export function columnFilterParams(def, state) {
	const params = library.columnFilterParams(def, state)
	if (!def?.range) {
		return params
	}
	const applies = rangeApplies(def, state?.values)
	const [gteKey, lteKey] = rangeKeys(def)
	const bound = (value) => {
		const text =
			value === undefined || value === null ? '' : String(value).trim()
		return applies && text !== '' ? [text] : []
	}
	return { ...params, [gteKey]: bound(state?.from), [lteKey]: bound(state?.to) }
}

/**
 * The library's isColumnFilterActive, counting the date range's keys.
 *
 * @param {object} def A filter definition.
 * @param {object} activeFilters The active filters.
 * @return {boolean} True when a value is set.
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
 */
export function isColumnFilterActive(def, activeFilters) {
	const filters = activeFilters || {}
	return columnFilterParamKeys(def).some((key) => firstValue(filters[key]) !== '')
}

/**
 * The library's clearedColumnFilterParams, clearing the date range too.
 *
 * @param {object} def A filter definition.
 * @return {object} Every parameter the filter owns, emptied.
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
 */
export function clearedColumnFilterParams(def) {
	return Object.fromEntries(columnFilterParamKeys(def).map((key) => [key, []]))
}
