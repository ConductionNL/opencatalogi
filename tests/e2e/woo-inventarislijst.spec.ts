/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * woo-transparency, requirement Inventarislijst generation: an officer opens a
 * Woo batch whose three documents were assessed openbaar, deels openbaar and
 * niet openbaar, clicks "Download inventarislijst (CSV)" on the batch page and
 * gets a UTF-8 CSV with a BOM, the municipal column names, one numbered row
 * per document in every category, and the refusal grounds of a withheld
 * document separated by semicolons.
 *
 * The batch is created through `POST /api/woo/batches` and the assessments are
 * saved through the assessment PUT, as woo-document-assessment.spec.ts does;
 * the download itself is the button on the page.
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'

const APP_BASE = '/index.php/apps/opencatalogi'
const API_BASE = '/index.php/apps/opencatalogi/api'
const ASSESSMENTS =
	'/index.php/apps/openregister/api/objects/publication/wooAssessment'

const FILES = [
	'Besluit op Woo-verzoek.pdf',
	'Mail met bewoners.pdf',
	'Notitie wethouder.pdf',
]

/**
 * A batch of three documents, assessed openbaar, deels openbaar (one ground)
 * and niet openbaar (two grounds).
 *
 * @param request The authenticated request fixture.
 * @return The batch id and the grounds given to the withheld document.
 */
async function seedAssessedBatch(
	request: APIRequestContext,
): Promise<{ id: string; reference: string; grounds: string[]; partial: string }> {
	const reference = `WOO-INV-${Date.now()}`
	const created = await request.post(`${API_BASE}/woo/batches`, {
		data: {
			caseReference: reference,
			documents: FILES.map((fileName, index) => ({
				documentReference: `${reference}-${index + 1}`,
				fileName,
				fileType: 'application/pdf',
			})),
		},
	})
	expect(created.status(), 'creating a batch must succeed').toBe(201)
	const batch = await created.json()
	const id = String(batch.id ?? batch.uuid ?? batch['@self']?.id)

	const list = await request.get(ASSESSMENTS, {
		params: { caseReference: reference, _limit: '50' },
	})
	expect(list.status()).toBe(200)
	const docs = ((await list.json()).results ?? []) as Array<Record<string, any>>
	expect(docs).toHaveLength(3)
	const idOf = (fileName: string): string => {
		const doc = docs.find((row) => row.fileName === fileName)
		expect(doc, `the batch holds ${fileName}`).toBeTruthy()
		return String(doc!.id ?? doc!.uuid ?? doc!['@self']?.id)
	}

	const catalogue = await (
		await request.get(`${API_BASE}/woo/weigeringsgronden`)
	).json()
	const articles = (catalogue.results as Array<Record<string, any>>).map(
		(ground) => String(ground.article),
	)
	expect(articles.length).toBeGreaterThan(1)
	const grounds = [articles[0], articles[1]]
	const partial = articles[1]

	const save = async (fileName: string, data: Record<string, unknown>) => {
		const put = await request.put(
			`${API_BASE}/woo/batches/${id}/documents/${idOf(fileName)}`,
			{ data },
		)
		expect(put.ok(), `saving ${fileName} must succeed`).toBeTruthy()
	}
	await save(FILES[0], { assessment: 'openbaar' })
	await save(FILES[1], {
		assessment: 'deels_openbaar',
		weigeringsgronden: [partial],
	})
	await save(FILES[2], {
		assessment: 'niet_openbaar',
		weigeringsgronden: grounds,
	})

	return { id, reference, grounds, partial }
}

/**
 * Click a download button on the batch page and read the file it gives.
 *
 * @param page The page.
 * @param name The button's accessible name.
 * @return The downloaded bytes.
 */
async function download(page: Page, name: string): Promise<Buffer> {
	const button = page.getByRole('link', { name }).or(
		page.getByRole('button', { name }),
	)
	await expect(button.first()).toBeVisible({ timeout: 15_000 })
	const [file] = await Promise.all([
		page.waitForEvent('download'),
		button.first().click(),
	])
	const path = await file.path()
	expect(path, 'the download must be saved').toBeTruthy()
	const { readFile } = await import('node:fs/promises')
	return readFile(path as string)
}

/**
 * Split one CSV line into its fields (quoted fields may hold commas).
 *
 * @param line The CSV line.
 * @return The fields.
 */
function fields(line: string): string[] {
	const out: string[] = []
	let current = ''
	let quoted = false
	for (let i = 0; i < line.length; i++) {
		const char = line[i]
		if (quoted) {
			if (char === '"' && line[i + 1] === '"') {
				current += '"'
				i++
			} else if (char === '"') {
				quoted = false
			} else {
				current += char
			}
		} else if (char === '"') {
			quoted = true
		} else if (char === ',') {
			out.push(current)
			current = ''
		} else {
			current += char
		}
	}
	out.push(current)
	return out
}

test.describe('Woo inventarislijst download', () => {
	test('the CSV from the batch page lists every document with its assessment and grounds', async ({
		page,
		request,
	}) => {
		// @e2e woo-transparency::generate-inventarislijst
		// @e2e woo-transparency::inventarislijst-includes-all-documents-regardless-of-assessment
		// @e2e woo-transparency::inventarislijst-csv-export
		const batch = await seedAssessedBatch(request)

		await page.goto(`${APP_BASE}/woo/${batch.id}`, {
			waitUntil: 'domcontentloaded',
		})
		await expect(page.getByRole('heading', { level: 2 })).toContainText(
			batch.reference,
			{ timeout: 20_000 },
		)

		const bytes = await download(page, 'Download inventarislijst (CSV)')

		// UTF-8 with a BOM.
		expect([...bytes.subarray(0, 3)]).toEqual([0xef, 0xbb, 0xbf])
		const text = bytes.subarray(3).toString('utf8')
		const lines = text.split(/\r?\n/).filter((line) => line !== '')

		// The municipal column headers, in order.
		expect(fields(lines[0])).toEqual([
			'Volgnummer',
			'Document',
			'Datum',
			'Beoordeling',
			'Weigeringsgronden',
		])

		// Every document, whatever its assessment, numbered from 1.
		const rows = lines.slice(1).map(fields)
		expect(rows).toHaveLength(3)
		expect(rows.map((row) => row[0])).toEqual(['1', '2', '3'])
		expect(rows.map((row) => row[1]).sort()).toEqual([...FILES].sort())

		const byFile = new Map(rows.map((row) => [row[1], row]))
		// The three categories read apart.
		expect(byFile.get(FILES[0])![3]).toBe('Openbaar')
		expect(byFile.get(FILES[1])![3]).toBe('Deels openbaar')
		expect(byFile.get(FILES[2])![3]).toBe('Niet openbaar')

		// A dated assessment, a public document without grounds, and the
		// withheld document's two grounds separated by a semicolon.
		for (const row of rows) {
			expect(row[2]).toMatch(/^\d{4}-\d{2}-\d{2}$/)
		}
		expect(byFile.get(FILES[0])![4]).toBe('')
		expect(byFile.get(FILES[1])![4]).toBe(batch.partial)
		expect(
			byFile
				.get(FILES[2])![4]
				.split(';')
				.map((ground) => ground.trim()),
		).toEqual(batch.grounds)
	})
})
