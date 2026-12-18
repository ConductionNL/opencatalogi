/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Harvesting tab of the admin settings page.
 *
 * The page keeps the open tab in the address fragment and mounts only the
 * sections of the open tab. Opening Harvesting must put `#harvest` on the
 * address and show the Woo-index harvester readiness, GitHub harvest and
 * Harvest feeds sections, and none of the General or Publishing sections.
 *
 * @e2e admin-settings::an-admin-opens-the-harvesting-tab
 */
import { expect, test } from '@playwright/test'

test.describe('Admin settings: Harvesting tab', () => {
	test('an admin opens the Harvesting tab', async ({ page }) => {
		await page.goto('/index.php/settings/admin/opencatalogi', {
			waitUntil: 'domcontentloaded',
		})
		const tab = page.getByRole('tab', { name: 'Harvesting' })
		await expect(tab).toBeVisible({ timeout: 30_000 })
		await tab.click()

		await expect(page).toHaveURL(/#harvest$/)
		for (const name of [
			'Woo-index harvester readiness',
			'GitHub harvest',
			'Harvest feeds',
		]) {
			await expect(
				page.getByRole('heading', { name, exact: true }),
			).toBeVisible({ timeout: 30_000 })
		}
		// The sections of the other tabs are not mounted.
		for (const name of [
			'Instance mode',
			'Rights per group',
			'Publishing Options',
			'Federation sync',
		]) {
			await expect(
				page.getByRole('heading', { name, exact: true }),
			).toHaveCount(0)
		}
	})
})
