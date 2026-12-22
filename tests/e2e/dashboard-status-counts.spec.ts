/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The dashboard's concept, published and depublished counts follow the
 * lifecycle state of the publications.
 *
 * WHAT THIS SPEC IS LOOKING FOR. After three drafts, one published publication
 * and two whose depublication date has passed are added, the Concept
 * Publications, Published and Depublished blocks show their old count plus
 * three, one and two. A dashboard that counts every publication in one block,
 * or shows one state's number in another state's block, fails.
 *
 * @e2e retrofit-2026-05-26-dashboard-widgets::counts-derived-from-publications
 */
import type { Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'
import { APP, dismissOverlays } from './spec-coverage/_nav.ts'
import { Fixtures, REG_PUBLICATION } from './workflows/_fixtures.ts'

const BLOCKS = ['Concept Publications', 'Published', 'Depublished'] as const

/**
 * The count a dashboard block shows.
 *
 * @param page The dashboard page.
 * @param title The block title.
 */
async function blockCount(page: Page, title: string): Promise<number> {
	const block = page
		.locator('.cn-stats-block')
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

/**
 * Every status block's count, by title.
 *
 * @param page The page.
 */
async function counts(page: Page): Promise<Record<string, number>> {
	await page.goto(`${APP}/`)
	await dismissOverlays(page)
	const result: Record<string, number> = {}
	for (const title of BLOCKS) {
		result[title] = await blockCount(page, title)
	}
	return result
}

test.describe('Dashboard status counts', () => {
	const fx = new Fixtures()

	test.beforeAll(async () => {
		await fx.init()
	})

	test.afterAll(async () => {
		await fx.cleanupAll()
		await fx.dispose()
	})

	// @e2e retrofit-2026-05-26-dashboard-widgets::counts-derived-from-publications
	test('Counts derived from publications', async ({ page }) => {
		const before = await counts(page)

		for (const name of [
			'count draft one',
			'count draft two',
			'count draft three',
		]) {
			await fx.createPublication(name, {}, REG_PUBLICATION)
		}
		await fx.createPublication(
			'count published',
			{ status: 'published' },
			REG_PUBLICATION,
		)
		// Depublished is not a stored state: a publication whose
		// depublicationDate has passed counts as depublished.
		const day = 24 * 60 * 60 * 1000
		for (const name of ['count depublished one', 'count depublished two']) {
			await fx.createPublication(
				name,
				{
					status: 'published',
					publicationDate: new Date(Date.now() - 2 * day).toISOString(),
					depublicationDate: new Date(Date.now() - day).toISOString(),
				},
				REG_PUBLICATION,
			)
		}

		await expect
			.poll(async () => await counts(page), { timeout: 60_000 })
			.toEqual({
				'Concept Publications': before['Concept Publications'] + 3,
				Published: before.Published + 1,
				Depublished: before.Depublished + 2,
			})
	})
})
