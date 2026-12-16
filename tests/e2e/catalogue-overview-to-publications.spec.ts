/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * From the catalogues overview to one catalogue's publications.
 *
 * WHAT THIS SPEC IS LOOKING FOR. Choosing View on a catalogue row opens that
 * catalogue's detail page, and View Publications lists the publications of that
 * catalogue's register and schema: a publication seeded into the publication
 * register is listed under the Publications catalogue and not under a catalogue on another schema.
 *
 * @e2e retrofit-2026-05-26-catalog-management::open-a-catalogues-publications-from-the-overview
 */
import type { Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'
import { publicationScope } from './publication-catalog.ts'
import { APP, dismissOverlays } from './spec-coverage/_nav.ts'

const OR_API = '/index.php/apps/openregister/api'
const RUN_ID = `cop-${Date.now()}`

/**
 * Open a catalogue's detail page from the overview.
 *
 * @param page The page.
 * @param title The catalogue title.
 */
async function openCatalogue(page: Page, title: string): Promise<void> {
	await page.goto(`${APP}/catalogi`)
	await dismissOverlays(page)
	const row = page.locator('main tbody tr').filter({ hasText: title }).first()
	await expect(row).toBeVisible({ timeout: 30_000 })
	await row.getByRole('button').last().click()
	await page.getByRole('menuitem', { name: 'View', exact: true }).click()
	await expect(page).toHaveURL(/\/catalogi\/[0-9a-f-]{36}/)
	await expect(page.locator('main').getByText(title).first()).toBeVisible()
}

test.describe('Catalogues overview', () => {
	let id = ''
	let scope = { register: 0, schema: 0 }
	const title = `${RUN_ID} publication`

	test.beforeAll(async ({ request }) => {
		scope = await publicationScope(request)
		const res = await request.post(
			`${OR_API}/objects/${scope.register}/${scope.schema}`,
			{ data: { title, summary: 'Overview fixture' } },
		)
		expect(res.ok(), 'seed publication').toBe(true)
		id = String((await res.json()).id)
	})

	test.afterAll(async ({ request }) => {
		await request.delete(
			`${OR_API}/objects/${scope.register}/${scope.schema}/${id}`,
		)
	})

	test("a catalogue's publications open from the overview and stay in its register and schema", async ({
		page,
	}) => {
		await openCatalogue(page, 'Publications')
		await page
			.getByRole('button', { name: 'View Publications' })
			.or(page.getByRole('link', { name: 'View Publications' }))
			.first()
			.click()
		await expect(page).toHaveURL(/\/publications\/publications/)
		await expect(
			page.locator('main tbody tr').filter({ hasText: title }),
		).toBeVisible({ timeout: 30_000 })

		await openCatalogue(page, 'Componenten')
		await page
			.getByRole('button', { name: 'View Publications' })
			.or(page.getByRole('link', { name: 'View Publications' }))
			.first()
			.click()
		await expect(page).toHaveURL(/\/publications\/componenten/)
		await expect(page.locator('main')).toContainText(
			/Showing \d+ of \d+|No publications/,
			{ timeout: 30_000 },
		)
		await expect(
			page.locator('main tbody tr').filter({ hasText: title }),
		).toHaveCount(0)
	})
})
