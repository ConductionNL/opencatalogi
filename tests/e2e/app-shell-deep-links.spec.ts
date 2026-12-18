/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The app shell: the app root boots the single-page app, and a deep link to a
 * page opens that page instead of a server-side 404.
 *
 * WHAT THIS SPEC IS LOOKING FOR. A signed-in user opening the app root gets
 * the shell (navigation plus the landing page), and opening the Directory and
 * Themes routes directly renders those pages with their own heading.
 *
 * @e2e dashboard::main-app-page-returns-the-spa-template
 * @e2e dashboard::a-deep-link-resolves-to-its-spa-page
 */
import { expect, test } from './authenticated-request.ts'
import { APP, dismissOverlays } from './spec-coverage/_nav.ts'

test.describe('App shell', () => {
	test('the app root serves the single-page app', async ({ page }) => {
		const response = await page.goto(`${APP}/`, {
			waitUntil: 'domcontentloaded',
		})
		expect(response?.status()).toBe(200)
		await dismissOverlays(page)
		await expect(page.locator('#content-vue, #content').first()).toBeVisible()
		await expect(page.locator('main, [role="main"]').first()).toBeVisible({
			timeout: 30_000,
		})
		await expect(
			page.getByRole('navigation', { name: 'Main navigation' }),
		).toBeVisible()
	})

	for (const route of ['directory', 'themes', 'glossary']) {
		test(`a deep link to /${route} opens its page`, async ({ page }) => {
			const response = await page.goto(`${APP}/${route}`, {
				waitUntil: 'domcontentloaded',
			})
			expect(response?.status(), 'no server-side 404').toBe(200)
			await dismissOverlays(page)
			await expect(page).toHaveURL(new RegExp(`/${route}`))
			await expect(page.locator('main').first()).toBeVisible({
				timeout: 30_000,
			})
			await expect(page.locator('main').first()).not.toContainText(
				/page not found|404/i,
			)
			await expect(
				page
					.locator('main')
					.getByRole('heading', { name: new RegExp(route, 'i') })
					.first(),
			).toBeVisible()
		})
	}
})
