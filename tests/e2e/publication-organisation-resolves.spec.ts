/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A publication's `organization` holds the uuid of a shared organisation, and
 * reading the publication with that property extended inlines the
 * organisation's identity from OpenRegister (REQ-SHO-101).
 *
 * THE FIXTURE. One organisation created through OpenRegister's organisation
 * API (it cannot be deleted, the suite's account leaves it) and one draft
 * publication that names it, deleted afterwards.
 *
 * @e2e shared-organisation::a-publications-organisation-resolves-to-the-shared-record
 */
import { expect, test } from './authenticated-request.ts'

const OR_API = '/index.php/apps/openregister/api'
const OBJECTS = `${OR_API}/objects/publication/publication`

const RUN = `por-${Date.now()}`
const NAME = `Gemeente Oostdrecht ${RUN}`

test.describe('A publication names a shared organisation', () => {
	let organisationId = ''
	let publicationId = ''

	test.afterAll(async ({ request: admin }) => {
		if (publicationId !== '') {
			await admin.delete(`${OBJECTS}/${publicationId}`).catch(() => undefined)
		}
		if (organisationId !== '') {
			await admin
				.post(`${OR_API}/organisations/${organisationId}/leave`, {
					data: {},
				})
				.catch(() => undefined)
		}
	})

	test('extending the property inlines the shared organisation', async ({
		request: admin,
	}) => {
		const created = await admin.post(`${OR_API}/organisations`, {
			data: {
				name: NAME,
				description: 'E2E organisation for the resolve check',
			},
		})
		expect(created.ok(), await created.text()).toBe(true)
		const body = await created.json()
		organisationId = String((body.organisation ?? body).uuid)
		expect(organisationId).not.toBe('')

		const publication = await admin.post(OBJECTS, {
			data: {
				title: `E2E publication ${RUN}`,
				summary: 'Names a shared organisation.',
				organization: organisationId,
			},
		})
		expect(publication.ok(), await publication.text()).toBe(true)
		const saved = await publication.json()
		publicationId = String(saved?.id ?? saved?.['@self']?.id ?? '')
		expect(publicationId).not.toBe('')
		expect(saved.organization, 'the property holds the uuid').toBe(
			organisationId,
		)

		const read = await admin.get(`${OBJECTS}/${publicationId}`, {
			params: { _extend: 'organization' },
		})
		expect(read.ok(), await read.text()).toBe(true)
		const extended = await read.json()
		expect(
			typeof extended.organization,
			'the uuid is replaced by the organisation',
		).toBe('object')
		expect(JSON.stringify(extended.organization)).toContain(NAME)
	})
})
