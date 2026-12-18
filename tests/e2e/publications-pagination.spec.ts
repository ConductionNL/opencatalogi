/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Paging through the Publications list.
 *
 * WHAT THIS SPEC IS LOOKING FOR. With thirty matching publications the list
 * shows twenty rows on "Page 1 of 2"; choosing Next moves to "Page 2 of 2" with
 * the ten rows that were not on the first page, and Previous goes back.
 *
 * @e2e retrofit-2026-05-26-object-table-listing::page-change-emitted
 */
import type { Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'
import { publicationCatalog, publicationScope } from './publication-catalog.ts'
import { APP, dismissOverlays } from './spec-coverage/_nav.ts'

const OR_API = '/index.php/apps/openregister/api'
const RUN_ID = `pgn-${Date.now()}`

/**
 * The titles of the rows on the current page.
 *
 * @param page The page.
 */
async function rowTitles(page: Page): Promise<string[]> {
	const text = await page.locator('main tbody tr').allInnerTexts()
	return text
		.map((row) => row.match(new RegExp(`${RUN_ID} row \\d+`))?.[0] ?? '')
		.filter(Boolean)
}

test.describe('Publications pagination', () => {
	const created: string[] = []
	let scope = { register: 0, schema: 0 }
	let path = ''

	test.beforeAll(async ({ request }) => {
		test.setTimeout(180_000)
		scope = await publicationScope(request)
		path = (await publicationCatalog(request, RUN_ID)).path
		for (let n = 1; n <= 30; n++) {
			const res = await request.post(
				`${OR_API}/objects/${scope.register}/${scope.schema}`,
				{ data: { title: `${RUN_ID} row ${String(n).padStart(2, '0')}` } },
			)
			expect(res.ok(), `seed row ${n}`).toBe(true)
			created.push(String((await res.json()).id))
		}
	})

	test.afterAll(async ({ request }) => {
		test.setTimeout(180_000)
		for (const id of created) {
			await request.delete(
				`${OR_API}/objects/${scope.register}/${scope.schema}/${id}`,
			)
		}
	})

	test('the next page shows the rows the first page did not', async ({ page }) => {
		await page.goto(`${APP}${path}&_search=${encodeURIComponent(RUN_ID)}`)
		await dismissOverlays(page)
		const pager = page.locator('main [class*="pagination"]').first()
		await expect(pager).toContainText('Page 1 of 2', { timeout: 30_000 })
		await expect(page.locator('main tbody tr')).toHaveCount(20)
		const first = await rowTitles(page)
		expect(first).toHaveLength(20)

		await pager.getByRole('button', { name: 'Next' }).click()
		await expect(pager).toContainText('Page 2 of 2')
		await expect(page.locator('main tbody tr')).toHaveCount(10)
		const second = await rowTitles(page)
		expect(second).toHaveLength(10)
		expect(second.filter((title) => first.includes(title))).toEqual([])

		await pager.getByRole('button', { name: 'Previous' }).click()
		await expect(pager).toContainText('Page 1 of 2')
		expect(await rowTitles(page)).toEqual(first)
	})
})
