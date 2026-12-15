/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The mass lock dialog on the Publications table: an editor selects rows,
 * chooses More > Lock and confirms.
 *
 * WHAT THIS SPEC IS LOOKING FOR. The dialog names the number of selected
 * publications, and after the confirmation every selected publication is
 * locked in OpenRegister while one that was not selected is left alone.
 * The stored objects are read back, so a dialog that closes without locking
 * fails.
 *
 * @e2e retrofit-2026-05-26-mass-object-actions::lock-applies-to-selection
 */
import { expect, test } from './authenticated-request.ts'
import { publicationCatalog } from './publication-catalog.ts'
import { APP, dismissOverlays } from './spec-coverage/_nav.ts'
import {
	Fixtures,
	REG_PUBLICATION,
	SCHEMA_PUBLICATION,
} from './workflows/_fixtures.ts'

const OR_API = '/index.php/apps/openregister/api'

test.describe('Mass lock dialog', () => {
	const fx = new Fixtures()

	test.beforeAll(async () => {
		await fx.init()
	})

	test.afterAll(async () => {
		await fx.cleanupAll()
		await fx.dispose()
	})

	test('lock applies to every selected publication', async ({
		page,
		request,
	}) => {
		const path = (await publicationCatalog(request, `${fx.prefix}-lock`)).path
		const one = await fx.createPublication('lock one', {}, REG_PUBLICATION)
		const two = await fx.createPublication('lock two', {}, REG_PUBLICATION)
		const left = await fx.createPublication('lock left', {}, REG_PUBLICATION)

		/**
		 * Whether OpenRegister holds a lock on the publication.
		 *
		 * @param id The object id.
		 */
		async function isLocked(id: string): Promise<boolean> {
			const res = await request.get(
				`${OR_API}/objects/${REG_PUBLICATION}/${SCHEMA_PUBLICATION}/${id}`,
			)
			expect(res.ok(), `reading ${id}`).toBe(true)
			const body = await res.json()
			const locked = body?.['@self']?.locked ?? body?.locked
			return Boolean(locked)
		}
		expect(await isLocked(one.id)).toBe(false)

		await page.goto(`${APP}${path}&_search=${encodeURIComponent(fx.prefix)}`)
		await dismissOverlays(page)
		for (const seeded of [one, two]) {
			const row = page
				.locator('main tbody tr')
				.filter({ hasText: String(seeded.raw?.title) })
			await expect(row).toBeVisible({ timeout: 30_000 })
			await row.locator('input[type="checkbox"]').check({ force: true })
		}
		await page.getByRole('button', { name: 'More' }).click()
		await page.getByRole('menuitem', { name: 'Lock', exact: true }).click()

		const dialog = page.getByRole('dialog')
		await expect(
			dialog.getByRole('heading', { name: 'Lock 2 publications' }),
		).toBeVisible()
		await dialog.getByRole('button', { name: 'Lock', exact: true }).click()

		await expect
			.poll(async () => await isLocked(one.id), { timeout: 30_000 })
			.toBe(true)
		expect(await isLocked(two.id)).toBe(true)
		expect(await isLocked(left.id)).toBe(false)
	})
})
