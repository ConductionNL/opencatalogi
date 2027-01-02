/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The formatters of the catalog detail page (the register and schema counts and
 * the staff access line, CAT-MF-001) and of the Catalogs page (listing and
 * organisation, CAT-MF-002).
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { CATALOG_FORMATTERS } from '../../src/services/catalogFormatters.js'
import {
	fetchOrganisations,
	findOrganisation,
	organisations,
} from '../../src/services/organisations.js'

vi.mock('../../src/services/organisations.js', () => ({
	fetchOrganisations: vi.fn(() => Promise.resolve([])),
	findOrganisation: vi.fn(),
	organisations: vi.fn(() => []),
}))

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

describe('CATALOG_FORMATTERS on the Catalogs page', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	it('says Public for a listed catalog and Private otherwise', () => {
		expect(CATALOG_FORMATTERS.catalogListing(true)).toBe('Public')
		expect(CATALOG_FORMATTERS.catalogListing(false)).toBe('Private')
		expect(CATALOG_FORMATTERS.catalogListing(undefined)).toBe('Private')
	})

	it('shows a dash, and reads nothing, for a catalog without an organisation', () => {
		expect(CATALOG_FORMATTERS.catalogOrganisation(null)).toBe('-')
		expect(fetchOrganisations).not.toHaveBeenCalled()
	})

	it('shows the name of the organisation the catalog stores', () => {
		const list = [{ uuid: 'o-1', name: 'Gemeente A' }]
		organisations.mockReturnValue(list)
		findOrganisation.mockReturnValue(list[0])

		expect(CATALOG_FORMATTERS.catalogOrganisation('o-1')).toBe('Gemeente A')
		expect(findOrganisation).toHaveBeenCalledWith(list, 'o-1')
		expect(fetchOrganisations).toHaveBeenCalled()
	})

	it('says Unknown Organization when no organisation matches', () => {
		findOrganisation.mockReturnValue(null)

		expect(CATALOG_FORMATTERS.catalogOrganisation('o-9')).toBe('Unknown Organization')
	})
})
