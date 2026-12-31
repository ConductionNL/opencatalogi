/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A catalog's organisation comes from OpenRegister's Organisation API
 * (openregister consolidate-organisation-on-or, task 5.2). Only the HTTP
 * client is mocked.
 *
 * @spec openspec/changes/organisations-from-openregister/specs/catalogs/spec.md#requirement-a-catalog-names-its-organisation-from-openregister
 */
import axios from '@nextcloud/axios'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
	fetchOrganisations,
	findOrganisation,
	organisationKey,
	organisationOption,
	organisations,
} from '../../src/services/organisations.js'

vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => null }))

const GEMEENTE = {
	id: 7,
	uuid: 'a1b2-uuid',
	slug: 'gemeente-noorderwaard',
	name: 'Gemeente Noorderwaard',
}
const PROVINCIE = {
	id: 8,
	uuid: 'c3d4-uuid',
	slug: 'provincie',
	name: 'Provincie Zuid',
}

afterEach(() => {
	vi.restoreAllMocks()
})

describe('organisations from OpenRegister', () => {
	it('reads them from the Organisation API, once, and keeps the list', async () => {
		const get = vi
			.spyOn(axios, 'get')
			.mockResolvedValue({
				data: { organisations: [GEMEENTE, PROVINCIE], count: 2 },
			})

		await expect(fetchOrganisations({ force: true })).resolves.toEqual([
			GEMEENTE,
			PROVINCIE,
		])
		expect(get).toHaveBeenCalledWith(
			'/index.php/apps/openregister/api/organisations/search',
			{ params: { _limit: 100, _offset: 0 } },
		)
		expect(organisations()).toEqual([GEMEENTE, PROVINCIE])

		await fetchOrganisations()
		expect(get).toHaveBeenCalledTimes(1)
	})

	it('leaves the list empty when the read fails or answers no list', async () => {
		vi.spyOn(axios, 'get').mockRejectedValueOnce(new Error('503'))
		await expect(fetchOrganisations({ force: true })).resolves.toEqual([])

		vi.spyOn(axios, 'get').mockResolvedValueOnce({ data: { message: 'nope' } })
		await expect(fetchOrganisations({ force: true })).resolves.toEqual([])
	})

	it('shares one request between callers that ask at the same time', async () => {
		const get = vi
			.spyOn(axios, 'get')
			.mockResolvedValue({ data: { organisations: [GEMEENTE] } })

		const [one, two] = await Promise.all([
			fetchOrganisations({ force: true }),
			fetchOrganisations({ force: true }),
		])

		expect(get).toHaveBeenCalledTimes(1)
		expect(one).toEqual([GEMEENTE])
		expect(two).toEqual([GEMEENTE])
	})

	it('finds the organisation a catalog stores by its uuid, or by its id', () => {
		const list = [GEMEENTE, PROVINCIE]

		expect(findOrganisation(list, 'c3d4-uuid')).toBe(PROVINCIE)
		expect(findOrganisation(list, 7)).toBe(GEMEENTE)
		expect(findOrganisation(list, 'unknown')).toBeNull()
		expect(findOrganisation(list, '')).toBeNull()
		expect(findOrganisation(list, null)).toBeNull()
	})

	it('offers an organisation by its uuid and its name', () => {
		expect(organisationOption(GEMEENTE)).toEqual({
			id: 'a1b2-uuid',
			label: 'Gemeente Noorderwaard',
		})
		expect(organisationOption({ id: 9 })).toEqual({ id: '9', label: '9' })
		expect(organisationKey(null)).toBe('')
	})
})
