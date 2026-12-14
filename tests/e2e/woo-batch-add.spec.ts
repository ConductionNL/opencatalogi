/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * woo-transparency, opening a batch from the Woo batches page (REQ-CVS-004).
 * Add asks only for the case reference; the new batch starts with every
 * document delivered for that Woo request, each still to be assessed, and a
 * second batch for a request that already has an open one is refused with
 * the open batch named.
 *
 * WHAT IT SETS UP. A Woo request (OpenRegister object `wooRequest`) with a
 * case reference of its own and three files attached: the documents
 * delivered for the case.
 *
 * KNOWN GAP. The generic index shows a batch's documents as a list of ids and
 * has no progress column, so "0% assessed" is asserted on the batch page
 * ("Assessed: 0/3"), not in the list.
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'

const APP_BASE = '/index.php/apps/opencatalogi'
const API_BASE = '/index.php/apps/opencatalogi/api'
const REQUESTS = '/index.php/apps/openregister/api/objects/publication/wooRequest'

const BATCHES = '/index.php/apps/openregister/api/objects/publication/wooBatch'

const FILES = ['Besluit.pdf', 'Bijlage-1.pdf', 'Bijlage-2.pdf']

/**
 * A Woo request with three delivered documents.
 *
 * @param request The signed-in request context.
 * @param prefix The case reference prefix.
 * @return The case reference.
 */
async function seedRequest(
	request: APIRequestContext,
	prefix: string,
): Promise<string> {
	const reference = `${prefix}-${Date.now()}`
	const created = await request.post(REQUESTS, {
		data: { reference, title: `Woo-verzoek ${reference}` },
	})
	expect(created.ok(), await created.text()).toBe(true)
	const body = await created.json()
	const id = String(body.id ?? body['@self']?.id)
	for (const name of FILES) {
		const file = await request.post(`${REQUESTS}/${id}/files`, {
			data: { name, content: `Inhoud van ${name}` },
		})
		expect(file.ok(), await file.text()).toBe(true)
	}
	return reference
}

/**
 * The batches of one case reference, read from OpenRegister.
 *
 * @param request The signed-in request context.
 * @param reference The case reference.
 * @return The batches.
 */
async function batchesFor(
	request: APIRequestContext,
	reference: string,
): Promise<Array<Record<string, any>>> {
	const listed = await request.get(BATCHES, {
		params: { caseReference: reference, _limit: '20' },
	})
	expect(listed.ok(), await listed.text()).toBe(true)
	const body = await listed.json()
	const rows = (Array.isArray(body) ? body : (body.results ?? [])) as Array<
		Record<string, any>
	>
	return rows.filter((row) => row.caseReference === reference)
}

/**
 * Choose Add on the Woo batches page and submit the case reference.
 *
 * @param page The page.
 * @param reference The case reference to enter.
 * @return The create dialog.
 */
async function addBatch(page: Page, reference: string) {
	await page.goto(`${APP_BASE}/woo`, { waitUntil: 'domcontentloaded' })
	await page.getByRole('button', { name: 'Add WooBatch' }).click()
	const dialog = page.getByRole('dialog', { name: 'Create WooBatch' })
	await expect(dialog).toBeVisible()
	await dialog.getByLabel('Case Reference').fill(reference)
	await dialog.getByRole('button', { name: 'Create', exact: true }).click()
	return dialog
}

test.describe('woo batch: Add on the batches page', () => {
	// @e2e woo-transparency::a-batch-starts-with-the-cases-documents
	test('Add with a case reference opens a batch holding the case documents to assess', async ({
		page,
		request,
	}) => {
		const reference = await seedRequest(request, 'WOO-ADD')

		const dialog = await addBatch(page, reference)
		await expect(dialog).toBeHidden({ timeout: 15_000 })

		// The batches list has a row for the case, with three documents.
		await page.goto(`${APP_BASE}/woo`, { waitUntil: 'domcontentloaded' })
		const row = page.getByRole('row').filter({ hasText: reference })
		await expect(row).toHaveCount(1, { timeout: 15_000 })

		const batches = await batchesFor(request, reference)
		expect(batches).toHaveLength(1)
		expect(batches[0].documents).toHaveLength(FILES.length)

		// The batch page: three documents, all still to assess.
		await row.click()
		await expect(page).toHaveURL(new RegExp(`/woo/${batches[0].id}`))
		await expect(page.locator('.woo-batch__card')).toHaveCount(FILES.length, {
			timeout: 15_000,
		})
		const toAssess = page.locator(
			'.woo-batch__column[data-column="te_beoordelen"]',
		)
		await expect(toAssess.locator('.woo-batch__card')).toHaveCount(FILES.length)
		for (const name of FILES) {
			await expect(toAssess.getByText(name, { exact: true })).toBeVisible()
		}
		await expect(page.locator('.woo-batch__progress')).toHaveText(
			`Assessed: 0/${FILES.length}`,
		)
	})

	// @e2e woo-transparency::a-second-batch-for-the-same-request
	test('Add for a request with an open batch is refused, naming that batch', async ({
		page,
		request,
	}) => {
		const reference = await seedRequest(request, 'WOO-TWICE')
		const first = await request.post(`${API_BASE}/woo/batches`, {
			data: { caseReference: reference },
		})
		expect(first.status(), await first.text()).toBe(201)
		const open = await first.json()
		const openId = String(open.id ?? open['@self']?.id)

		const dialog = await addBatch(page, reference)
		// The refusal is shown and names the open batch; the dialog stays.
		await expect(dialog.getByText(openId)).toBeVisible({ timeout: 15_000 })
		await expect(
			dialog.getByText(`Woo request ${reference} already has an open batch`),
		).toBeVisible()
		await expect(dialog).toBeVisible()

		// Still exactly one batch for the request.
		expect(await batchesFor(request, reference)).toHaveLength(1)
	})
})
