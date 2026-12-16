/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Publish now from the publication page, as an editor sees it.
 *
 * WHAT THIS SPEC IS LOOKING FOR. On an approved publication the editor presses
 * Publish now on its page. With no documents the page asks a second time: the
 * dialog names the problem and its Publish button stays off until the editor
 * ticks the confirmation; confirming makes the page read Public. With one
 * document reference there is no warning, and the page reads Public at once.
 *
 * Complements publication-schedule-guards.spec.ts, which drives the same rule
 * through the API.
 *
 * @spec openspec/specs/publications/spec.md
 */
import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'
import { publicationCatalog } from './publication-catalog.ts'

const APP_BASE = '/index.php/apps/opencatalogi'
const OBJECTS = '/index.php/apps/openregister/api/objects/publication/publication'
const REFERENCES =
	'/index.php/apps/openregister/api/objects/publication/documentReference'
const RUN = Date.now().toString(36)

/**
 * Open a publication's page and bring its Visibility card into view. The card
 * sits below the fold and the detail grid mounts a widget only on scroll.
 *
 * @param page The page.
 * @param path The publication page path.
 */
async function openVisibility(page: Page, path: string): Promise<void> {
	await page.goto(path)
	const card = page.getByTestId('publication-visibility')
	await expect(page.locator('[gs-id]').first()).toBeAttached({ timeout: 30_000 })
	await page.mouse.move(800, 400)
	await expect(async () => {
		await page.mouse.wheel(0, 400)
		await expect(card).toBeVisible({ timeout: 500 })
	}).toPass({ timeout: 30_000 })
}

test.describe('Publish now from the publication page', () => {
	test.describe.configure({ mode: 'serial' })
	test.setTimeout(120_000)

	const created: string[] = []
	const references: string[] = []
	let catalogSlug = ''

	/**
	 * Create an approved publication, as it is after review.
	 *
	 * @param request The admin API context.
	 * @param name A name suffix.
	 * @return The publication id.
	 */
	async function approved(
		request: APIRequestContext,
		name: string,
	): Promise<string> {
		const res = await request.post(OBJECTS, {
			data: {
				title: `E2E publish dialog ${name} ${RUN}`,
				summary: 'A publication for the publish dialog check.',
				description: 'Created by publication-publish-dialog.spec.ts.',
			},
		})
		expect(res.ok(), await res.text()).toBe(true)
		const body = await res.json()
		const id = String(body.id ?? body['@self']?.id ?? '')
		created.push(id)
		for (const status of ['in_review', 'approved']) {
			const moved = await request.patch(`${OBJECTS}/${id}`, {
				data: { status },
			})
			expect(moved.ok(), `${name} to ${status}: ${await moved.text()}`).toBe(
				true,
			)
		}
		return id
	}

	test.beforeAll(async ({ request }) => {
		catalogSlug = (await publicationCatalog(request, `ppd-${RUN}`)).slug
	})

	test.afterAll(async ({ request }) => {
		for (const id of references) {
			await request.delete(`${REFERENCES}/${id}`).catch(() => undefined)
		}
		for (const id of created) {
			await request.delete(`${OBJECTS}/${id}`).catch(() => undefined)
		}
	})

	// @e2e publications::publishing-with-no-documents-asks-twice
	test('publishing with no documents asks twice', async ({ page, request }) => {
		const id = await approved(request, 'no-documents')
		await openVisibility(
			page,
			`${APP_BASE}/publications/${encodeURIComponent(catalogSlug)}/${id}`,
		)
		await expect(page.getByTestId('publication-visibility-state')).toHaveText(
			'Approved: ready to publish.',
		)

		await page.getByTestId('publication-publish-now').click()

		const dialog = page.getByTestId('publish-without-documents-dialog')
		await expect(
			dialog.getByTestId('publish-without-documents-warning'),
		).toContainText('has no documents')
		const confirm = dialog.getByTestId('publish-without-documents-confirm')
		await expect(
			confirm,
			'Publish stays off until the tick is set',
		).toBeDisabled()
		const stored = await (await request.get(`${OBJECTS}/${id}`)).json()
		expect(stored.status, 'nothing is published yet').toBe('approved')

		await dialog
			.getByRole('checkbox', { name: 'Publish it without documents' })
			.check({ force: true })
		await expect(confirm).toBeEnabled()
		await confirm.click()

		await expect(page.getByTestId('publication-visibility-state')).toHaveText(
			'Public.',
		)
		const after = await (await request.get(`${OBJECTS}/${id}`)).json()
		expect(after.status, 'after confirming, the publication is public').toBe(
			'published',
		)
	})

	// @e2e publications::a-reference-counts-as-a-document
	// @e2e publications::publish-now-moves-the-lifecycle
	test('a reference counts as a document and Publish now makes the page read Public', async ({
		page,
		request,
	}) => {
		const id = await approved(request, 'one-reference')
		const ref = await request.post(REFERENCES, {
			data: {
				title: `E2E reference ${RUN}`,
				url: 'https://example.org/besluit.pdf',
				format: 'pdf',
				publication: id,
			},
		})
		expect(ref.ok(), await ref.text()).toBe(true)
		const body = await ref.json()
		references.push(String(body.id ?? body['@self']?.id ?? ''))

		await openVisibility(
			page,
			`${APP_BASE}/publications/${encodeURIComponent(catalogSlug)}/${id}`,
		)
		await expect(
			page.getByTestId('publication-visibility-documents'),
		).toHaveText('Documents to publish: 1')

		await page.getByTestId('publication-publish-now').click()

		await expect(page.getByTestId('publication-visibility-state')).toHaveText(
			'Public.',
		)
		await expect(
			page.getByTestId('publish-without-documents-dialog'),
			'no warning for a publication with a reference',
		).toHaveCount(0)
		const after = await (await request.get(`${OBJECTS}/${id}`)).json()
		expect(after.status).toBe('published')
		expect(after.publicationDate, 'its publication date is set').toBeTruthy()
		expect(after.firstReleasedAt, 'its first release is recorded').toBeTruthy()
	})
})
