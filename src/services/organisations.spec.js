/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/organisations-from-openregister/specs/catalogs/spec.md#requirement-a-catalog-names-its-organisation-from-openregister
 */

import axios from '@nextcloud/axios'
import { fetchOrganisations, findOrganisation } from './organisations.js'

jest.mock('@nextcloud/axios', () => ({ get: jest.fn() }))
jest.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))

const get = axios.get

function make (from, count) {
  return Array.from({ length: count }, (_, i) => ({ uuid: `org-${from + i}`, name: `Org ${from + i}` }))
}

describe('fetchOrganisations', () => {
	beforeEach(() => {
		get.mockReset()
	})

	it('reads a second page when the first is full, so the 150th organisation is found', async () => {
		get.mockImplementation((url, { params }) =>
			Promise.resolve({ data: { organisations: params._offset === 0 ? make(1, 100) : make(101, 50) } }),
		)

		const list = await fetchOrganisations({ force: true })

		expect(list).toHaveLength(150)
		expect(get).toHaveBeenCalledTimes(2)
		expect(get.mock.calls[1][1].params).toEqual({ _limit: 100, _offset: 100 })
		expect(findOrganisation(list, 'org-150')?.name).toBe('Org 150')
	})

	it('stops after a short first page', async () => {
		get.mockResolvedValue({ data: { organisations: make(1, 3) } })

		const list = await fetchOrganisations({ force: true })

		expect(list).toHaveLength(3)
		expect(get).toHaveBeenCalledTimes(1)
	})

	it('keeps the first page when the second fails', async () => {
		get.mockImplementation((url, { params }) =>
			params._offset === 0
				? Promise.resolve({ data: { organisations: make(1, 100) } })
				: Promise.reject(new Error('down')),
		)

		const list = await fetchOrganisations({ force: true })

		expect(list).toHaveLength(100)
	})
})
