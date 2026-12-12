/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Harvest conflicts: a policy per feed, the review queue and a field-by-field merge.
 *
 * WHAT THIS SPEC IS LOOKING FOR. An administrator picks a policy in the feed
 * modal and OpenRegister stores the matching `conflictStrategy`. A harvested
 * dataset that collides with a locally edited publication waits on the
 * "Harvest review" page. An editor takes the harvested title, keeps the local
 * summary and saves the merge; the publication carries exactly that and the
 * item leaves the queue. A bulk "Keep ours" over two items empties the queue
 * and leaves both publications as they were.
 *
 * DEPENDS ON. OpenRegister's sync-record routes
 * (`openregister/app-harvest-fetchers-and-flow-node` tasks 5.1 and 5.2), the
 * "Harvest feeds" settings section and feed modal of `harvest-feed-intake`
 * (with the policy of `harvest-conflict-policies` 1.1), the seeded mapping and
 * the review page and conflict modal of `harvest-conflict-policies` 2.x. Until both are on the instance this spec
 * fails at its first request; it is written now from the change's scenarios so
 * the build that adds them has its acceptance test waiting.
 *
 * @e2e openspec/changes/archive/2026-11-29-harvest-conflict-policies/specs/harvest-conflict-policies/spec.md#scenario-an-administrator-picks-a-policy
 * @e2e openspec/changes/archive/2026-11-29-harvest-conflict-policies/specs/harvest-conflict-policies/spec.md#scenario-an-editor-merges-one-field
 * @e2e openspec/changes/archive/2026-11-29-harvest-conflict-policies/specs/harvest-conflict-policies/spec.md#scenario-a-bulk-keep-ours-over-two-items
 */
import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'
import { BASE, Fixtures, newRunId } from './workflows/_fixtures.ts'

/** OpenRegister's API base path. */
const OR_API = '/index.php/apps/openregister/api'

/** The app's page base path. */
const APP = '/index.php/apps/opencatalogi'

/** The admin settings page that holds the "Harvest feeds" section. */
const SETTINGS_PAGE = '/index.php/settings/admin/opencatalogi#harvest'

/** The mapping the app seeds (harvest-feed-intake design D6), as the Mapping select lists it: by title. */
const SEEDED_MAPPING = 'DCAT dataset to publication (draft)'

/** The fixture catalogue of harvest-feed-intake task 3.1: three datasets. */
// OpenRegister's outbound guard refuses loopback and private addresses with no
// opt-in, so the instance cannot harvest its own DCAT feed: the default is this
// repository's copy on development, read from raw.githubusercontent.com (as in
// harvest-feed.spec.ts).
const FIXTURE_URL =
	process.env.HARVEST_FIXTURE_URL
	?? 'https://raw.githubusercontent.com/ConductionNL/opencatalogi/development/tests/fixtures/harvest/dcat-catalog.jsonld'

/**
 * Pick an option in a labelled select of the feed modal.
 *
 * @param page The admin page.
 * @param label The select's label.
 * @param option The option to pick.
 * @param search Text to type first, for a select whose list can outgrow the
 *     dialog: on an instance that holds many catalogues the wanted one renders
 *     below the clipped dropdown and the click never lands.
 */
async function pick(
	page: Page,
	label: string,
	option: string | RegExp,
	search?: string,
): Promise<void> {
	const input = page.getByRole('dialog').getByLabel(label)
	await input.click()
	if (search !== undefined) {
		await input.fill(search)
	}
	// Filter on the text: NcSelect's ellipsised option renders its label as two
	// block spans, so its accessible name does not read as the label (harvest-feed.spec.ts).
	await page.getByRole('option').filter({ hasText: option }).first().click()
}

/**
 * Create a harvest feed (an OpenRegister source) through "New" in the
 * "Harvest feeds" settings section and the feed modal, with a conflict
 * policy, and answer its id.
 *
 * @param page The admin page.
 * @param name The feed's name.
 * @param policy The policy label to pick.
 * @param catalogue The title of the catalogue the feed fills.
 * @return The source id.
 */
async function createFeedWithPolicy(
	page: Page,
	name: string,
	policy: string,
	catalogue: string,
): Promise<string> {
	await page.goto(`${BASE}${SETTINGS_PAGE}`, { waitUntil: 'domcontentloaded' })
	const section = page.locator('#section-harvest-feeds')
	await expect(
		section.getByRole('heading', { name: 'Harvest feeds' }),
	).toBeVisible({ timeout: 30_000 })
	await section.getByRole('button', { name: 'New' }).click()
	const modal = page.getByRole('dialog')
	await modal.getByLabel('Name').fill(name)
	await modal.getByLabel('Source URL').fill(FIXTURE_URL)
	await pick(page, 'Catalogue', catalogue, catalogue)
	await pick(page, 'Schema', 'publication')
	await pick(page, 'Mapping', SEEDED_MAPPING)
	// The fixture predates the DCAT-AP-NL shape (no dcat:theme and the like), so
	// the feed reads it unvalidated; a refused dataset is harvest-observability's scenario.
	await modal
		.getByRole('switch', { name: 'Validate datasets' })
		.uncheck({ force: true })
	// NcCheckboxRadioSwitch lays its label span over the input; the click lands on the label.
	await modal.getByRole('radio', { name: policy }).check({ force: true })
	// The modal posts through generateUrl, which leaves /index.php out on an
	// instance with pretty URLs, so match the route without it.
	const saved = page.waitForResponse(
		(r) =>
			r.url().includes('/apps/opencatalogi/api/harvest/feeds')
			&& r.request().method() === 'POST',
	)
	await modal.getByRole('button', { name: 'Save' }).click()
	const response = await saved
	expect(
		response.ok(),
		`saving the feed: ${response.status()} ${await response.text()}`,
	).toBe(true)
	const body = await response.json()
	return String(body.id ?? body.source?.id)
}

/**
 * Run a source once and wait until OpenRegister reports the run finished.
 *
 * @param request The authenticated request context.
 * @param sourceId The source.
 */
async function runOnce(request: APIRequestContext, sourceId: string): Promise<void> {
	const lastSyncDate = async (): Promise<string | null> => {
		const runs = await request.get(`${OR_API}/sources/${sourceId}`)
		return (await runs.json()).lastSyncDate ?? null
	}
	// A second run starts from the first run's date, so wait for a NEW one.
	const before = await lastSyncDate()
	const started = await request.post(`${OR_API}/sources/${sourceId}/sync`)
	expect(started.ok(), `starting the run: ${started.status()}`).toBe(true)
	// A source without a flow runs inside the request and answers its summary.
	if (typeof (await started.json().catch(() => ({}))).status === 'string') {
		return
	}
	await expect.poll(lastSyncDate, { timeout: 60_000 }).not.toBe(before)
}

/**
 * The conflict records of a source.
 *
 * @param request The authenticated request context.
 * @param sourceId The source.
 * @return The records.
 */
async function conflicts(
	request: APIRequestContext,
	sourceId: string,
): Promise<Array<Record<string, unknown>>> {
	const answer = await request.get(
		`${OR_API}/sources/${sourceId}/sync-records?status=conflict`,
	)
	expect(answer.ok()).toBe(true)
	const body = await answer.json()
	return body.results ?? body
}

/**
 * The publications a source's runs created, by the dataset they came from.
 *
 * @param request The authenticated request context.
 * @param sourceId The source.
 * @return Object uuid per external id.
 */
async function harvested(
	request: APIRequestContext,
	sourceId: string,
): Promise<Map<string, string>> {
	const answer = await request.get(`${OR_API}/sources/${sourceId}/sync-records`)
	expect(answer.ok()).toBe(true)
	const body = await answer.json()
	const records = (body.results ?? body) as Array<Record<string, unknown>>
	const objects = new Map<string, string>()
	for (const record of records) {
		if (typeof record.objectUuid === 'string' && record.objectUuid !== '') {
			objects.set(String(record.externalId), record.objectUuid)
		}
	}
	return objects
}

/**
 * The register and schema a source writes into.
 *
 * @param request The authenticated request context.
 * @param sourceId The source.
 * @return The object path prefix.
 */
async function targetOf(
	request: APIRequestContext,
	sourceId: string,
): Promise<string> {
	const source = await (await request.get(`${OR_API}/sources/${sourceId}`)).json()
	return `${OR_API}/objects/${source.targetRegister}/${source.targetSchema}`
}

test.describe('Harvest conflicts', () => {
	const fx = new Fixtures()
	const sources: string[] = []
	/** Harvested publications, deleted after each test so the next feed's first run starts clean. */
	const harvestedObjects: string[] = []
	let catalogue = ''

	test.beforeAll(async () => {
		await fx.init()
		catalogue = (
			await fx.createCatalog('Harvest conflicts', {
				slug: `${fx.prefix}-harvest-conflicts`,
			})
		).title
	})

	test.afterEach(async ({ request }) => {
		for (const path of harvestedObjects.splice(0)) {
			await request.delete(path)
		}
	})

	test.afterAll(async ({ request }) => {
		for (const id of sources) {
			await request.delete(`${OR_API}/sources/${id}`)
		}
		await fx.cleanupAll()
		await fx.dispose()
	})

	// @e2e harvest-conflict-policies::an-administrator-picks-a-policy
	test('an administrator picks a policy and OpenRegister stores its strategy', async ({
		page,
		request,
	}) => {
		const id = await createFeedWithPolicy(
			page,
			`policy-${newRunId()}`,
			'Keep ours, store theirs aside',
			catalogue,
		)
		sources.push(id)

		const source = await (await request.get(`${OR_API}/sources/${id}`)).json()
		expect(source.conflictStrategy).toBe('local-wins')
		expect(source.conflictRules ?? null).toBeNull()
	})

	// @e2e harvest-conflict-policies::an-editor-merges-one-field
	test('an editor merges one field and the item leaves the queue', async ({
		page,
		request,
	}) => {
		const run = newRunId()
		const id = await createFeedWithPolicy(
			page,
			`merge-${run}`,
			'Ask a person',
			catalogue,
		)
		sources.push(id)

		// First run harvests the datasets into publications; a local edit, then a re-run, collides.
		await runOnce(request, id)
		const target = await targetOf(request, id)
		const objects = await harvested(request, id)
		harvestedObjects.push(
			...[...objects.values()].map((uuid) => `${target}/${uuid}`),
		)
		const [externalId, uuid] = objects.entries().next().value ?? []
		expect(uuid, 'the first run harvested a publication').toBeTruthy()
		const publicationPath = `${target}/${uuid}`
		// Two fields the seeded mapping writes (title, description), so both collide.
		const local = await request.patch(publicationPath, {
			data: { title: `Local title ${run}`, description: 'Local description' },
		})
		expect(local.ok()).toBe(true)
		await runOnce(request, id)
		expect((await conflicts(request, id)).length).toBeGreaterThan(0)

		await page.goto(`${BASE}${APP}/harvest/review`)
		await page
			.getByRole('row', { name: new RegExp(`Local title ${run}`) })
			.getByRole('button', { name: 'Decide' })
			.click()
		const modal = page.getByRole('dialog')
		await modal.getByLabel('Keep for title').click()
		await page.getByRole('option', { name: 'Harvested' }).click()
		await modal.getByLabel('Keep for description').click()
		await page.getByRole('option', { name: 'Ours' }).click()
		await modal.getByRole('button', { name: 'Save the merge' }).click()
		await expect(modal).toBeHidden()

		const merged = await (await request.get(publicationPath)).json()
		expect(merged.title).not.toBe(`Local title ${run}`)
		expect(merged.description).toBe('Local description')
		// This item left the queue. Other datasets of the same fixture may wait as a
		// pre-existing claim when an earlier harvest of it is still on the instance.
		expect(
			(await conflicts(request, id)).map((record) => record.externalId),
		).not.toContain(externalId)
	})

	// @e2e harvest-conflict-policies::a-bulk-keep-ours-over-two-items
	test('a bulk keep-ours over two items empties the queue', async ({
		page,
		request,
	}) => {
		const run = newRunId()
		const id = await createFeedWithPolicy(
			page,
			`bulk-${run}`,
			'Ask a person',
			catalogue,
		)
		sources.push(id)

		await runOnce(request, id)
		const target = await targetOf(request, id)
		const objects = [...(await harvested(request, id)).entries()]
		harvestedObjects.push(...objects.map(([, uuid]) => `${target}/${uuid}`))
		expect(
			objects.length,
			'the first run harvested two publications or more',
		).toBeGreaterThanOrEqual(2)
		const [first, second] = objects.slice(0, 2).map(([externalId, uuid]) => ({
			externalId,
			id: uuid,
			path: `${target}/${uuid}`,
		}))
		for (const publication of [first, second]) {
			await request.patch(publication.path, {
				data: { title: `Ours ${publication.id}` },
			})
		}
		await runOnce(request, id)
		expect((await conflicts(request, id)).length).toBeGreaterThanOrEqual(2)

		await page.goto(`${BASE}${APP}/harvest/review`)
		for (const publication of [first, second]) {
			await page
				.getByRole('row', { name: new RegExp(`Ours ${publication.id}`) })
				.getByRole('checkbox')
				.check()
		}
		await page.getByRole('button', { name: 'Keep ours' }).click()
		// The page lists every feed's conflicts, so other items may still wait:
		// these two rows leave the page and leave this feed's queue.
		for (const publication of [first, second]) {
			await expect(
				page.getByRole('row', {
					name: new RegExp(`Ours ${publication.id}`),
				}),
			).toHaveCount(0)
		}
		const waiting = (await conflicts(request, id)).map(
			(record) => record.externalId,
		)
		expect(waiting).not.toContain(first.externalId)
		expect(waiting).not.toContain(second.externalId)

		for (const publication of [first, second]) {
			const kept = await (await request.get(publication.path)).json()
			expect(kept.title).toBe(`Ours ${publication.id}`)
		}
	})
})
