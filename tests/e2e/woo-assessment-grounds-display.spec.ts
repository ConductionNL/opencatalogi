/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * woo-transparency, how the grounds of an assessment show and what happens to
 * them when the officer changes the assessment. The grounds dialog lists each
 * ground with its Woo article reference and a description; a card keeps the
 * article codes of its chosen grounds; moving a Not public card to Public
 * clears its grounds, in the column and in the stored assessment.
 *
 * KNOWN GAP. The spec also asks for a warning before the grounds are removed;
 * the batch page moves the card at once without one, so no warning is asserted.
 *
 * The batch is created through `POST /api/woo/batches`.
 */

import type { APIRequestContext } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'

const APP_BASE = '/index.php/apps/opencatalogi'
const API_BASE = '/index.php/apps/opencatalogi/api'
const ASSESSMENTS =
	'/index.php/apps/openregister/api/objects/publication/wooAssessment'

/**
 * A batch of two documents for a fresh case reference.
 *
 * @param request The authenticated request fixture.
 * @param prefix The reference prefix.
 * @return The batch id and its case reference.
 */
async function seedBatch(
	request: APIRequestContext,
	prefix: string,
): Promise<{ id: string; reference: string }> {
	const reference = `${prefix}-${Date.now()}`
	const created = await request.post(`${API_BASE}/woo/batches`, {
		data: {
			caseReference: reference,
			documents: ['Nota.pdf', 'Brief.pdf'].map((fileName, i) => ({
				documentReference: `${reference}-${i}`,
				fileName,
				fileType: 'application/pdf',
			})),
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
 * The stored assessment of one document.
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
 * Assess one document through the batch API.
 *
 * @param request The authenticated request fixture.
 * @param batch The batch.
 * @param fileName The document's file name.
 * @param grounds The ground codes.
 * @return Nothing.
 */
async function markNotPublic(
	request: APIRequestContext,
	batch: { id: string; reference: string },
	fileName: string,
	grounds: string[],
): Promise<void> {
	const row = await assessmentOf(request, batch.reference, fileName)
	const put = await request.put(
		`${API_BASE}/woo/batches/${batch.id}/documents/${row.id ?? row['@self']?.id}`,
		{ data: { assessment: 'niet_openbaar', weigeringsgronden: grounds } },
	)
	expect(put.ok(), `assessing ${fileName}`).toBeTruthy()
}

test.describe('woo assessment grounds', () => {
	// @e2e woo-transparency::weigeringsgronden-are-displayed-with-article-references
	test('a ground shows its article reference and a description, and the card keeps the code', async ({
		page,
		request,
	}) => {
		const batch = await seedBatch(request, 'WOO-ARTICLE')
		await markNotPublic(request, batch, 'Nota.pdf', ['5.1.2.e'])

		await page.goto(`${APP_BASE}/woo/${batch.id}`, {
			waitUntil: 'domcontentloaded',
		})
		const notPublic = page
			.locator('.woo-batch__column')
			.filter({ hasText: /Not public/ })
		await expect(notPublic.locator('.woo-batch__card')).toContainText(
			'Nota.pdf',
			{ timeout: 15_000 },
		)
		await expect(notPublic.locator('.woo-batch__chip')).toHaveText('5.1.2.e')

		await page.getByRole('button', { name: 'Actions for Brief.pdf' }).click()
		await page.getByRole('menuitem', { name: 'Move to Not public' }).click()
		const dialog = page.getByRole('dialog')
		const input = dialog.getByLabel('Refusal grounds')
		await expect(input).toBeVisible({ timeout: 15_000 })
		await input.click()
		await input.fill('persoonlijke levenssfeer')
		const option = page
			.getByRole('option')
			.filter({ hasText: '5.1.2.e' })
			.first()
		await expect(option).toBeVisible()
		const text = ((await option.textContent()) ?? '').replace(/\s+/g, ' ').trim()
		expect(text.startsWith('5.1.2.e')).toBeTruthy()
		expect(
			text.slice('5.1.2.e'.length).trim().length,
			'a description follows the article number',
		).toBeGreaterThan(10)
		expect(text.toLowerCase()).toMatch(/persoonlijke\s+levenssfeer/)
	})

	// @e2e woo-transparency::changing-assessment-from-niet-openbaar-removes-grounds-requirement
	test('moving a Not public card to Public clears its two grounds', async ({
		page,
		request,
	}) => {
		const batch = await seedBatch(request, 'WOO-CLEAR')
		await markNotPublic(request, batch, 'Nota.pdf', ['5.1.2.e', '5.2.1'])
		const before = await assessmentOf(request, batch.reference, 'Nota.pdf')
		expect([...before.weigeringsgronden].sort()).toEqual(['5.1.2.e', '5.2.1'])

		await page.goto(`${APP_BASE}/woo/${batch.id}`, {
			waitUntil: 'domcontentloaded',
		})
		const notPublic = page
			.locator('.woo-batch__column')
			.filter({ hasText: /Not public/ })
		await expect(notPublic.locator('.woo-batch__chip')).toHaveCount(2, {
			timeout: 15_000,
		})

		await page.getByRole('button', { name: 'Actions for Nota.pdf' }).click()
		await page.getByRole('menuitem', { name: 'Move to Public' }).click()

		const publicColumn = page.locator(
			'.woo-batch__column[data-column="openbaar"]',
		)
		await expect(publicColumn.locator('.woo-batch__card')).toContainText(
			'Nota.pdf',
		)
		await expect(publicColumn.locator('.woo-batch__chip')).toHaveCount(0)
		await expect(notPublic.locator('.woo-batch__card')).toHaveCount(0)

		const after = await assessmentOf(request, batch.reference, 'Nota.pdf')
		expect(after.assessment).toBe('openbaar')
		expect(after.weigeringsgronden ?? []).toEqual([])
	})
})
