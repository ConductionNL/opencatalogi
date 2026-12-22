/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * woo-transparency, the refusal grounds an officer gives a document that is
 * not (fully) public. On a batch page the officer moves a card to Not public;
 * the dialog that asks for the grounds lists the Woo article 5.1 and 5.2
 * grounds, narrows that list to what the officer types, takes more than one
 * ground, and the document's assessment stores every chosen ground.
 *
 * The batch is created through `POST /api/woo/batches`; the grounds come from
 * the app's own `/api/woo/weigeringsgronden` list, as the dialog reads them.
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'

const APP_BASE = '/index.php/apps/opencatalogi'
const API_BASE = '/index.php/apps/opencatalogi/api'
const ASSESSMENTS =
	'/index.php/apps/openregister/api/objects/publication/wooAssessment'

/**
 * A batch of two documents for a fresh case reference.
 *
 * @param request The authenticated request fixture.
 * @return The batch id and its case reference.
 */
async function seedBatch(
	request: APIRequestContext,
): Promise<{ id: string; reference: string }> {
	const reference = `WOO-GROUNDS-${Date.now()}`
	const created = await request.post(`${API_BASE}/woo/batches`, {
		data: {
			caseReference: reference,
			documents: [
				{
					documentReference: `${reference}-1`,
					fileName: 'Notitie wethouder.pdf',
					fileType: 'application/pdf',
				},
				{
					documentReference: `${reference}-2`,
					fileName: 'Raadsbesluit.pdf',
					fileType: 'application/pdf',
				},
			],
		},
	})
	expect(created.status(), 'creating a batch must succeed').toBe(201)
	const batch = await created.json()
	return {
		id: String(batch.id ?? batch.uuid ?? batch['@self']?.id),
		reference,
	}
}

/**
 * The stored assessment of one document of the batch.
 *
 * @param request The authenticated request fixture.
 * @param reference The batch's case reference.
 * @param fileName The document's file name.
 * @return The assessment object.
 */
async function assessmentOf(
	request: APIRequestContext,
	reference: string,
	fileName: string,
): Promise<Record<string, any>> {
	const resp = await request.get(ASSESSMENTS, {
		params: { caseReference: reference, _limit: '50' },
	})
	expect(resp.status()).toBe(200)
	const found = ((await resp.json()).results ?? []).find(
		(row: Record<string, any>) => row.fileName === fileName,
	)
	expect(found, `the batch holds ${fileName}`).toBeTruthy()
	return found
}

/**
 * Open the grounds dialog by moving a card to Not public from its menu.
 *
 * @param page The page.
 * @param batchId The batch id.
 * @param fileName The card's file name.
 * @return The dialog locator.
 */
async function openGroundsDialog(page: Page, batchId: string, fileName: string) {
	await page.goto(`${APP_BASE}/woo/${batchId}`, {
		waitUntil: 'domcontentloaded',
	})
	await expect(page.locator('.woo-batch__card')).toHaveCount(2, {
		timeout: 15_000,
	})
	await page.getByRole('button', { name: `Actions for ${fileName}` }).click()
	await page.getByRole('menuitem', { name: 'Move to Not public' }).click()
	const dialog = page.getByRole('dialog')
	await expect(dialog.getByLabel('Refusal grounds')).toBeVisible({
		timeout: 15_000,
	})
	return dialog
}

test.describe('woo refusal grounds', () => {
	// @e2e woo-transparency::weigeringsgronden-selection-supports-search
	test('typing "persoonlijke" narrows the grounds to the matching ones', async ({
		page,
		request,
	}) => {
		const batch = await seedBatch(request)
		const dialog = await openGroundsDialog(
			page,
			batch.id,
			'Notitie wethouder.pdf',
		)

		const input = dialog.getByLabel('Refusal grounds')
		await input.click()
		const options = page.getByRole('option')
		await expect(options.first()).toBeVisible()
		const all = await options.count()

		await input.fill('persoonlijke')
		await expect(options.filter({ hasText: '5.1.2.e' })).toBeVisible()
		await expect(
			options.filter({ hasText: /persoonlijke beleidsopvattingen/i }),
		).toBeVisible()
		const narrowed = await options.allInnerTexts()
		expect(narrowed.length).toBeGreaterThanOrEqual(2)
		expect(narrowed.length).toBeLessThan(all)
		for (const text of narrowed) {
			expect(text.toLowerCase()).toContain('persoonlijke')
		}
	})

	// @e2e woo-transparency::tag-document-with-refusal-ground
	test('a not public document takes two Woo grounds and stores both', async ({
		page,
		request,
	}) => {
		const batch = await seedBatch(request)
		const dialog = await openGroundsDialog(
			page,
			batch.id,
			'Notitie wethouder.pdf',
		)

		const input = dialog.getByLabel('Refusal grounds')
		await input.click()
		const options = page.getByRole('option')
		await expect(options.first()).toBeVisible()
		// The list offers the article 5.1 and the article 5.2 grounds.
		const codes = (await options.allInnerTexts()).map(
			(text) => text.trim().split(/\s+/)[0],
		)
		expect(codes.some((code) => code.startsWith('5.1.1'))).toBeTruthy()
		expect(codes.some((code) => code.startsWith('5.1.2'))).toBeTruthy()
		expect(codes.some((code) => code.startsWith('5.2'))).toBeTruthy()

		await input.fill('persoonlijke levenssfeer')
		await options.filter({ hasText: '5.1.2.e' }).click()
		await input.fill('beleidsopvattingen')
		const policy = options.filter({ hasText: /beleidsopvattingen/i }).first()
		const policyCode = (await policy.innerText()).trim().split(/\s+/)[0]
		await policy.click()

		const saved = page.waitForResponse(
			(response) =>
				response.request().method() === 'PUT'
				&& response
					.url()
					.includes(`/api/woo/batches/${batch.id}/documents/`),
		)
		await dialog.getByRole('button', { name: 'Save assessment' }).click()
		expect((await saved).ok()).toBeTruthy()

		await expect(
			page
				.locator('.woo-batch__column')
				.filter({ hasText: /Not public/ })
				.locator('.woo-batch__card'),
		).toContainText('Notitie wethouder.pdf')
		const stored = await assessmentOf(
			request,
			batch.reference,
			'Notitie wethouder.pdf',
		)
		expect(stored.assessment).toBe('niet_openbaar')
		expect([...stored.weigeringsgronden].sort()).toEqual(
			['5.1.2.e', policyCode].sort(),
		)
	})

	// @e2e woo-transparency::queue-progress-summary-deck-widget
	test('the batch page counts each column and shows how many are assessed', async ({
		page,
		request,
	}) => {
		const reference = `WOO-PROGRESS-${Date.now()}`
		const names = ['a.pdf', 'b.pdf', 'c.pdf', 'd.pdf', 'e.pdf']
		const created = await request.post(`${API_BASE}/woo/batches`, {
			data: {
				caseReference: reference,
				documents: names.map((fileName, i) => ({
					documentReference: `${reference}-${i}`,
					fileName,
					fileType: 'application/pdf',
				})),
			},
		})
		expect(created.status()).toBe(201)
		const body = await created.json()
		const batchId = String(body.id ?? body.uuid ?? body['@self']?.id)
		const plan: Array<[string, string, string[]]> = [
			['a.pdf', 'openbaar', []],
			['b.pdf', 'deels_openbaar', ['5.1.2.e']],
			['c.pdf', 'niet_openbaar', ['5.1.2.e']],
		]
		for (const [fileName, assessment, weigeringsgronden] of plan) {
			const row = await assessmentOf(request, reference, fileName)
			const put = await request.put(
				`${API_BASE}/woo/batches/${batchId}/documents/${row.id ?? row['@self']?.id}`,
				{ data: { assessment, weigeringsgronden } },
			)
			expect(put.ok(), `assessing ${fileName}`).toBeTruthy()
		}

		await page.goto(`${APP_BASE}/woo/${batchId}`, {
			waitUntil: 'domcontentloaded',
		})
		const count = (key: string) =>
			page.locator(
				`.woo-batch__column[data-column="${key}"] .woo-batch__count`,
			)
		await expect(count('te_beoordelen')).toHaveText('2', { timeout: 15_000 })
		await expect(count('openbaar')).toHaveText('1')
		await expect(count('deels_openbaar')).toHaveText('1')
		await expect(count('niet_openbaar')).toHaveText('1')
		await expect(page.locator('.woo-batch__progress')).toHaveText(
			'Assessed: 3/5',
		)
	})
})
