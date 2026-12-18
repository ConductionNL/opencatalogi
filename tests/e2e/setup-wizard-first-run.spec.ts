/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * first-time-onboarding ONB-001 / ONB-002: the setup wizard on an install
 * whose publishing registers are wired (the install-time default).
 *
 *   - the wizard opens, and no step asks the
 *     administrator to type a register or schema id (the config-check step
 *     is satisfied by the server, first-time-setup "The wizard no longer
 *     asks");
 *   - the catalog-scope step writes the chosen scope to
 *     `default_catalog_scope`, the recap on "All set" names it, and a later
 *     visit finds the step done;
 *   - Finish opens the shell and a later visit is not gated again.
 *
 * Not covered here: "Configured instance passes the wizard" also wants a
 * health line and links to Catalogs and the Directory on the summary step,
 * which the app does not draw yet (no `health` block in the setup status).
 *
 * The test clears `default_catalog_scope` and `onboarding_completed_version`
 * through the provisioning API first, so the wizard is really outstanding,
 * and puts both back afterwards. The suite-wide dismissal in global-setup.ts
 * is bypassed by a clean storage state. Nothing is stubbed.
 *
 *     PLAYWRIGHT_BASE_URL=http://localhost:8095 npx playwright test -c tests/e2e/playwright.config.ts setup-wizard-first-run
 *
 * @spec openspec/specs/first-time-onboarding/spec.md
 */

import type { APIRequestContext, Locator, Page } from '@playwright/test'

import { expect, request, test } from '@playwright/test'
import { resolveBaseUrl } from './base-url.ts'

const BASE = resolveBaseUrl()
const APP = `${BASE}/index.php/apps/opencatalogi/`
const CONFIG = '/ocs/v2.php/apps/provisioning_api/api/v1/config/apps/opencatalogi'

const ADMIN_USER = process.env.ADMIN_USER ?? process.env.NC_ADMIN_USER ?? 'admin'
const ADMIN_PASS = process.env.ADMIN_PASSWORD ?? process.env.NC_ADMIN_PASS ?? 'admin'

test.use({
	storageState: { cookies: [], origins: [] },
	viewport: { width: 1280, height: 900 },
})
test.describe.configure({ mode: 'serial' })

/**
 * An admin API context, Basic auth with the OCS header.
 *
 * @return the context; the caller disposes it
 */
async function adminApi(): Promise<APIRequestContext> {
	const basic = Buffer.from(`${ADMIN_USER}:${ADMIN_PASS}`).toString('base64')
	return await request.newContext({
		baseURL: BASE,
		extraHTTPHeaders: {
			'OCS-APIRequest': 'true',
			Authorization: `Basic ${basic}`,
			Accept: 'application/json',
		},
	})
}

/**
 * Read one opencatalogi app-config value.
 *
 * @param api the admin context
 * @param key the config key
 * @return the value, '' when unset
 */
async function readConfig(api: APIRequestContext, key: string): Promise<string> {
	const res = await api.get(`${CONFIG}/${key}`)
	expect(res.ok(), await res.text()).toBe(true)
	const body = await res.json()
	return String(body?.ocs?.data?.data ?? '')
}

/**
 * Write or delete one opencatalogi app-config value.
 *
 * @param api the admin context
 * @param key the config key
 * @param value the value; '' deletes the key
 */
async function writeConfig(
	api: APIRequestContext,
	key: string,
	value: string,
): Promise<void> {
	const res =
		value === ''
			? await api.delete(`${CONFIG}/${key}`)
			: await api.post(`${CONFIG}/${key}`, { form: { value } })
	expect(res.ok(), await res.text()).toBe(true)
}

/**
 * Choose a scope on the catalog-scope step.
 *
 * @param page the browser page
 * @param dlg the wizard dialog
 * @param label the option's label
 */
async function pickScope(
	page: Page,
	dlg: Locator,
	label: RegExp | string,
): Promise<void> {
	// The step is drawn with a transition; the select is replaced once while it settles.
	await expect(async () => {
		await dlg.locator('.v-select:visible').first().click({ timeout: 2000 })
		await page.getByRole('option', { name: label }).click({ timeout: 2000 })
	}).toPass({ timeout: 20000 })
	await expect(dlg.locator('.v-select:visible').first()).toContainText(
		typeof label === 'string'
			? label
			: new RegExp(label.source.replace('^', '')),
	)
}

/**
 * Sign the admin in and open the app; only the support dialog and the
 * walkthrough are kept away, the setup wizard is left armed.
 *
 * @param page the browser page
 */
async function signInAndOpen(page: Page): Promise<void> {
	await page.addInitScript(() => {
		window.localStorage.setItem('cn-support-dialog-shown:opencatalogi', '1')
		window.localStorage.setItem('cn-walkthrough-seen:opencatalogi', '1')
	})
	await page.goto(`${BASE}/index.php/login`)
	await page.locator('#user').fill(ADMIN_USER)
	await page.locator('#password').fill(ADMIN_PASS)
	await page.keyboard.press('Enter')
	await page.waitForURL(/\/apps\//)
	await page.goto(APP)
}

/**
 * The setup wizard dialog.
 *
 * @param page the browser page
 * @return the dialog
 */
function wizard(page: Page): Locator {
	return page.getByRole('dialog').filter({ hasText: 'Welcome to OpenCatalogi' })
}

const KEYS = ['default_catalog_scope', 'onboarding_completed_version']
const saved: Record<string, string> = {}

test.beforeAll(async () => {
	const api = await adminApi()
	for (const key of KEYS) {
		saved[key] = await readConfig(api, key)
		await writeConfig(api, key, '')
	}
	await api.dispose()
})

test.afterAll(async () => {
	const api = await adminApi()
	for (const key of KEYS) {
		await writeConfig(api, key, saved[key] ?? '')
	}
	await api.dispose()
})

test('the wizard asks no register ids and does not block the shell', async ({
	page,
}) => {
	// @e2e first-time-onboarding::auto-wired-instance-is-not-gated-on-config-check
	const api = await adminApi()
	for (const key of [
		'catalog_register',
		'catalog_schema',
		'publication_register',
		'listing_register',
	]) {
		expect(await readConfig(api, key), `${key} is wired on install`).not.toBe('')
	}
	await api.dispose()

	const status = page.waitForResponse(
		(r) =>
			r.url().includes('/apps/opencatalogi/api/setup/status')
			&& r.request().method() === 'GET',
	)
	await signInAndOpen(page)
	const body = await (await status).json()
	expect(body.registersReady).toBe(true)
	expect(Object.keys(body.steps)).not.toContain('config-check')

	const dlg = wizard(page)
	await expect(dlg).toBeVisible({ timeout: 30000 })
	// The steps the wizard offers: none of them is a register/schema form.
	await expect(dlg.getByText('Default catalog scope').first()).toBeVisible()
	await expect(dlg).not.toContainText(/config-check|register id|schema id/i)

	// Walk every step up to the summary: no step shows a text field for a register or schema.
	const bodies = [
		'A couple of quick steps',
		'Example data fills the lists',
		'Pick the default visibility',
		'A catalog is the container',
		'OpenCatalogi is a federated network',
		'refresh every peer listing',
	]
	for (const text of bodies) {
		await expect(dlg.getByText(text)).toBeVisible()
		await expect(
			dlg.getByRole('textbox', { name: /register|schema/i }),
		).toHaveCount(0)
		if (text === 'Pick the default visibility') {
			await pickScope(page, dlg, /^Public/)
		}
		await dlg.getByRole('button', { name: 'Next', exact: true }).click()
	}
	await expect(
		dlg.getByRole('button', { name: 'Finish', exact: true }),
	).toBeVisible()
	await expect(dlg.getByRole('textbox', { name: /register|schema/i })).toHaveCount(
		0,
	)

	// Nothing about the registers holds the shell: Finish opens it, and a
	// later visit is not gated again.
	await dlg.getByRole('button', { name: 'Finish', exact: true }).click()
	await expect(dlg).toBeHidden()
	await expect(
		page.getByRole('heading', { name: 'Dashboard', level: 2 }),
	).toBeVisible()
	await page.reload()
	await expect(
		page.getByRole('heading', { name: 'Dashboard', level: 2 }),
	).toBeVisible()
	await expect(wizard(page)).toHaveCount(0)
})

test('the scope chosen in the wizard is stored and shown in the recap', async ({
	page,
}) => {
	// @e2e first-time-onboarding::user-picks-a-default-catalog-scope
	const api = await adminApi()
	await writeConfig(api, 'default_catalog_scope', '')
	await writeConfig(api, 'onboarding_completed_version', '')

	await signInAndOpen(page)
	const dlg = wizard(page)
	await expect(dlg).toBeVisible({ timeout: 30000 })
	for (const text of [
		'Example data fills the lists',
		'Pick the default visibility',
	]) {
		await dlg.getByRole('button', { name: 'Next', exact: true }).click()
		await expect(dlg.getByText(text)).toBeVisible()
	}

	await pickScope(page, dlg, /^Internal/)
	await dlg.getByRole('button', { name: 'Next', exact: true }).click()
	await expect(dlg.getByText('A catalog is the container')).toBeVisible()
	await expect
		.poll(() => readConfig(api, 'default_catalog_scope'))
		.toBe('internal')

	// The step counts as done and the recap carries the choice.
	await expect(
		dlg.getByRole('button', { name: /Default catalog scope.*completed/s }),
	).toBeVisible()
	for (const text of [
		'OpenCatalogi is a federated network',
		'refresh every peer listing',
		'OpenCatalogi is ready',
	]) {
		await dlg.getByRole('button', { name: 'Next', exact: true }).click()
		await expect(dlg.getByText(text)).toBeVisible()
	}
	await expect(dlg.getByText('Internal (signed-in users only)')).toBeVisible()

	// A later visit finds the scope step done on the server, so it is not asked again.
	const status = page.waitForResponse(
		(r) =>
			r.url().includes('/apps/opencatalogi/api/setup/status')
			&& r.request().method() === 'GET',
	)
	await page.reload()
	expect((await (await status).json()).steps['catalog-scope'].done).toBe(true)
	await api.dispose()
})
