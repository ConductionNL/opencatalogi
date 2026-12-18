/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * first-time-onboarding ONB-009: with an OpenRegister that carries the
 * AppHost engine (any current OpenRegister), OpenCatalogi wires its AppHost
 * controllers as before the compatibility guard existed.
 *
 *   - the app's pages render (the Dashboard and the Catalogs list), and no
 *     "requires OpenRegister" notice is shown anywhere;
 *   - the four AppHost services answer from the signed-in browser session:
 *     the dashboard page, a per-user preference, health and metrics. With
 *     the guard tripped every one of them is the stand-in's 503 instead.
 *
 * The too-old case (an OpenRegister older than 2.0) cannot be installed on a
 * test instance next to a current one, so it is not driven here.
 *
 *     PLAYWRIGHT_BASE_URL=http://localhost:8095 npx playwright test -c tests/e2e/playwright.config.ts openregister-apphost-wired
 *
 * @spec openspec/specs/first-time-onboarding/spec.md
 */

import { expect, test } from '@playwright/test'
import { resolveBaseUrl } from './base-url.ts'

const BASE = resolveBaseUrl()
const APP = `${BASE}/index.php/apps/opencatalogi`

const NOTICE = /requires OpenRegister/i

test('a current OpenRegister wires the AppHost services and shows no version notice', async ({
	page,
}) => {
	// @e2e first-time-onboarding::compatible-openregister-wires-apphost-unchanged
	await page.goto(`${APP}/`)
	await expect(
		page.getByRole('heading', { name: 'Dashboard', level: 2 }),
	).toBeVisible()
	await expect(page.getByText(NOTICE)).toHaveCount(0)

	await page.goto(`${APP}/catalogi`)
	await expect(
		page.getByRole('heading', { name: 'Catalogs' }).first(),
	).toBeVisible()
	await expect(page.getByRole('button', { name: 'Add Catalog' })).toBeVisible()
	await expect(page.getByText(NOTICE)).toHaveCount(0)

	// The AppHost services, called with the browser's own session.
	const answers = await page.evaluate(async (app) => {
		const token =
			(window as unknown as { OC?: { requestToken?: string } }).OC
				?.requestToken ?? ''
		const get = async (path: string) => {
			const r = await fetch(`${app}${path}`, {
				headers: { requesttoken: token, Accept: 'application/json' },
			})
			return { status: r.status, body: await r.text() }
		}
		return {
			health: await get('/api/health'),
			preference: await get('/api/preferences/e2e-apphost-probe'),
			metrics: await get('/api/metrics'),
		}
	}, APP)

	expect(answers.health.status, answers.health.body).toBe(200)
	expect(JSON.parse(answers.health.body).app).toBe('opencatalogi')
	expect(answers.preference.status, answers.preference.body).toBe(200)
	expect(answers.metrics.status, answers.metrics.body).toBe(200)
	for (const answer of Object.values(answers)) {
		expect(answer.body).not.toContain('openregister_too_old')
	}
})
