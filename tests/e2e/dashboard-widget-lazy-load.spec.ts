/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A Dashboard without OpenCatalogi widgets loads none of their code (DSH).
 *
 * Nextcloud runs every enabled widget's script on every Dashboard load. The
 * OpenCatalogi script only registers the widget ids; Vue, the shared
 * nextcloud-vue chunk and the library stylesheet load when a widget is drawn.
 *
 * @e2e dashboard::no-opencatalogi-widget-on-the-layout
 * @e2e dashboard::an-opencatalogi-widget-on-the-layout
 */
import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'

/** Requests that belong to the widgets' deferred code. */
const HEAVY = [
	'opencatalogi-dashboard-widgets-app.js',
	'opencatalogi-shared-nc-vue.js',
	'opencatalogi-shared-vendor.js',
	'/opencatalogi/css/nextcloud-vue.css',
]

/**
 * Save the signed-in user's Dashboard layout.
 *
 * @param admin The signed-in request context.
 * @param layout The widget ids, in order.
 */
async function saveLayout(admin: APIRequestContext, layout: string[]) {
	const res = await admin.post(
		'/ocs/v2.php/apps/dashboard/api/v3/layout?format=json',
		{
			headers: { 'OCS-APIRequest': 'true' },
			form: { 'layout[]': layout },
		},
	)
	expect(res.ok(), 'the dashboard layout saves').toBe(true)
}

/**
 * Open the Dashboard and return the URLs of the heavy OpenCatalogi assets it requested.
 *
 * @param page The page.
 * @param ready A locator that is visible when the Dashboard has drawn.
 */
async function heavyRequests(page: Page, ready: () => ReturnType<Page['locator']>) {
	const seen: string[] = []
	page.on('request', (request) => {
		const url = request.url()
		if (HEAVY.some((part) => url.includes(part))) {
			seen.push(url)
		}
	})
	await page.goto('/index.php/apps/dashboard/', { waitUntil: 'domcontentloaded' })
	await expect(ready()).toBeVisible({ timeout: 30_000 })
	// Give a deferred import the time it would need to start. Not
	// `networkidle`: Nextcloud's notification poll keeps the network busy,
	// so it never settles (ADR-074 rule 4).
	await page.waitForLoadState('load')
	await page.waitForTimeout(3_000)
	return seen
}

test.describe('Dashboard: OpenCatalogi widgets load on demand', () => {
	test('no OpenCatalogi widget on the layout', async ({
		page,
		request: admin,
	}) => {
		await saveLayout(admin, ['status'])
		const seen = await heavyRequests(page, () => page.locator('#app-dashboard'))

		expect(seen, 'no OpenCatalogi library code is requested').toEqual([])
		await expect(
			page.locator('.panel').filter({ hasText: 'Draft publications' }),
		).toHaveCount(0)
	})

	test('an OpenCatalogi widget on the layout', async ({
		page,
		request: admin,
	}) => {
		await saveLayout(admin, ['opencatalogi_catalogi_widget'])
		const seen = await heavyRequests(page, () => page.locator('.panel').first())

		expect(
			seen.some((url) =>
				url.includes('opencatalogi-dashboard-widgets-app.js'),
			),
			'the widgets module loads',
		).toBe(true)
		const sheets = page.locator(
			'link[rel="stylesheet"][href*="/opencatalogi/css/nextcloud-vue.css"]',
		)
		await expect(
			sheets,
			'the library stylesheet is linked exactly once',
		).toHaveCount(1)
		await expect(
			page.locator('.panel').filter({ hasText: 'Catalogi Overview' }),
			'the widget is drawn in its panel',
		).toBeVisible()
	})
})
