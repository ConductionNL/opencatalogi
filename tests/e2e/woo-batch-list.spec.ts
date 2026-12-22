/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * woo-batch-list: the Woo section lists every batch in a table, one row per
 * batch with its case reference, status, documents and creation date, and a
 * click on a row opens the batch.
 *
 * WHAT IT SETS UP. Two batches through `POST /api/woo/batches`, one with two
 * documents and one with one, each with a case reference of its own.
 *
 * KNOWN GAP. The generic index shows the batch's documents as a list of ids
 * and has no progress column; the spec's "progress" part is not asserted here.
 *
 * @e2e woo-transparency::woo-batch-list-view
 */
import type { APIRequestContext } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'

const APP_BASE = '/apps/opencatalogi'
const API_BASE = '/index.php/apps/opencatalogi/api'

/**
 * Create a batch of the given number of documents.
 *
 * @param request The authenticated request fixture.
 * @param reference The case reference.
 * @param count How many documents.
 * @return The batch id and its document ids.
 */
async function seed(
	request: APIRequestContext,
	reference: string,
	count: number,
): Promise<{ id: string; documents: string[] }> {
	const created = await request.post(`${API_BASE}/woo/batches`, {
		data: {
			caseReference: reference,
			documents: Array.from({ length: count }, (_, i) => ({
				documentReference: `${reference}-${i + 1}`,
				fileName: `doc-${i + 1}.pdf`,
				fileType: 'application/pdf',
			})),
		},
	})
	expect(created.status(), 'creating a batch must succeed').toBe(201)
	const body = await created.json()
	return { id: String(body.id), documents: body.documents }
}

test.describe('woo-batch-list', () => {
	test('every batch is a table row with its reference, status, documents and date, and opens on click', async ({
		page,
		request,
	}) => {
		const run = Date.now()
		const refA = `WOO-LIST-A-${run}`
		const refB = `WOO-LIST-B-${run}`
		const a = await seed(request, refA, 2)
		const b = await seed(request, refB, 1)

		await page.goto(`${APP_BASE}/woo?_search=WOO-LIST-`, {
			waitUntil: 'domcontentloaded',
		})
		const rowA = page.getByRole('row').filter({ hasText: refA })
		const rowB = page.getByRole('row').filter({ hasText: refB })
		await expect(rowA).toBeVisible({ timeout: 20_000 })
		await expect(rowB).toBeVisible()

		const headers = await page.getByRole('columnheader').allInnerTexts()
		for (const name of ['Case Reference', 'Status', 'Documents', 'Created At']) {
			expect(headers, `the table has a ${name} column`).toContain(name)
		}

		// Status, the batch's documents (each id once) and a creation date.
		await expect(rowA).toContainText('in_progress')
		for (const docId of a.documents) {
			await expect(rowA).toContainText(docId)
		}
		for (const docId of b.documents) {
			await expect(rowB).toContainText(docId)
		}
		await expect(rowB).not.toContainText(a.documents[0])
		await expect(rowA).toContainText(/ago|\d{4}/)

		await rowB.getByTestId('cn-row-link').click()
		await expect(page).toHaveURL(new RegExp(`/woo/${b.id}(\\?|$)`), {
			timeout: 15_000,
		})
		await expect(page.locator('.woo-batch')).toContainText(refB, {
			timeout: 15_000,
		})
	})
})
