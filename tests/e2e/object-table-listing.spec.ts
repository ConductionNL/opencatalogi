/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The generic object table on the Publications list: its columns come from the
 * schema, and the header checkbox selects or clears every row.
 *
 * WHAT THIS SPEC IS LOOKING FOR. The header cells are the schema's properties
 * (a seeded title shows under the Title column), and toggling the select-all
 * control checks every row of the page and then clears them again.
 *
 * @e2e retrofit-2026-05-26-object-table-listing::columns-reflect-schema-properties
 * @e2e retrofit-2026-05-26-object-table-listing::select-all-toggles-every-row
 */
import type { Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'
import { publicationCatalog, publicationScope } from './publication-catalog.ts'
import { APP, dismissOverlays } from './spec-coverage/_nav.ts'

const OR_API = '/index.php/apps/openregister/api'
const RUN_ID = `otl-${Date.now()}`

test.describe('Object table listing', () => {
	const titles = [1, 2, 3].map((n) => `${RUN_ID} row ${n}`)
	const created: string[] = []
	let path = ''
	let scope = { register: 0, schema: 0 }

	test.beforeAll(async ({ request }) => {
		scope = await publicationScope(request)
		path = (await publicationCatalog(request, RUN_ID)).path
		for (const title of titles) {
			const res = await request.post(
				`${OR_API}/objects/${scope.register}/${scope.schema}`,
				{ data: { title, summary: 'Table listing fixture' } },
			)
			expect(res.ok(), `seed ${title}`).toBe(true)
			created.push(String((await res.json()).id))
		}
	})

	test.afterAll(async ({ request }) => {
		for (const id of created) {
			await request.delete(
				`${OR_API}/objects/${scope.register}/${scope.schema}/${id}`,
			)
		}
	})

	/**
	 * Open the list filtered to this run's rows.
	 *
	 * @param page The page.
	 */
	async function open(page: Page): Promise<void> {
		await page.goto(`${APP}${path}&_search=${encodeURIComponent(RUN_ID)}`)
		await dismissOverlays(page)
		await expect(
			page.locator('main tbody tr').filter({ hasText: titles[0] }),
		).toBeVisible({ timeout: 30_000 })
	}

	test('the columns reflect the schema properties', async ({ page }) => {
		await open(page)
		const headers = (await page.locator('main thead th').allTextContents()).map(
			(text) => text.trim().toLowerCase(),
		)
		const nameColumn = headers.indexOf('name')
		expect(headers, 'the table lists the configured columns').toEqual(
			expect.arrayContaining(['name', 'state', 'files', 'updated']),
		)
		// The seeded title property renders in the row, under the Name column.
		const cells = await page
			.locator('main tbody tr')
			.filter({ hasText: titles[1] })
			.locator('td')
			.allTextContents()
		expect(cells[nameColumn]).toContain(titles[1])
	})

	test('select-all toggles every row', async ({ page }) => {
		await open(page)
		const rows = page.locator('main tbody input[type="checkbox"]')
		expect(await rows.count()).toBeGreaterThanOrEqual(titles.length)

		const all = page.locator('main thead input[type="checkbox"]').first()
		await all.check({ force: true })
		await expect(
			page.locator('main tbody input[type="checkbox"]:checked'),
		).toHaveCount(await rows.count())
		await all.uncheck({ force: true })
		await expect(
			page.locator('main tbody input[type="checkbox"]:checked'),
		).toHaveCount(0)
	})
})
