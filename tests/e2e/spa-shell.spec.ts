/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The SPA mounts through the manifest-driven shell: the navigation is built
 * from the manifest's menu, in the manifest's order.
 *
 * @e2e dashboard::spa-renders-through-the-manifest-driven-shell
 */
import { expect, test } from '@playwright/test'
import manifest from '../../src/manifest.json' with { type: 'json' }

test.describe('Dashboard: manifest-driven shell', () => {
	test('the navigation lists the manifest menu entries', async ({ page }) => {
		await page.goto('/apps/opencatalogi/', { waitUntil: 'domcontentloaded' })
		const nav = page.locator('[data-testid="cn-nav"]')
		await expect(nav).toBeVisible({ timeout: 30_000 })

		// The first entries a visitor sees, in manifest order.
		const wanted = (manifest.menu as Array<{ label: string }>)
			.slice(0, 2)
			.map((entry) => entry.label)
		for (const label of wanted) {
			await expect(nav.getByText(label, { exact: true }).first()).toBeAttached()
		}
		const text = (await nav.innerText()).replace(/\s+/g, ' ')
		expect(text.indexOf(wanted[0])).toBeLessThan(text.indexOf(wanted[1]))
	})
})
