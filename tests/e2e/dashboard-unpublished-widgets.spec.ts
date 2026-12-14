/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Draft publications widget (the Unpublished publications dashboard widget) on the Nextcloud dashboard (DSH-011).
 *
 * An editor opens the Nextcloud dashboard and the widget lists what is not yet
 * public: a publication scheduled for next week is in it and a click opens its
 * page, a withdrawn publication is not.
 *
 * @e2e dashboard::a-scheduled-publication-shows-up
 * @e2e dashboard::a-withdrawn-publication-is-not-listed
 */
import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'
import { publicationCatalog } from './publication-catalog.ts'
import { Fixtures, REG_PUBLICATION } from './workflows/_fixtures.ts'

const API_BASE = '/index.php/apps/opencatalogi/api'

/**
 * Open the Nextcloud dashboard and return the Draft publications widget (the Unpublished publications dashboard widget).
 *
 * @param page The page.
 * @param admin The signed-in request context.
 */
async function openWidget(page: Page, admin: APIRequestContext) {
	// The editor has put the widget on their dashboard (the layout a user saves
	// from the dashboard's Customize panel).
	const layout = await admin.post(
		'/ocs/v2.php/apps/dashboard/api/v3/layout?format=json',
		{
			headers: { 'OCS-APIRequest': 'true' },
			form: {
				'layout[]': [
					'opencatalogi_unpublished_publications_widget',
					'opencatalogi_unpublished_attachments_widget',
				],
			},
		},
	)
	expect(layout.ok(), 'the dashboard layout saves').toBe(true)
	await page.goto('/index.php/apps/dashboard/', {
		waitUntil: 'domcontentloaded',
	})
	const widget = page
		.locator('.panel')
		.filter({ hasText: 'Draft publications' })
		.first()
	await expect(widget).toBeVisible({ timeout: 30_000 })
	return widget
}

test.describe('Dashboard: unpublished publications widget', () => {
	const fx = new Fixtures()

	test.beforeAll(async () => {
		await fx.init()
	})

	test.afterAll(async () => {
		await fx.cleanupAll()
		await fx.dispose()
	})

	test('a scheduled publication shows up', async ({
		request: admin,
		page,
	}) => {
		await publicationCatalog(admin, 'e2e-dash-scheduled')
		const nextWeek = new Date(Date.now() + 7 * 86_400_000).toISOString()
		const scheduled = await fx.createPublication(
			'dash-scheduled',
			{ publicationDate: nextWeek },
			REG_PUBLICATION,
		)
		const title = String(scheduled.raw?.title ?? scheduled.raw?.['@self']?.name ?? '')
		expect(title).not.toBe('')

		const widget = await openWidget(page, admin)
		const row = widget.getByText(title, { exact: false }).first()
		await expect(row).toBeVisible({ timeout: 30_000 })

		await row.click()
		await expect(page).toHaveURL(/\/apps\/opencatalogi\/.*publications/, {
			timeout: 30_000,
		})
	})

	test('a withdrawn publication is not listed', async ({
		request: admin,
		page,
	}) => {
		await publicationCatalog(admin, 'e2e-dash-withdrawn')
		const withdrawn = await fx.createPublication(
			'dash-withdrawn',
			{ status: 'published', publicationDate: '2026-01-05T09:00:00+00:00' },
			REG_PUBLICATION,
		)
		const scheduled = await fx.createPublication(
			'dash-withdrawn-control',
			{ publicationDate: new Date(Date.now() + 7 * 86_400_000).toISOString() },
			REG_PUBLICATION,
		)
		const res = await admin.post(
			`${API_BASE}/publications/${withdrawn.id}/withdraw`,
			{ data: { reason: 'Dashboard check', publicReason: 'Withdrawn' } },
		)
		expect(res.ok()).toBe(true)
		const withdrawnTitle = String(withdrawn.raw?.title ?? '')
		const controlTitle = String(scheduled.raw?.title ?? '')
		expect(withdrawnTitle).not.toBe('')

		const widget = await openWidget(page, admin)
		// The control row proves the widget has loaded its list.
		await expect(widget.getByText(controlTitle, { exact: true })).toBeVisible({
			timeout: 30_000,
		})
		await expect(widget.getByText(withdrawnTitle, { exact: true })).toHaveCount(0)
	})
})
