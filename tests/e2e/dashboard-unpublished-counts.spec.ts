/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The unpublished dashboard widgets read their total from the overview endpoint
 * (DSH-011), they never page a full object collection to count client-side.
 *
 * @e2e dashboard::unpublished-widgets-render-their-counts
 */
import type { Request } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'
import { publicationCatalog } from './publication-catalog.ts'
import { Fixtures, REG_PUBLICATION } from './workflows/_fixtures.ts'

const OVERVIEW = '/index.php/apps/opencatalogi/api/dashboard/unpublished'

test.describe('Dashboard: unpublished widgets render their counts', () => {
	const fx = new Fixtures()

	test.beforeAll(async () => {
		await fx.init()
	})

	test.afterAll(async () => {
		await fx.cleanupAll()
		await fx.dispose()
	})

	test('three publications with no publication date add three to the total', async ({
		request: admin,
		page,
	}) => {
		await publicationCatalog(admin, 'e2e-dash-counts')
		const before = await (
			await admin.get(`${OVERVIEW}?kind=publications`, {
				headers: { 'OCS-APIRequest': 'true' },
			})
		).json()

		const titles: string[] = []
		for (const name of ['dash-count-1', 'dash-count-2', 'dash-count-3']) {
			const draft = await fx.createPublication(name, {}, REG_PUBLICATION)
			titles.push(String(draft.raw?.title ?? ''))
		}
		expect(titles.every((title) => title !== '')).toBe(true)

		const after = await (
			await admin.get(`${OVERVIEW}?kind=publications&limit=50`, {
				headers: { 'OCS-APIRequest': 'true' },
			})
		).json()
		expect(after.total).toBe(before.total + 3)
		// The total counts the rows the user can read, it is not a separate figure.
		expect(after.total).toBe(after.items.length)

		// The widget loads its list from the overview endpoint and nothing else:
		// no request reads an object collection to count it in the browser.
		const requests: string[] = []
		page.on('request', (request: Request) => requests.push(request.url()))
		await admin.post('/ocs/v2.php/apps/dashboard/api/v3/layout?format=json', {
			headers: { 'OCS-APIRequest': 'true' },
			form: {
				'layout[]': [
					'opencatalogi_unpublished_publications_widget',
					'opencatalogi_unpublished_attachments_widget',
				],
			},
		})
		await page.goto('/index.php/apps/dashboard/', {
			waitUntil: 'domcontentloaded',
		})
		const widget = page
			.locator('.panel')
			.filter({ hasText: 'Draft publications' })
			.first()
		await expect(widget).toBeVisible({ timeout: 30_000 })
		for (const title of titles) {
			await expect(widget.getByText(title, { exact: true })).toBeVisible({
				timeout: 30_000,
			})
		}
		expect(
			requests.some((url) => url.includes('/dashboard/unpublished')),
			'the widget reads the overview endpoint',
		).toBe(true)
		expect(
			requests.filter((url) =>
				/\/apps\/openregister\/api\/(v1\/)?objects\//.test(url),
			),
			'no widget fetches an object collection',
		).toEqual([])
	})
})
