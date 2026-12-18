/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * woo-transparency, the approval gate in front of publishing (REQ-WBP-002).
 * A batch whose every document is assessed openbaar and that was marked ready
 * for review, but whose approval chain has recorded no completed approval, is
 * refused by `POST /api/woo/batches/{id}/publish`: the answer is an error, no
 * publication is created for the batch's case reference, and the batch stays
 * `ready_for_review`.
 *
 * The batch is created, assessed and marked ready for review through the
 * app's own API, as woo-review-gate.spec.ts does; the refusal is read from the
 * publish call and the publication register.
 *
 * @e2e woo-transparency::not-approved
 */

import type { APIRequestContext } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'

const API_BASE = '/index.php/apps/opencatalogi/api'
const OBJECTS = '/index.php/apps/openregister/api/objects/publication'

const FILES = ['Besluit.pdf', 'Bijlage.pdf']

/**
 * A batch of two documents, both assessed openbaar and marked ready for review.
 *
 * @param request The signed-in request context.
 * @return The batch id and its case reference.
 */
async function seedReadyBatch(
	request: APIRequestContext,
): Promise<{ id: string; reference: string }> {
	const reference = `WOO-NOAPPROVAL-${Date.now()}`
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
	const id = String(batch.id ?? batch.uuid ?? batch['@self']?.id)

	const listed = await request.get(`${OBJECTS}/wooAssessment`, {
		params: { caseReference: reference, _limit: '20' },
	})
	const rows = ((await listed.json())?.results ?? []) as Array<Record<string, any>>
	expect(rows).toHaveLength(FILES.length)
	for (const row of rows) {
		const rowId = String(row.id ?? row['@self']?.id)
		const saved = await request.put(
			`${API_BASE}/woo/batches/${id}/documents/${rowId}`,
			{ data: { assessment: 'openbaar' } },
		)
		expect(saved.ok(), await saved.text()).toBe(true)
	}

	const ready = await request.post(
		`${API_BASE}/woo/batches/${id}/ready-for-review`,
	)
	expect(ready.ok(), await ready.text()).toBe(true)

	return { id, reference }
}

test.describe('woo publish gate', () => {
	// @e2e woo-transparency::not-approved
	test('a batch in review without a completed approval cannot be published', async ({
		request,
	}) => {
		const batch = await seedReadyBatch(request)

		const published = await request.post(
			`${API_BASE}/woo/batches/${batch.id}/publish`,
		)
		expect(
			published.status(),
			'the publish must be refused',
		).toBeGreaterThanOrEqual(400)
		expect(published.status()).toBeLessThan(500)
		const body = await published.json()
		expect(
			String(body.error ?? ''),
			'the refusal names the missing approval',
		).toMatch(/approv/i)

		// No publication was created for this batch.
		const publications = await request.get(`${OBJECTS}/publication`, {
			params: { _search: batch.reference, _limit: '20' },
		})
		if (publications.ok()) {
			const rows = ((await publications.json())?.results ?? []) as unknown[]
			expect(
				rows.filter((row) => JSON.stringify(row).includes(batch.reference)),
			).toHaveLength(0)
		}

		// The batch is still waiting for its review.
		const after = await request.get(`${API_BASE}/woo/batches/${batch.id}`)
		expect(after.ok()).toBe(true)
		const state = await after.json()
		expect(String(state.status ?? state.batch?.status)).toBe('ready_for_review')
	})
})
