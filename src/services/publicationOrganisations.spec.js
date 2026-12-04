/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for `publicationOrganisations.js`: the publication form offers
 * the user's own organisations, or every organisation to an administrator
 * (REQ-SHO-102).
 */

import {
	fetchPublicationOrganisations,
	organisationOptions,
} from './publicationOrganisations.js'

jest.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'token' }))
jest.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))

/**
 * A fetch answer carrying a JSON body.
 *
 * @param {object} body The body.
 * @return {object} The answer.
 */
function answer(body) {
	return { ok: true, status: 200, json: async () => body }
}

/**
 * The paths fetch was called with, in order.
 *
 * @return {Array<string>} The paths.
 */
function calledPaths() {
	return global.fetch.mock.calls.map((call) => call[0])
}

const MUNICIPALITY = { uuid: 'u-1', name: 'Gemeente Voorbeeld' }
const AGENCY = { uuid: 'u-2', name: 'Omgevingsdienst Voorbeeld' }
const UNRELATED = { uuid: 'u-3', name: 'Archief Elders' }

describe('publicationOrganisations', () => {
	beforeEach(() => {
		global.fetch = jest.fn()
	})

	it('turns organisations into uuid options sorted by name, without blanks or repeats', () => {
		expect(
			organisationOptions([AGENCY, MUNICIPALITY, { name: 'no uuid' }, AGENCY]),
		).toEqual([
			{ id: 'u-1', label: 'Gemeente Voorbeeld' },
			{ id: 'u-2', label: 'Omgevingsdienst Voorbeeld' },
		])
		expect(organisationOptions(undefined)).toEqual([])
		expect(organisationOptions([{ uuid: 'u-9' }])).toEqual([
			{ id: 'u-9', label: 'u-9' },
		])
	})

	it('offers a member only the organisations the member belongs to', async () => {
		global.fetch.mockResolvedValue(
			answer({
				total: 2,
				active: MUNICIPALITY,
				results: [MUNICIPALITY, AGENCY],
			}),
		)

		const options = await fetchPublicationOrganisations(false)

		expect(calledPaths()).toEqual(['/apps/openregister/api/organisations'])
		expect(global.fetch.mock.calls[0][1].headers.requesttoken).toBe('token')
		expect(options.map((o) => o.label)).toEqual([
			'Gemeente Voorbeeld',
			'Omgevingsdienst Voorbeeld',
		])
		expect(options.map((o) => o.label)).not.toContain(UNRELATED.name)
	})

	it('offers an administrator every organisation, reading every page', async () => {
		const first = Array.from({ length: 100 }, (_, i) => ({
			uuid: `p-${String(i).padStart(3, '0')}`,
			name: `Org ${String(i).padStart(3, '0')}`,
		}))
		global.fetch
			.mockResolvedValueOnce(answer({ organisations: first }))
			.mockResolvedValueOnce(answer({ organisations: [UNRELATED] }))

		const options = await fetchPublicationOrganisations(true)

		expect(calledPaths()).toEqual([
			'/apps/openregister/api/organisations/search?_limit=100&_offset=0',
			'/apps/openregister/api/organisations/search?_limit=100&_offset=100',
		])
		expect(options).toHaveLength(101)
		expect(options[0]).toEqual({ id: 'u-3', label: 'Archief Elders' })
	})

	it('offers nothing when the read fails, never every organisation', async () => {
		global.fetch.mockResolvedValue({
			ok: false,
			status: 500,
			json: async () => ({}),
		})
		await expect(fetchPublicationOrganisations(false)).resolves.toEqual([])

		global.fetch.mockRejectedValue(new Error('offline'))
		await expect(fetchPublicationOrganisations(true)).resolves.toEqual([])
	})
})
