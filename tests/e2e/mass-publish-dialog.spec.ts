/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The mass publish dialog on the Publications table: an editor selects rows
 * and chooses Publish.
 *
 * WHAT THIS SPEC IS LOOKING FOR. The dialog lists the selection and lets an
 * item be taken out of it, counts the publications that are already published
 * as skipped, and offers no past day when the editor publishes later.
 *
 * @e2e retrofit-2026-05-26-mass-object-actions::item-can-be-removed
 * @e2e retrofit-2026-05-26-mass-object-actions::already-published-objects-are-counted
 * @e2e retrofit-2026-05-26-mass-object-actions::past-date-rejected
 */
import type { Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'
import { publicationCatalog } from './publication-catalog.ts'
import { APP, dismissOverlays } from './spec-coverage/_nav.ts'
import { Fixtures, REG_PUBLICATION } from './workflows/_fixtures.ts'

test.describe('Mass publish dialog', () => {
	const fx = new Fixtures()
	let path = ''
	let draftOne = ''
	let draftTwo = ''
	let live = ''

	test.beforeAll(async ({ request }) => {
		await fx.init()
		path = (await publicationCatalog(request, `${fx.prefix}-mass`)).path
		const one = await fx.createPublication('mass one', {}, REG_PUBLICATION)
		const two = await fx.createPublication('mass two', {}, REG_PUBLICATION)
		const published = await fx.createPublication(
			'mass live',
			{ status: 'published', publicationDate: '2026-01-05T09:00:00+00:00' },
			REG_PUBLICATION,
		)
		draftOne = String(one.raw?.title)
		draftTwo = String(two.raw?.title)
		live = String(published.raw?.title)
	})

	test.afterAll(async () => {
		await fx.cleanupAll()
		await fx.dispose()
	})

	/**
	 * Select the named rows on the table and open the Publish dialog.
	 *
	 * @param page The page.
	 * @param titles The rows to select.
	 */
	async function openPublish(page: Page, titles: string[]) {
		await page.goto(`${APP}${path}&_search=${encodeURIComponent(fx.prefix)}`)
		await dismissOverlays(page)
		for (const title of titles) {
			const row = page.locator('main tbody tr').filter({ hasText: title })
			await expect(row).toBeVisible({ timeout: 30_000 })
			await row.locator('input[type="checkbox"]').check({ force: true })
		}
		await page.getByRole('button', { name: 'Publish', exact: true }).click()
		const dialog = page.getByRole('dialog')
		await expect(dialog).toBeVisible()
		return dialog
	}

	test('an item can be removed from the selection', async ({ page }) => {
		const dialog = await openPublish(page, [draftOne, draftTwo])
		await expect(dialog).toContainText(draftOne)
		await expect(dialog).toContainText(draftTwo)
		await expect(
			dialog.getByRole('heading', { name: 'Publish 2 publications' }),
		).toBeVisible()

		await dialog.getByRole('button', { name: `Remove ${draftTwo}` }).click()

		await expect(dialog).not.toContainText(draftTwo)
		await expect(dialog).toContainText(draftOne)
		await expect(
			dialog.getByRole('heading', { name: 'Publish publication' }),
		).toBeVisible()
	})

	test('already-published publications are counted as skipped', async ({
		page,
	}) => {
		const dialog = await openPublish(page, [draftOne, live])
		await expect(dialog).toContainText(
			'1 of the selected publications is already published and will be skipped.',
		)
	})

	test('a past day cannot be chosen when publishing later', async ({ page }) => {
		const dialog = await openPublish(page, [draftOne])
		await dialog.locator('input[role="combobox"]').click()
		await page.getByRole('option', { name: 'Publish later' }).click()
		await dialog.locator('input[data-test-id="dp-input"]').click()

		// The picker greys out the days before today and leaves today's and later days alone.
		const disabled = page.locator('.dp__calendar .dp__cell_disabled')
		await expect(disabled.first()).toBeVisible()
		const today = page.locator('.dp__calendar .dp__today').first()
		await expect(today).toBeVisible()
		await expect(
			page.locator('.dp__calendar .dp__cell_disabled .dp__today'),
		).toHaveCount(0)
		const yesterday = new Date(Date.now() - 86_400_000)
		if (yesterday.getMonth() === new Date().getMonth()) {
			await expect(
				page
					.locator('.dp__calendar .dp__cell_disabled')
					.filter({ hasText: new RegExp(`^${yesterday.getDate()}$`) }),
			).toHaveCount(1)
		}
	})
})
