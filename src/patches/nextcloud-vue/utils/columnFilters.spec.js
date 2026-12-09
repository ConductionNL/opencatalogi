/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The local columnFilters patch, run against the library's own module: the publications table's metadata columns and
 * its Status column get header filters, which send the query parameters the catalogue endpoint reads.
 */

import * as library from '@conduction/nextcloud-vue/dist/esm/utils/columnFilters.js'
import {
	columnFilterDef,
	columnFilterParams,
	metadataFilterDef,
} from './columnFilters.js'

/** A Woo schema as the table has it: the page schema, which knows nothing of the metadata or the status. */
const schema = {
	properties: {
		titel: { type: 'string' },
		publicatiedatum: { type: 'string', format: 'date-time' },
	},
}

const name = { key: '@self.name', label: 'Name', filterField: '@self.name' }
const updated = {
	key: '@self.updated',
	label: 'Updated',
	filterField: '@self.updated',
	format: 'date-time',
}
const status = {
	key: 'status',
	label: 'Status',
	filterField: '_status',
	enum: ['concept', 'published'],
	enumLabels: { concept: 'Concept', published: 'Gepubliceerd' },
}

describe('the columnFilters patch', () => {
	it('fixes what the library leaves out: no filter on a metadata column', () => {
		expect(library.columnFilterDef(name, schema)).toBeNull()
		expect(columnFilterDef(name, schema)).toMatchObject({
			key: '@self[name]',
			kind: 'string',
		})
	})

	it('filters the name on contains, as @self[name][like]', () => {
		const def = columnFilterDef(name, schema)

		expect(columnFilterParams(def, { value: 'zwembad' })).toEqual({
			'@self[name][like]': ['zwembad'],
		})
	})

	it('filters the update time as a date range, to the end of the last day', () => {
		const def = columnFilterDef(updated, schema)

		expect(def).toMatchObject({ kind: 'date', dateTime: true })
		expect(
			columnFilterParams(def, { from: '2026-12-01', to: '2026-12-09' }),
		).toEqual({
			'@self[updated][gte]': ['2026-12-01'],
			'@self[updated][lte]': ['2026-12-09T23:59:59'],
		})
	})

	it('labels the status options and sends their ids as _status', () => {
		const def = columnFilterDef(status, schema)

		expect(def.options).toEqual([
			{ value: 'concept', label: 'Concept' },
			{ value: 'published', label: 'Gepubliceerd' },
		])
		expect(columnFilterParams(def, { values: ['published'] })).toEqual({
			_status: ['published'],
		})
	})

	it('keeps the library filter of a schema-backed column, and a column turned off', () => {
		const titel = { key: 'titel', label: 'Titel' }

		expect(columnFilterDef(titel, schema)).toEqual(
			library.columnFilterDef(titel, schema),
		)
		expect(columnFilterDef({ ...name, filterable: false }, schema)).toBeNull()
	})

	it('gives no filter to a filterField that is not a metadata field', () => {
		expect(metadataFilterDef({ key: 'x', filterField: 'files' })).toBeNull()
		expect(
			columnFilterDef({ key: '@self.files', label: 'Files' }, schema),
		).toBeNull()
	})
})
