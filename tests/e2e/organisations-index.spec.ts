/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Organizations index lists the shared organisations OpenRegister holds
 * and offers no delete action (REQ-SHO-101).
 *
 * THE FIXTURE. Two organisations created through OpenRegister's organisation
 * API. Neither the projection nor that API deletes an organisation, so the
 * suite's account leaves them afterwards, as organisations-page.spec.ts does.
 *
 * @e2e shared-organisation::the-index-lists-the-shared-organisations
 */
import { expect, test } from './authenticated-request.ts'
import { dismissOverlays } from './spec-coverage/_nav.ts'
import { rowByTitle, waitIndexBody } from './workflows/_crud.ts'

const APP = '/index.php/apps/opencatalogi'
const OR_API = '/index.php/apps/openregister/api'

const RUN = `shi-${Date.now()}`
const NAMES = [`Gemeente Noorddrecht ${RUN}`, `Waterschap Zuiddrecht ${RUN}`]

test.describe('Organizations: the index', () => {
	const uuids: string[] = []

	test.beforeAll(async ({ request: admin }) => {
		for (const name of NAMES) {
			const created = await admin.post(`${OR_API}/organisations`, {
				data: { name, description: 'E2E organisation for the index list' },
			})
			expect(created.ok(), await created.text()).toBe(true)
			const body = await created.json()
			const organisation = body.organisation ?? body
			uuids.push(String(organisation.uuid ?? organisation.id))
		}
	})

	test.afterAll(async ({ request: admin }) => {
		for (const uuid of uuids) {
			await admin
				.post(`${OR_API}/organisations/${uuid}/leave`, { data: {} })
				.catch(() => undefined)
		}
	})

	test('both organisations are listed and no delete action is offered', async ({
		page,
	}) => {
		await page.goto(`${APP}/organizations`)
		await dismissOverlays(page)
		await waitIndexBody(page)

		for (const name of NAMES) {
			await expect(rowByTitle(page, name)).toBeVisible({ timeout: 20000 })
		}

		const row = rowByTitle(page, NAMES[0])
		const trigger = row.locator('[data-testid="cn-row-actions"] button').first()
		if ((await trigger.count()) > 0) {
			await trigger.click()
			await expect(page.getByRole('menu').first()).toBeVisible()
		}
		// Nothing on the page, in the open menu or on the row, offers a delete.
		await expect(
			page.getByText(/^(delete|verwijderen)$/i),
			'no delete action',
		).toHaveCount(0)
	})
})
