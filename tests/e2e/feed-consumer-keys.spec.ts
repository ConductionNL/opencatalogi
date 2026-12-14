/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * ooapi-catalog-publication REQ-FCC-001 and REQ-FCC-003, driven on the
 * catalogue page's Feed consumers widget as an administrator:
 *
 *   - onboarding a partner: add the consumer, press Generate key, the key is
 *     shown once with a warning and a Copy button that puts it on the
 *     clipboard; the consumer as OpenRegister stores it holds no key, and a
 *     reload no longer shows it;
 *   - rotating a partner's key: a second key is generated while the first is
 *     in use, the partner switches, the page shows the new key's last use and
 *     the old key's use stays the earlier one; revoking the old key leaves the
 *     partner reading.
 *
 * The partner is a plain HTTP client with `Authorization: Bearer <key>` on the
 * catalogue's OOAPI courses feed, as an education partner calls it. The
 * fixture is this file's own catalogue (OOAPI on), created through
 * OpenRegister's object API and deleted afterwards. Nothing is stubbed.
 *
 *     PLAYWRIGHT_BASE_URL=http://localhost:8095 npx playwright test feed-consumer-keys
 *
 * @spec openspec/specs/ooapi-catalog-publication/spec.md
 */
import type { APIRequestContext, Locator, Page } from '@playwright/test'

import { expect, request, test } from '@playwright/test'

const ADMIN_USER = process.env.ADMIN_USER ?? process.env.NC_ADMIN_USER ?? 'admin'
const ADMIN_PASS = process.env.ADMIN_PASSWORD ?? process.env.NC_ADMIN_PASS ?? 'admin'
const OR_OBJECTS = '/index.php/apps/openregister/api/objects'
const APP = '/index.php/apps/opencatalogi'

const STAMP = Date.now()
const SLUG = `e2e-sleutels-${STAMP}`

let admin: APIRequestContext
let partner: APIRequestContext
let catalogId = ''
let catalogPath = ''

test.beforeAll(async ({ playwright: _playwright }, testInfo) => {
	const baseURL = testInfo.project.use.baseURL as string
	const basic = Buffer.from(`${ADMIN_USER}:${ADMIN_PASS}`).toString('base64')
	admin = await request.newContext({
		baseURL,
		storageState: { cookies: [], origins: [] },
		extraHTTPHeaders: {
			'OCS-APIRequest': 'true',
			Authorization: `Basic ${basic}`,
			'Content-Type': 'application/json',
		},
	})
	// The partner holds nothing but the key it is given.
	partner = await request.newContext({
		baseURL,
		storageState: { cookies: [], origins: [] },
	})

	const settings = await (await admin.get(`${APP}/api/settings`)).json()
	const register = settings?.configuration?.catalog_register ?? 'publication'
	const schema = settings?.configuration?.catalog_schema ?? 'catalog'
	catalogPath = `${OR_OBJECTS}/${register}/${schema}`
	const created = await admin.post(catalogPath, {
		data: {
			title: `Onderwijs ${STAMP}`,
			summary: 'Catalogue for the feed key scenarios',
			slug: SLUG,
			listed: true,
			hasOoapi: true,
			registers: [],
			schemas: [],
		},
	})
	expect(created.ok(), `creating the catalogue: ${created.status()}`).toBe(true)
	const row = await created.json()
	catalogId = String(row['@self']?.id ?? row.id)
	expect(catalogId).toBeTruthy()
})

test.afterAll(async () => {
	const listing = await admin.get(`${APP}/api/catalogs/${SLUG}/consumers`)
	if (listing.ok()) {
		for (const consumer of (await listing.json()).results ?? []) {
			const id = consumer['@self']?.id ?? consumer.id
			const self = String(consumer['@self']?.register ?? '')
			const schema = String(consumer['@self']?.schema ?? '')
			if (id && self && schema) {
				await admin.delete(`${OR_OBJECTS}/${self}/${schema}/${id}`)
			}
		}
	}
	if (catalogId) {
		await admin.delete(`${catalogPath}/${catalogId}`)
	}
	await admin.dispose()
	await partner.dispose()
})

/**
 * Open the catalogue page and its Feed consumers widget.
 *
 * @param page the page
 * @return the widget
 */
async function feedConsumers(page: Page): Promise<Locator> {
	await page.goto(`${APP}/catalogi/${catalogId}`)
	await expect(
		page.getByRole('heading', { level: 3, name: 'Metadata' }),
	).toBeVisible({ timeout: 60_000 })
	// A grid cell mounts its widget only once it nears the viewport, and the
	// Feed consumers cell is the last one: bring its cell into view.
	const cell = page.locator('.grid-stack-item').last()
	await cell.scrollIntoViewIfNeeded()
	await expect(cell.getByRole('heading', { name: 'Feed consumers' })).toBeVisible()
	const panel = cell.locator('section.feed-consumers')
	await expect(panel).toBeVisible()
	return panel
}

/**
 * Add a consumer through the widget's form.
 *
 * @param panel the widget
 * @param name the consumer's name
 * @return the consumer's entry
 */
async function addConsumer(panel: Locator, name: string): Promise<Locator> {
	const form = panel.locator('form.feed-consumers__add')
	await form.getByLabel('Name').fill(name)
	await form.getByLabel('Contact').fill('koppelingen@example.org')
	await form.getByRole('button', { name: 'Add' }).click()
	const entry = panel.locator('li.feed-consumers__consumer', { hasText: name })
	await expect(entry).toBeVisible()
	return entry
}

/**
 * Press Generate key and read the key the page shows once.
 *
 * @param panel the widget
 * @param entry the consumer's entry
 * @return the key
 */
async function generateKey(panel: Locator, entry: Locator): Promise<string> {
	const before = await entry.locator('.feed-consumers__keys > li').count()
	await entry.getByRole('button', { name: 'Generate key' }).click()
	await expect(entry.locator('.feed-consumers__keys > li')).toHaveCount(before + 1)
	const shown = panel.locator('code.feed-consumers__key')
	await expect(shown).toHaveText(/^oc_\S+$/)
	return ((await shown.textContent()) ?? '').trim()
}

/**
 * The partner reads the catalogue's courses with a key.
 *
 * @param key the key
 * @return the status
 */
async function partnerReads(key: string): Promise<number> {
	const answer = await partner.get(
		`${APP}/api/catalogs/${SLUG}/ooapi/v5/courses`,
		{
			headers: { Authorization: `Bearer ${key}` },
		},
	)
	return answer.status()
}

test('an administrator onboards an education partner: the key once, with a warning and a copy button', async ({
	page,
	context,
}) => {
	// @e2e ooapi-catalog-publication::an-administrator-onboards-an-education-partner
	await context.grantPermissions(['clipboard-read', 'clipboard-write'])
	const panel = await feedConsumers(page)
	const entry = await addConsumer(panel, `Studiekeuzeportaal ${STAMP}`)
	const key = await generateKey(panel, entry)

	// Shown once, with the warning and a copy button that copies this key.
	const note = panel.locator('code.feed-consumers__key').locator('..')
	await expect(note).toContainText(
		'This key is shown once. Copy it now: it cannot be shown again.',
	)
	await note.getByRole('button', { name: 'Copy' }).click()
	await expect(note.getByRole('button', { name: 'Copied' })).toBeVisible()
	expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(key)

	// The key works for the partner.
	expect(await partnerReads(key)).toBe(200)

	// The consumer as OpenRegister stores it carries no key, in no field.
	const listing = await (
		await admin.get(`${APP}/api/catalogs/${SLUG}/consumers`)
	).json()
	const consumer = (listing.results ?? []).find(
		(c: { name: string }) => c.name === `Studiekeuzeportaal ${STAMP}`,
	)
	expect(consumer, 'the consumer is listed').toBeTruthy()
	const stored = await admin.get(
		`${OR_OBJECTS}/${consumer['@self'].register}/${consumer['@self'].schema}/${consumer['@self'].id}`,
	)
	expect(stored.ok()).toBe(true)
	const raw = await stored.text()
	expect(raw).toContain(consumer['@self'].id)
	expect(raw).not.toContain(key)
	expect(raw).not.toContain(key.slice(3))

	// Not shown again: a reload lists the key without its value.
	const again = await feedConsumers(page)
	await expect(again.locator('code.feed-consumers__key')).toHaveCount(0)
	await expect(
		again
			.locator('li.feed-consumers__consumer', {
				hasText: `Studiekeuzeportaal ${STAMP}`,
			})
			.locator('.feed-consumers__keys > li'),
	).toHaveCount(1)
	await expect(again).not.toContainText(key)
})

test("an administrator rotates a partner's key without an outage", async ({
	page,
}) => {
	// @e2e ooapi-catalog-publication::an-administrator-rotates-a-partners-key
	const name = `Leerplatform ${STAMP}`
	let panel = await feedConsumers(page)
	let entry = await addConsumer(panel, name)

	// One key in use.
	const oldKey = await generateKey(panel, entry)
	expect(await partnerReads(oldKey)).toBe(200)

	// A second key, before the partner switches: it has no use yet.
	const newKey = await generateKey(panel, entry)
	expect(newKey).not.toBe(oldKey)
	panel = await feedConsumers(page)
	entry = panel.locator('li.feed-consumers__consumer', { hasText: name })
	const rows = entry.locator('.feed-consumers__keys > li')
	await expect(rows).toHaveCount(2)
	await expect(rows.nth(0)).toContainText('Last used')
	await expect(rows.nth(1)).not.toContainText('Last used')
	await expect(rows.nth(0).getByRole('button', { name: 'Revoke' })).toBeVisible()
	await expect(rows.nth(1).getByRole('button', { name: 'Revoke' })).toBeVisible()
	const oldUse = await rows.nth(0).textContent()

	// The partner switches to the new key; the page shows its last use, and
	// the old key's last use stays what it was.
	expect(await partnerReads(newKey)).toBe(200)
	await feedConsumers(page)
	await expect(rows.nth(1)).toContainText('Last used')
	expect(await rows.nth(0).textContent()).toBe(oldUse)

	// Revoking the old key does not interrupt the partner.
	await rows.nth(0).getByRole('button', { name: 'Revoke' }).click()
	await expect(rows.nth(0).getByRole('button', { name: 'Revoke' })).toHaveCount(0)
	await expect(rows.nth(1).getByRole('button', { name: 'Revoke' })).toBeVisible()
	expect(await partnerReads(newKey)).toBe(200)
	expect(await partnerReads(oldKey)).toBe(401)
})
