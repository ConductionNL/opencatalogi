/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * woo-transparency, the gate in front of review (REQ-CRG-001). The batch page
 * offers "Mark ready for review" only when every document of the batch has an
 * assessment: one document still to be assessed hides the action, and it
 * shows once the last document is assessed.
 */

import type { APIRequestContext } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'

const APP_BASE = '/index.php/apps/opencatalogi'
const API_BASE = '/index.php/apps/opencatalogi/api'
const OBJECTS = '/index.php/apps/openregister/api/objects/publication'

const FILES = ['Een.pdf', 'Twee.pdf', 'Drie.pdf']

/**
 * A batch of three documents, none assessed yet.
 *
 * @param request The signed-in request context.
 * @return The batch id and its case reference.
 */
async function seedBatch(
	request: APIRequestContext,
): Promise<{ id: string; reference: string }> {
	const reference = `WOO-GATE-${Date.now()}`
	const created = await request.post(`${API_BASE}/woo/batches`, {
		data: {
			caseReference: reference,
			documents: FILES.map((fileName) => ({
				documentReference: `${reference}-${fileName}`,
				fileName,
				fileType: 'application/pdf',
			})),
		},
	})
	expect(created.status(), await created.text()).toBe(201)
	const batch = await created.json()
	return {
		id: String(batch.id ?? batch.uuid ?? batch['@self']?.id),
		reference,
	}
}

/**
 * Assess the named documents of the batch as public.
 *
 * @param request The signed-in request context.
 * @param reference The batch's case reference.
 * @param names The file names to assess.
 */
async function assessPublic(
	request: APIRequestContext,
	reference: string,
	names: string[],
): Promise<void> {
	const listed = await request.get(`${OBJECTS}/wooAssessment`, {
		params: { caseReference: reference, _limit: '20' },
	})
	const rows = ((await listed.json())?.results ?? []) as Array<Record<string, any>>
	for (const row of rows.filter((r) => names.includes(r.fileName))) {
		const rowId = String(row.id ?? row['@self']?.id)
		const saved = await request.patch(`${OBJECTS}/wooAssessment/${rowId}`, {
			data: { assessment: 'openbaar' },
		})
		expect(saved.ok(), await saved.text()).toBe(true)
	}
}

test.describe('woo review gate', () => {
	// @e2e woo-transparency::an-unassessed-document-blocks-the-review
	test('one document still to be assessed hides "Mark ready for review"', async ({
		page,
		request,
	}) => {
		const batch = await seedBatch(request)
		await assessPublic(request, batch.reference, ['Een.pdf', 'Twee.pdf'])

		await page.goto(`${APP_BASE}/woo/${batch.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await expect(page.locator('.woo-batch__card')).toHaveCount(3, {
			timeout: 15_000,
		})
		await expect(
			page.getByRole('button', { name: 'Mark ready for review' }),
		).toHaveCount(0)
		// The page is loaded: the other batch actions are there.
		await expect(
			page.getByRole('link', { name: 'Download inventarislijst (CSV)' }),
		).toBeVisible()

		// The same batch once the third document is assessed: the action appears.
		await assessPublic(request, batch.reference, ['Drie.pdf'])
		await page.reload({ waitUntil: 'domcontentloaded' })
		await expect(page.locator('.woo-batch__card')).toHaveCount(3, {
			timeout: 15_000,
		})
		await expect(
			page.getByRole('button', { name: 'Mark ready for review' }),
		).toBeVisible({ timeout: 15_000 })
	})
})
