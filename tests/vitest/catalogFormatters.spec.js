/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The formatters of the catalog detail page: the register and schema counts
 * and the staff access line (CAT-MF-001).
 */
import { describe, expect, it } from 'vitest'
import { CATALOG_FORMATTERS } from '../../src/services/catalogFormatters.js'

describe('CATALOG_FORMATTERS', () => {
	it('shows the count of a catalog with two registers and one schema, not the ids', () => {
		expect(CATALOG_FORMATTERS.catalogCount(['r1', 'r2'])).toBe(2)
		expect(CATALOG_FORMATTERS.catalogCount([7])).toBe(1)
	})

	it('counts zero when the list is absent or not a list', () => {
		expect(CATALOG_FORMATTERS.catalogCount(undefined)).toBe(0)
		expect(CATALOG_FORMATTERS.catalogCount('r1')).toBe(0)
	})

	it('says who may work in a catalog', () => {
		expect(CATALOG_FORMATTERS.catalogStaffAccess(undefined)).toBe('All staff')
		expect(CATALOG_FORMATTERS.catalogStaffAccess({ restricted: true, editGroups: ['editors'], readGroups: ['readers', 'editors'] }))
			.toBe('Restricted to editors, readers')
	})
})
