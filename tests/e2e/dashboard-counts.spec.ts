/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The dashboard's headline counts follow the data.
 *
 * WHAT THIS SPEC IS LOOKING FOR. The Publications block on the dashboard shows
 * the number of publications that exist: after two publications are added it
 * shows its old count plus two, and after one is removed the count drops by one.
 *
 * @e2e dashboard::an-officer-opens-the-dashboard
 */
import type { Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'
import { publicationScope } from './publication-catalog.ts'
import { APP, dismissOverlays } from './spec-coverage/_nav.ts'

const OR_API = '/index.php/apps/openregister/api'
const RUN_ID = `dc-${Date.now()}`

/**
 * The count a dashboard block shows.
 *
 * @param page The dashboard page.
 * @param title The block title.
 */
async function blockCount(page: Page, title: string): Promise<number> {
	const block = page
		.locator('.cn-stats-block, [class*="stats-block"]')
		.filter({ has: page.getByText(title, { exact: true }) })
		.first()
	await expect(block).toBeVisible({ timeout: 30_000 })
	await expect
		.poll(async () => /\d/.test((await block.textContent()) ?? ''), {
			timeout: 30_000,
		})
		.toBe(true)
	return Number(
		((await block.textContent()) ?? '')
			.replace(/\D+/g, ' ')
			.trim()
			.split(' ')[0],
	)
}

test.describe('Dashboard counts', () => {
	const created: string[] = []
	let scope = { register: 0, schema: 0 }

	test.beforeAll(async ({ request }) => {
		scope = await publicationScope(request)
	})

	test.afterAll(async ({ request }) => {
		for (const id of created) {
			await request.delete(
				`${OR_API}/objects/${scope.register}/${scope.schema}/${id}`,
			)
		}
	})

	test('the blocks show the publications that exist', async ({
		page,
		request,
	}) => {
		await page.goto(`${APP}/`)
		await dismissOverlays(page)
		const before = await blockCount(page, 'Publications')

		for (const n of [1, 2]) {
			const res = await request.post(
				`${OR_API}/objects/${scope.register}/${scope.schema}`,
				{
					data: {
						title: `${RUN_ID} publication ${n}`,
						summary: 'Count fixture',
					},
				},
			)
			expect(res.ok(), 'seed publication').toBe(true)
			created.push(String((await res.json()).id))
		}

		await page.goto(`${APP}/`)
		await dismissOverlays(page)
		await expect
			.poll(async () => blockCount(page, 'Publications'), { timeout: 30_000 })
			.toBe(before + 2)

		const id = created.pop() as string
		await request.delete(
			`${OR_API}/objects/${scope.register}/${scope.schema}/${id}`,
		)
		await page.goto(`${APP}/`)
		await dismissOverlays(page)
		await expect
			.poll(async () => blockCount(page, 'Publications'), { timeout: 30_000 })
			.toBe(before + 1)
	})
})
