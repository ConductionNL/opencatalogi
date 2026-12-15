/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * first-time-onboarding ONB-003: the getting-started walkthrough.
 *
 *   - a user who never saw the tour gets it on the first visit, on the
 *     `welcome` step, and once they close it a later visit opens without it,
 *     even from a browser that forgot the local mirror (the per-user
 *     preference is the record);
 *   - the "Restart tutorial" menu entry starts it again from its first step;
 *   - a new user follows the whole journey: creating a catalog through the
 *     Add Catalog dialog moves the tour on by itself, opening the catalog's
 *     publications does too, creating a publication does too, the publish
 *     step explains schema-RBAC and is advanced by hand, opening the
 *     Directory moves on, and the last step names DCAT-AP.
 *
 * Every test signs in as its own fresh Nextcloud user, created through the
 * provisioning API as the admin and deleted afterwards, so "first visit" is
 * real and the suite-wide walkthrough suppression in global-setup.ts does not
 * apply. The setup wizard and the support dialog are marked seen for that
 * user the same way global-setup does it, because they are not under test
 * here. Nothing is stubbed.
 *
 *     PLAYWRIGHT_BASE_URL=http://localhost:8095 npx playwright test -c tests/e2e/playwright.config.ts walkthrough-first-visit
 *
 * @spec openspec/specs/first-time-onboarding/spec.md
 */

import type { APIRequestContext, Locator, Page } from '@playwright/test'

import { expect, request, test } from '@playwright/test'
import { resolveBaseUrl } from './base-url.ts'
import { fillField } from './workflows/_crud.ts'

const BASE = resolveBaseUrl()
const APP = `${BASE}/index.php/apps/opencatalogi/`
const OBJECTS = `${BASE}/index.php/apps/openregister/api/objects`

const ADMIN_USER = process.env.ADMIN_USER ?? process.env.NC_ADMIN_USER ?? 'admin'
const ADMIN_PASS = process.env.ADMIN_PASSWORD ?? process.env.NC_ADMIN_PASS ?? 'admin'

const PASSWORD = 'Walkthrough-e2e-2026!'

test.use({
	storageState: { cookies: [], origins: [] },
	viewport: { width: 1280, height: 900 },
})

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
 * Create a fresh user in the admin group, so they may create a catalog.
 *
 * @param api the admin context
 * @param uid the user id
 */
async function createUser(api: APIRequestContext, uid: string): Promise<void> {
	const created = await api.post('/ocs/v2.php/cloud/users', {
		form: { userid: uid, password: PASSWORD, 'groups[]': 'admin' },
	})
	expect(created.ok(), await created.text()).toBe(true)
}

/**
 * Sign the fresh user in and open the app. Only the setup wizard and the
 * support dialog are marked seen; the walkthrough markers stay untouched.
 *
 * @param page the browser page
 * @param uid the user id
 */
async function signInAndOpen(page: Page, uid: string): Promise<void> {
	await page.addInitScript(() => {
		window.localStorage.setItem('cn-support-dialog-shown:opencatalogi', '1')
		for (let v = 0; v <= 20; v++) {
			window.localStorage.setItem(
				`cn-setup-wizard-dismissed:opencatalogi:${v}`,
				'1',
			)
		}
	})
	await page.goto(`${BASE}/index.php/login`)
	await page.locator('#user').fill(uid)
	await page.locator('#password').fill(PASSWORD)
	await page.keyboard.press('Enter')
	await page.waitForURL(/\/apps\//)
	await page.goto(APP)
}

/**
 * The tour's step card.
 *
 * @param page the browser page
 * @return the card
 */
function tourCard(page: Page): Locator {
	return page.getByRole('dialog').filter({ hasText: /\d+ \/ 9/ })
}

const users: string[] = []

test.afterAll(async () => {
	const api = await adminApi()
	for (const uid of users) {
		await api.delete(`/ocs/v2.php/cloud/users/${uid}`)
	}
	await api.dispose()
})

test('the tour opens on a first visit, stays away once closed, and restarts from the menu', async ({
	page,
}) => {
	// @e2e first-time-onboarding::tour-auto-starts-on-a-users-first-visit
	// @e2e first-time-onboarding::tour-is-restartable-from-the-menu
	const uid = `e2e-tour-a-${Date.now()}`
	users.push(uid)
	const api = await adminApi()
	await createUser(api, uid)
	await api.dispose()

	await signInAndOpen(page, uid)
	const welcome = page.getByRole('dialog', { name: 'Welcome to OpenCatalogi' })
	await expect(welcome).toBeVisible()
	await expect(welcome).toContainText('1 / 9')
	// Non-gating: the shell behind it is there.
	await expect(
		page.getByRole('heading', { name: 'Dashboard', level: 2 }),
	).toBeVisible()

	const saved = page.waitForResponse(
		(r) => r.request().method() !== 'GET' && /walkthrough/.test(r.url()),
	)
	await welcome.getByRole('button', { name: 'Close tour' }).click()
	await expect(welcome).toBeHidden()
	expect((await saved).ok()).toBe(true)

	// A later visit, from a browser that forgot its local mirror.
	await page.evaluate(() => {
		for (const key of Object.keys(window.localStorage)) {
			if (key.startsWith('cn-walkthrough')) {
				window.localStorage.removeItem(key)
			}
		}
	})
	await page.reload()
	await expect(
		page.getByRole('heading', { name: 'Dashboard', level: 2 }),
	).toBeVisible()
	// The preference is preloaded or read right after boot; on the first visit
	// the overlay was up well within this.
	await page.waitForLoadState('domcontentloaded')
	await page.waitForTimeout(2000)
	await expect(tourCard(page)).toHaveCount(0)

	await page
		.locator('[data-testid="cn-nav"]')
		.getByRole('link', { name: 'Restart tutorial' })
		.click()
	await expect(welcome).toBeVisible()
	await expect(welcome).toContainText('1 / 9')
})

test('the tour walks a new user from a catalog to a publication and on to discovery', async ({
	page,
}) => {
	// Nine steps through five pages and two create forms.
	test.setTimeout(180_000)
	// @e2e first-time-onboarding::create-catalog-step-advances-when-a-catalog-is-created
	// @e2e first-time-onboarding::add-publication-step-advances-when-a-publication-is-created
	// @e2e first-time-onboarding::publish-step-explains-schema-rbac-and-allows-manual-advance
	// @e2e first-time-onboarding::discover-step-lands-on-the-directory-and-the-tour-ends-on-dcat-ap
	const stamp = Date.now()
	const uid = `e2e-tour-b-${stamp}`
	const slug = `e2e-tour-${stamp}`
	const publicationTitle = `Tour publication ${stamp}`
	users.push(uid)
	const api = await adminApi()
	await createUser(api, uid)

	try {
		await signInAndOpen(page, uid)
		const card = tourCard(page)
		await expect(card).toContainText('1 / 9')
		await card.getByRole('button', { name: 'Next' }).click()
		await expect(card).toContainText('2 / 9')
		await expect(card).toContainText('Open Catalogs')

		await page
			.locator('[data-testid="cn-nav"]')
			.getByRole('link', { name: 'Catalogs', exact: true })
			.click()
		await expect(card).toContainText('3 / 9')
		await expect(card).toContainText('Create your first catalog')

		await page.locator('[data-walkthrough-id="index-add"]').first().click()
		const form = page.getByRole('dialog', { name: 'Add Catalog' })
		await expect(form).toBeVisible()
		await form
			.getByLabel('Title*', { exact: true })
			.fill(`Tour catalog ${stamp}`)
		await form.getByLabel('Slug*', { exact: true }).fill(slug)
		await pick(page, form, 'Registers*', 'Publication')
		await pick(page, form, 'Schemas*', 'Publication (Publication)')
		// Still on step 3 while nothing is created.
		await expect(card).toContainText('3 / 9')
		await form.getByRole('button', { name: 'Add', exact: true }).click()

		await expect(form).toBeHidden({ timeout: 15_000 })
		await expect(card).toContainText('4 / 9')
		await expect(card).toContainText('Open your catalog')

		// open-catalog: the catalog, then its publications.
		await page
			.getByRole('row', { name: new RegExp(`Tour catalog ${stamp}`) })
			.getByRole('button', { name: 'Actions' })
			.click()
		await page.getByRole('menuitem', { name: 'View', exact: true }).click()
		await expect(
			page.getByRole('heading', { name: `Tour catalog ${stamp}`, level: 2 }),
		).toBeVisible()
		await expect(card).toContainText('4 / 9')
		await page.getByRole('button', { name: 'View Publications' }).click()
		await expect(page).toHaveURL(new RegExp(`/publications/${slug}$`))
		await expect(card).toContainText('5 / 9')
		await expect(card).toContainText('Add a publication')

		// add-publication: creating one moves the tour on.
		await page.locator('[data-walkthrough-id="index-add"]').first().click()
		const create = page.getByRole('dialog', { name: 'Create Publication' })
		await expect(create).toBeVisible()
		await fillField(create, 'Title', publicationTitle)
		await expect(card).toContainText('5 / 9')
		await create
			.getByRole('button', { name: /^(create|save)$/i })
			.first()
			.click()
		await expect(card).toContainText('6 / 9', { timeout: 15_000 })
		// Saved, the dialog carries the publication's title and stays open.
		const saved = page.getByRole('dialog', {
			name: new RegExp(publicationTitle),
		})
		await saved
			.getByRole('button', { name: 'Close', exact: true })
			.last()
			.click()
		await expect(saved).toBeHidden({ timeout: 15_000 })

		// publish: schema-RBAC and the catalog scope, advanced by hand.
		await expect(card).toContainText('Publishing is access-controlled')
		await expect(card).toContainText('schema-RBAC')
		await expect(card).toContainText("catalog's scope")
		await card.getByRole('button', { name: 'Next' }).click()
		await expect(card).toContainText('7 / 9')
		await expect(card).toContainText('Open the Directory')

		// discover: opening the Directory moves on; the tour ends on DCAT-AP.
		await page
			.locator('[data-testid="cn-nav"]')
			.getByRole('link', { name: 'Directory', exact: true })
			.click()
		await expect(card).toContainText('8 / 9')
		await page
			.locator('[data-testid="cn-nav"]')
			.getByRole('link', { name: 'Flows', exact: true })
			.click()
		await expect(card).toContainText('9 / 9')
		await expect(card).toContainText("You're publishing")
		await expect(card).toContainText('harvested as DCAT-AP')
	} finally {
		const pubs = await api.get(
			`${OBJECTS}/publication/publication?_search=${encodeURIComponent(publicationTitle)}&_source=database`,
		)
		for (const row of (await pubs.json()).results ?? []) {
			if (row.title === publicationTitle) {
				await api.delete(
					`${OBJECTS}/publication/publication/${row['@self']?.id ?? row.id}`,
				)
			}
		}
		const found = await api.get(
			`${OBJECTS}/publication/catalog?slug=${encodeURIComponent(slug)}&_source=database`,
		)
		for (const row of (await found.json()).results ?? []) {
			if (row.slug === slug) {
				await api.delete(
					`${OBJECTS}/publication/catalog/${row['@self']?.id ?? row.id}`,
				)
			}
		}
		await api.dispose()
	}
})

/**
 * Pick one option of a multiselect in the form.
 *
 * @param page the browser page
 * @param scope the form
 * @param label the field label
 * @param option the option's whole text
 */
async function pick(
	page: Page,
	scope: Locator,
	label: string,
	option: string,
): Promise<void> {
	const input = scope.getByLabel(label, { exact: true }).first()
	await input.click()
	await input.fill(option)
	const escaped = option.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
	await page
		.locator('[role="option"]')
		.filter({ hasText: new RegExp(`^\\s*${escaped}\\s*$`) })
		.first()
		.click()
	await input.press('Escape')
}
