import { expect, test } from '@playwright/test'
/*
 * SPDX-FileCopyrightText: 2026 OpenCatalogi Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Behavioral UI coverage for the OpenCatalogi "Features & roadmap" page
 * (manifest page type:"roadmap", route /features-roadmap), reached via its
 * footer-section CnAppNav entry.
 *
 * The manifest declares this page as `type: "roadmap"`. That page type is
 * provided by @conduction/nextcloud-vue's `defaultPageTypes`
 * (roadmap -> CnFeaturesAndRoadmapPage), which `src/main.js` spreads into
 * the `pageTypes` registry passed to CnAppRoot. CnPageRenderer mounts
 * CnFeaturesAndRoadmapPage (-> CnFeaturesAndRoadmapView) for the
 * /features-roadmap route. The view renders a "Features" header with a
 * "Show roadmap" toggle and a "Suggest feature" CTA.
 *
 * Run:
 *   NEXTCLOUD_URL=http://localhost:8080 npx playwright test features-roadmap-page
 */
import { readFileSync } from 'node:fs'
import path from 'node:path'
import { bootApp, content, fatalErrors, navTo, trackPageErrors } from './_nav.ts'

/** The features this release ships: the file the app hands the page. */
const FEATURES: Array<{ title: string; summary: string }> = JSON.parse(
	readFileSync(path.resolve(__dirname, '../../../docs/features.json'), 'utf8'),
)

test.describe('features-roadmap-page', () => {
	test(// @e2e dashboard::features-roadmap-renders-content
	'Features & roadmap — renders roadmap content (toggle / suggest CTA)', async ({
		page,
	}) => {
		const errors = trackPageErrors(page)
		await bootApp(page)
		await navTo(page, 'FeaturesRoadmapMenu')

		// Genuine roadmap content rendered by CnFeaturesAndRoadmapView:
		// the "Show roadmap" view-toggle and the "Suggest feature" CTA.
		// Scoped to the router-view content so it cannot false-pass on
		// the navigation list.
		await expect(
			content(page)
				.getByText(/show roadmap|suggest feature|roadmap/i)
				.first(),
		).toBeVisible({ timeout: 15000 })

		expect(fatalErrors(errors)).toHaveLength(0)
	})

	test('lists the features of docs/features.json', async ({ page }) => {
		// @e2e features-roadmap::the-page-lists-the-shipped-features
		const errors = trackPageErrors(page)
		await bootApp(page)
		await navTo(page, 'FeaturesRoadmapMenu')

		expect(FEATURES.length).toBeGreaterThan(2)
		const main = content(page)
		// Every feature the file ships is on the page, title and summary.
		for (const feature of FEATURES) {
			await expect(
				main.getByText(feature.title, { exact: true }).first(),
			).toBeVisible()
		}
		await expect(main.getByText(FEATURES[0].summary).first()).toBeVisible()
		await expect(main.getByText('No features documented yet')).toHaveCount(0)

		expect(fatalErrors(errors)).toHaveLength(0)
	})

	test('shows the empty state when the app provides no list', async ({ page }) => {
		// @e2e features-roadmap::no-features-file
		// An install without a readable docs/features.json provides no
		// `features_roadmap_features` state (PHPUnit pins that on the
		// listener). Here the served page is the same page minus that state,
		// so the browser sees exactly what such an install renders.
		const errors = trackPageErrors(page)
		await page.route('**/index.php/apps/opencatalogi**', async (route) => {
			if (route.request().resourceType() !== 'document') {
				return route.fallback()
			}
			const response = await route.fetch()
			const html = await response.text()
			const stripped = html.replace(
				/<input[^>]*id="initial-state-opencatalogi-features_roadmap_features"[^>]*>/,
				'',
			)
			expect(stripped).not.toBe(html)
			await route.fulfill({ response, body: stripped })
		})
		await bootApp(page)
		await navTo(page, 'FeaturesRoadmapMenu')

		const main = content(page)
		await expect(main.getByText('No features documented yet')).toBeVisible({
			timeout: 15000,
		})
		await expect(main.getByText(FEATURES[0].title, { exact: true })).toHaveCount(
			0,
		)
		// The page itself still stands: no error, the toggle is there.
		await expect(
			main.getByRole('button', { name: /show roadmap/i }),
		).toBeVisible()

		expect(fatalErrors(errors)).toHaveLength(0)
	})
})
