/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * saved-searches, the resident's half on portaliq's site: a signed-in
 * resident saves the search they just ran from the search block, finds it
 * under "Mijn zoekopdrachten" with its frequency in words, and both of
 * opencatalogi's resident pages sit under "Openbare informatie" in the menu.
 *
 * WHAT IS REAL. Everything: portaliq's site and search block, portaliq's dev
 * sign-in, opencatalogi's live portal contribution (the `saveSearch` action,
 * the `mySavedSearches` collection, the `zoekopdrachten` page and its group),
 * the action forward into opencatalogi's saved-search endpoint and the object
 * OpenRegister stores. The stored object is read back with the admin's API,
 * so a green screen over a search that was never written fails.
 *
 * WHAT IT NEEDS. portaliq installed beside opencatalogi with its CMS fixtures
 * (portaliq tests/e2e/fixtures/seed-cms.sh: the `open-tilburg` portal, or
 * OPENCATALOGI_E2E_PORTAL) and `portaliq/dev_login_enabled = yes`. Without
 * portaliq the file skips and says so: the resident UI lives there.
 *
 *     PLAYWRIGHT_BASE_URL=http://localhost:8095 npx playwright test saved-search-from-the-portal
 *
 * @spec openspec/specs/saved-searches/spec.md
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, request, test } from '@playwright/test'
import { BASE_URL } from './base-url.ts'

test.use({
	storageState: { cookies: [], origins: [] },
	viewport: { width: 1280, height: 1000 },
	locale: 'nl-NL',
	serviceWorkers: 'block',
})

const STAMP = Date.now()
const SITE = `${BASE_URL}/index.php/apps/portaliq/site`
const PORTAL_API = `${BASE_URL}/index.php/apps/portaliq/portal/api`
const PAGES = `${BASE_URL}/index.php/apps/openregister/api/objects/portaliq/page`
const SAVED = `${BASE_URL}/index.php/apps/openregister/api/objects/publication/savedSearch`
const PORTAL = process.env.OPENCATALOGI_E2E_PORTAL || 'open-tilburg'
const SEARCH_ROUTE = `/e2e-bewaar-zoekopdracht-${STAMP}`
const SUBJECT = `subject-zoekopdracht-${STAMP}`
/** portaliq's own key for the site bearer (portaliq tests/e2e/portal-nav.ts). */
const SITE_TOKEN_KEY = 'portaliq.session.token'

const ADMIN_USER = process.env.NC_ADMIN_USER ?? 'admin'
const ADMIN_PASS = process.env.NC_ADMIN_PASS ?? 'admin'

/** The search page this file created, removed again in afterAll. */
let pageId = ''
/** Whether portaliq answers on this instance. */
let portaliqThere = false

/**
 * An admin API context for seeding, reading back and cleanup.
 *
 * @return the context; the caller disposes it
 */
async function adminApi(): Promise<APIRequestContext> {
	const basic = Buffer.from(`${ADMIN_USER}:${ADMIN_PASS}`).toString('base64')
	return await request.newContext({
		extraHTTPHeaders: {
			'OCS-APIRequest': 'true',
			Authorization: `Basic ${basic}`,
			'Content-Type': 'application/json',
		},
	})
}

/**
 * The id of an OpenRegister object row.
 *
 * @param row the row
 * @return its id
 */
function idOf(row: Record<string, any>): string {
	return String(row?.['@self']?.id ?? row?.id ?? '')
}

/**
 * The resident's saved searches as OpenRegister stores them.
 *
 * @param api the admin context
 * @return the rows owned by this file's subject
 */
async function savedSearchesOfSubject(
	api: APIRequestContext,
): Promise<Array<Record<string, any>>> {
	// Filtered here, not with an `owner=` query: that property filter matched nothing on OR main.
	const response = await api.get(`${SAVED}?_limit=500`)
	expect(response.ok(), await response.text()).toBe(true)
	const body = await response.json()
	return (body.results ?? []).filter(
		(row: Record<string, any>) => row.owner === SUBJECT,
	)
}

/**
 * Sign the resident in on the site before it boots (portaliq's dev sign-in).
 *
 * @param page the page, not yet navigated
 * @param api  a context to call the sign-in with
 * @return nothing
 */
async function signIn(page: Page, api: APIRequestContext): Promise<void> {
	const login = await api.post(`${PORTAL_API}/session/dev-login`, {
		data: { subjectRef: SUBJECT, audience: 'client', organisation: 'dev-org' },
	})
	expect(
		login.ok(),
		`dev-login (portaliq/dev_login_enabled must be yes): ${await login.text()}`,
	).toBe(true)
	const { token } = await login.json()
	await page.addInitScript(
		([key, value]) => window.sessionStorage.setItem(key, value),
		[SITE_TOKEN_KEY, String(token)],
	)
}

test.beforeAll(async () => {
	const api = await adminApi()
	try {
		const probe = await api.get(
			`${BASE_URL}/index.php/apps/portaliq/site?portal=${PORTAL}`,
		)
		portaliqThere = probe.status() === 200
		if (!portaliqThere) {
			return
		}
		const created = await api.post(PAGES, {
			data: {
				title: 'Bewaar een zoekopdracht',
				route: SEARCH_ROUTE,
				portal: PORTAL,
				status: 'published',
				locale: 'nl',
				body: {
					type: 'grid',
					widgets: [
						{
							id: 'e2e-ssa-search',
							widgetKey: 'federatedSearch',
							slot: 'body',
							gridX: 0,
							gridY: 0,
							gridWidth: 12,
							gridHeight: 10,
							// OpenRegister refuses an empty props object.
							props: { hidePeriod: false },
						},
					],
				},
			},
		})
		expect(created.ok(), await created.text()).toBe(true)
		pageId = idOf(await created.json())
	} finally {
		await api.dispose()
	}
})

test.afterAll(async () => {
	const api = await adminApi()
	try {
		if (pageId !== '') {
			await api.delete(`${PAGES}/${pageId}`)
		}
		if (portaliqThere) {
			for (const row of await savedSearchesOfSubject(api)) {
				await api.delete(`${SAVED}/${idOf(row)}`)
			}
		}
	} finally {
		await api.dispose()
	}
})

test.describe('a resident saves a search on the portal', () => {
	test.beforeEach(() => {
		test.skip(
			!portaliqThere,
			`portaliq does not serve portal ${PORTAL} here: the resident's pages live in portaliq`,
		)
	})

	// @e2e saved-searches::save-a-search-from-the-search-block
	test('Save a search from the search block: "Windpark" in infocat014, no frequency chosen, is stored daily and active', async ({
		page,
	}) => {
		const api = await adminApi()
		try {
			await signIn(page, api)
			await page.goto(
				`${SITE}?portal=${PORTAL}&route=${encodeURIComponent(SEARCH_ROUTE)}&q=windpark&f.wooCategory=infocat014`,
			)

			await page.getByTestId('save-search-open').click({ timeout: 60_000 })
			const title = page.getByTestId('save-search-title')
			// The search text is offered as the name.
			await expect(title).toHaveValue('windpark')
			await title.fill('Windpark')
			// The resident does not choose: the form starts on daily.
			await expect(
				page.getByTestId('save-search-frequency-daily'),
			).toBeChecked()
			await page.getByTestId('save-search-submit').click()
			await expect(page.getByTestId('save-search-status')).toContainText(
				'Zoekopdracht bewaard',
			)

			const rows = await savedSearchesOfSubject(api)
			expect(rows).toHaveLength(1)
			expect(rows[0].title).toBe('Windpark')
			expect(rows[0].frequency).toBe('daily')
			expect(rows[0].active).toBe(true)
			expect(rows[0].query?.text).toBe('windpark')
			expect(rows[0].query?.filters?.informatiecategorie).toEqual([
				'infocat014',
			])
		} finally {
			await api.dispose()
		}
	})

	// @e2e saved-searches::a-daily-search
	// @e2e saved-searches::the-resident-menu
	test('Mijn zoekopdrachten reads the daily search as "Dagelijks", and the menu puts both pages under "Openbare informatie"', async ({
		page,
	}) => {
		const api = await adminApi()
		try {
			// The search the first test saved, or one saved here when this test runs alone.
			if ((await savedSearchesOfSubject(api)).length === 0) {
				const login = await api.post(`${PORTAL_API}/session/dev-login`, {
					data: {
						subjectRef: SUBJECT,
						audience: 'client',
						organisation: 'dev-org',
					},
				})
				const { token } = await login.json()
				const saved = await api.post(
					`${PORTAL_API}/actions/opencatalogi/saveSearch`,
					{
						headers: { Authorization: `Bearer ${token}` },
						data: {
							title: 'Windpark',
							frequency: 'daily',
							query: {
								text: 'windpark',
								filters: {
									informatiecategorie: ['infocat014'],
									organisation: [],
									periodFrom: '',
									periodTo: '',
								},
								catalog: '',
							},
						},
					},
				)
				expect(saved.ok(), await saved.text()).toBe(true)
			}

			await signIn(page, api)
			await page.goto(
				`${SITE}?portal=${PORTAL}&route=${encodeURIComponent('/mijn/opencatalogi/zoekopdrachten')}`,
			)

			const row = page.getByRole('row').filter({ hasText: 'Windpark' })
			await expect(row).toHaveCount(1, { timeout: 60_000 })
			await expect(row).toContainText('Dagelijks')
			await expect(row).not.toContainText(/\bdaily\b/)

			// The resident menu: one group "Openbare informatie" holding both pages.
			const toggle = page.getByTestId('site-resident-menu-toggle')
			if (await toggle.isVisible()) {
				const expanded = await page
					.getByTestId('site-resident-menu-groups')
					.isVisible()
				if (!expanded) {
					await toggle.click()
				}
			}
			const group = page
				.getByTestId('site-resident-menu-group')
				.filter({ hasText: 'Openbare informatie' })
			await expect(group).toHaveCount(1)
			const links = group.getByTestId('site-resident-menu-link')
			await expect(links.filter({ hasText: 'Mijn dossiers' })).toHaveCount(1)
			await expect(
				links.filter({ hasText: 'Mijn zoekopdrachten' }),
			).toHaveCount(1)
			// Each page names itself once: its intro is not a second heading with its name.
			await expect(
				page.getByRole('heading', { name: 'Mijn zoekopdrachten' }),
			).toHaveCount(1)
		} finally {
			await api.dispose()
		}
	})
})
