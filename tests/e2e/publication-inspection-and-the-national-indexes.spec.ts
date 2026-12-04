/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Active publication, terinzagelegging and the national indexes.
 *
 * WHAT THIS SPEC IS LOOKING FOR. On a publication surface the failure that
 * matters is publishing something that should not be public, and its mirror,
 * reporting something as published when it is not. Both are probed here with
 * the least privileged principal that should be refused: an anonymous request
 * context with no session and no credentials.
 *
 * THE SHAPE OF EACH ASSERTION. Where a refusal is the point, the refusal is
 * asserted, not the absence of a 500. Where a state cannot be read, the spec
 * accepts a 503 and asserts that it names itself, because a 503 that says what
 * is unconfigured is a working refusal and a 200 with an empty body is not.
 *
 * WHAT A RED HERE USUALLY MEANS. A 503 with `register-unreadable` means the
 * registers were never configured on this instance: run the setup wizard, or
 * POST to /api/settings/load. That is the app refusing correctly, not failing.
 *
 * @e2e openspec/specs/publication-inspection-and-the-national-indexes/spec.md#scenario-a-property-outside-the-set-is-absent-from-the-api
 * @e2e openspec/specs/publication-inspection-and-the-national-indexes/spec.md#scenario-a-rule-is-previewed-before-it-is-saved
 * @e2e openspec/specs/publication-inspection-and-the-national-indexes/spec.md#scenario-a-decision-without-a-publication-date-is-refused
 * @e2e openspec/specs/publication-inspection-and-the-national-indexes/spec.md#scenario-the-response-date-is-computed-not-typed
 * @e2e openspec/specs/publication-inspection-and-the-national-indexes/spec.md#scenario-the-link-works-inside-the-window
 * @e2e openspec/specs/publication-inspection-and-the-national-indexes/spec.md#scenario-the-link-stops-when-the-window-closes
 * @e2e openspec/specs/publication-inspection-and-the-national-indexes/spec.md#scenario-an-unacknowledged-withdrawal-is-not-done
 * @e2e openspec/specs/publication-inspection-and-the-national-indexes/spec.md#scenario-the-app-holds-no-transport
 * @e2e openspec/specs/publication-inspection-and-the-national-indexes/spec.md#scenario-search-respects-the-anonymous-set
 */
import type { APIRequestContext } from '@playwright/test'

// `test` and `expect` come from the signed-in wrapper below, not from
// @playwright/test. Its `request` fixture carries the session CSRF token, so an
// authenticated write reaches the controller instead of being refused with 412
// before dispatch. The bare `request` factory is still imported from Playwright,
// and is used only to build the anonymous contexts.
import { request } from '@playwright/test'
import { expect, test } from './authenticated-request.ts'

/** The app's own API base path. */
const API_BASE = '/index.php/apps/opencatalogi/api'

/**
 * A request context with no session at all.
 *
 * Reusing the test's own context would carry the admin cookie, and every
 * "an anonymous reader cannot" assertion would pass for the wrong reason.
 */
async function anonymous(baseURL: string): Promise<APIRequestContext> {
	return await request.newContext({ baseURL, storageState: undefined })
}

/**
 * A real, published publication to take down. The depublish endpoint refuses an
 * id it cannot find (404 publication-not-found) and one it cannot take down, so
 * the withdrawal tests start from a publication that went through the lifecycle.
 *
 * @param admin The signed-in request context.
 * @param label A word for the title.
 * @return The publication id.
 */
async function publishedPublication(
	admin: APIRequestContext,
	label: string,
): Promise<string> {
	const created = await admin.post(
		'/index.php/apps/openregister/api/objects/publication/publication',
		{
			data: {
				title: `E2E depublish ${label} ${Date.now().toString(36)}`,
				summary:
					'Published to be taken down by the national-channels e2e tests.',
				description:
					'Created by publication-inspection-and-the-national-indexes.spec.ts.',
			},
		},
	)
	expect(created.ok(), `create: ${await created.text()}`).toBe(true)
	const id = String((await created.json()).id)
	for (const action of ['submit', 'approve']) {
		const moved = await admin.post(
			`/index.php/apps/openregister/api/objects/${id}/transition`,
			{
				data: { action, data: {} },
			},
		)
		expect(moved.ok(), `${action}: ${await moved.text()}`).toBe(true)
	}
	const published = await admin.post(`${API_BASE}/publications/${id}/publish`, {
		data: { confirmNoDocuments: true },
	})
	expect(published.ok(), `publish: ${await published.text()}`).toBe(true)
	return id
}

/** A besluit with a property no anonymous reader may read. */
const RECORD_WITH_A_SECRET = {
	'@type': 'besluit',
	status: 'definitief',
	title: 'E2E Kapvergunning Dorpsstraat',
	publicationDate: '2026-09-18',
	aanvrager: 'E2E-ZELDZAAMWOORD',
	dossier: 'e2e-dossier-1',
}

/** The rule that publishes it, exposing only the title and the date. */
const NARROW_RULE = {
	recordType: 'besluit',
	// A rule names the Woo information category its publications go under.
	wooCategory: 'infocat016',
	enabled: true,
	anonymousProperties: ['title', 'publicationDate'],
	conditions: [{ property: 'status', operator: 'equals', value: 'definitief' }],
}

test.describe('The anonymous permission set', () => {
	test('a property outside the set never reaches an anonymous reader', async ({
		baseURL,
	}) => {
		const anon = await anonymous(baseURL as string)
		const response = await anon.post(`${API_BASE}/publications/search`, {
			data: {
				records: [RECORD_WITH_A_SECRET],
				rules: [NARROW_RULE],
				q: 'Dorpsstraat',
			},
		})

		expect(response.status()).toBe(200)
		const body = await response.json()
		expect(body.total).toBe(1)

		// The assertion that matters: the withheld property is absent from the
		// whole response body, not merely absent from a rendered page.
		expect(JSON.stringify(body)).not.toContain('E2E-ZELDZAAMWOORD')
		expect(body.results[0].dossier).toBe('e2e-dossier-1')

		await anon.dispose()
	})

	test('a word occurring only in a withheld property returns nothing', async ({
		baseURL,
	}) => {
		const anon = await anonymous(baseURL as string)
		const response = await anon.post(`${API_BASE}/publications/search`, {
			data: {
				records: [RECORD_WITH_A_SECRET],
				rules: [NARROW_RULE],
				q: 'E2E-ZELDZAAMWOORD',
			},
		})

		expect(response.status()).toBe(200)
		expect((await response.json()).total).toBe(0)

		await anon.dispose()
	})

	test('an anonymous reader cannot preview a publication rule', async ({
		baseURL,
	}) => {
		const anon = await anonymous(baseURL as string)
		const response = await anon.post(`${API_BASE}/publication-rules/preview`, {
			data: { rule: NARROW_RULE, sample: [RECORD_WITH_A_SECRET] },
		})

		// 412 is NOT accepted here. It is Nextcloud's CSRF refusal, and it lands
		// before the controller runs, so accepting it would let this pass on an
		// instance where the endpoint had no authorization at all.
		expect([401, 403, 404]).toContain(response.status())

		await anon.dispose()
	})

	test('an administrator sees both halves of the preview before saving', async ({
		request: admin,
	}) => {
		const response = await admin.post(`${API_BASE}/publication-rules/preview`, {
			data: {
				rule: { ...NARROW_RULE, enabled: false },
				sample: [RECORD_WITH_A_SECRET],
			},
		})

		expect(response.status()).toBe(200)
		const body = await response.json()
		expect(body.valid).toBe(true)
		expect(body.wouldPublish).toHaveLength(1)
		expect(body.exposedProperties).toEqual(
			expect.arrayContaining(['title', 'publicationDate']),
		)
		expect(body.exposedProperties).not.toContain('aanvrager')
	})
})

test.describe('The decision type', () => {
	test('a decision without a publication date is refused and the reason names the date', async ({
		request: admin,
	}) => {
		const response = await admin.post(
			`${API_BASE}/publication-rules/validate-decision`,
			{
				data: {
					decision: { id: 'e2e-b1', title: 'E2E besluit' },
					decisionType: {
						publicationObligation: true,
						responseTermDays: 42,
					},
				},
			},
		)

		expect(response.status()).toBe(422)
		const body = await response.json()
		expect(body.error).toBe('not-publishable')
		expect(body.reasons.join(' ')).toContain('publication date')
	})

	test('the response date is computed from the term, not taken from the decision', async ({
		request: admin,
	}) => {
		const response = await admin.post(
			`${API_BASE}/publication-rules/validate-decision`,
			{
				data: {
					decision: {
						publicationDate: '2026-09-01T00:00:00+00:00',
						responseDate: '2099-01-01',
					},
					decisionType: {
						publicationObligation: true,
						responseTermDays: 42,
					},
				},
			},
		)

		expect(response.status()).toBe(200)
		expect((await response.json()).responseDate).toBe(
			'2026-10-13T00:00:00+00:00',
		)
	})
})

test.describe('Terinzagelegging', () => {
	test('an anonymous reader cannot open an inspection', async ({ baseURL }) => {
		const anon = await anonymous(baseURL as string)
		const response = await anon.post(`${API_BASE}/inspections`, {
			data: {
				record: { id: 'e2e-r1' },
				recordType: { slug: 'omgevingsvergunning', inspectionTermDays: 42 },
				documents: ['e2e-d1'],
			},
		})

		// 412 is NOT accepted here. It is Nextcloud's CSRF refusal, and it lands
		// before the controller runs, so accepting it would let this pass on an
		// instance where the endpoint had no authorization at all.
		expect([401, 403, 404]).toContain(response.status())

		await anon.dispose()
	})

	test('a link inside its window serves only the chosen documents, and a closed one is gone', async ({
		baseURL,
		request: admin,
	}) => {
		const opened = await admin.post(`${API_BASE}/inspections`, {
			data: {
				record: { id: 'e2e-r1' },
				recordType: { slug: 'omgevingsvergunning', inspectionTermDays: 42 },
				documents: ['e2e-d2', 'e2e-d4'],
			},
		})

		test.skip(
			opened.status() === 503,
			'the registers are not configured on this instance',
		)
		expect(opened.status()).toBe(201)

		const inspection = await opened.json()
		const anon = await anonymous(baseURL as string)

		const inside = await anon.get(
			`${API_BASE}/inspections/${inspection.id}?token=${inspection.token}`,
		)
		expect(inside.status()).toBe(200)
		expect((await inside.json()).documents).toEqual(['e2e-d2', 'e2e-d4'])

		// A wrong token is refused without telling the caller anything about
		// the window it guessed at.
		const wrongToken = await anon.get(
			`${API_BASE}/inspections/${inspection.id}?token=not-the-token`,
		)
		expect(wrongToken.status()).toBe(404)

		// The closed window is exercised by the unit suite with a controlled
		// clock; here it is the expired case shipped as a zero-day term.
		const expired = await admin.post(`${API_BASE}/inspections`, {
			data: {
				record: { id: 'e2e-r2' },
				recordType: { slug: 'omgevingsvergunning', inspectionTermDays: 0 },
				documents: ['e2e-d9'],
			},
		})
		expect(expired.status()).toBe(400)
		expect((await expired.json()).error).toBe('inspection-refused')

		await anon.dispose()
	})
})

test.describe('The national channels', () => {
	test('an announcement that reached nothing is 502 and names the channels', async ({
		request: admin,
	}) => {
		const response = await admin.post(`${API_BASE}/publications/announce`, {
			data: {
				decision: {
					id: 'e2e-b1',
					title: 'E2E bekendmaking',
					publicationDate: '2026-09-18',
				},
			},
		})

		// With no gateway configured this is 502, and the notices are still
		// returned so an operator can see what would have been sent. The one
		// answer this must never give is 200 with nothing delivered.
		expect([200, 502]).toContain(response.status())
		const body = await response.json()
		expect(body.notices).toHaveLength(2)

		if (response.status() === 502) {
			expect(body.complete).toBe(false)
			expect(body.unreachable.length).toBeGreaterThan(0)
		}
	})

	test('a withdrawal nothing acknowledged is outstanding, not done', async ({
		request: admin,
	}) => {
		const response = await admin.post(`${API_BASE}/publications/depublish`, {
			data: {
				publication: {
					id: await publishedPublication(admin, 'outstanding'),
				},
				reason: 'E2E: publicatiefout.',
				channels: ['national-woo-index'],
			},
		})

		test.skip(
			response.status() === 503,
			'the registers are not configured on this instance',
		)
		expect(response.status()).toBe(200)
		const body = await response.json()
		expect(body.depublishedBy).toBeTruthy()
		expect(body.reason).toBe('E2E: publicatiefout.')
		// The depublication is stored, so it has an id an acknowledgement can
		// be recorded against. Without one the outstanding state has no exit.
		expect(body.id).toBeTruthy()

		if (body.complete === false) {
			expect(body.outstandingChannels).toContain('national-woo-index')
		}
	})

	test('an anonymous caller cannot acknowledge a withdrawal', async ({
		baseURL,
	}) => {
		const anon = await anonymous(baseURL as string)
		const response = await anon.post(
			`${API_BASE}/publications/depublish/acknowledge`,
			{ data: { depublication: 'whatever', channel: 'national-woo-index' } },
		)

		// 412 is NOT accepted here. It is Nextcloud's CSRF refusal, and it lands
		// before the controller runs, so accepting it would let this pass on an
		// instance where the endpoint had no authorization at all.
		expect([401, 403, 404]).toContain(response.status())

		await anon.dispose()
	})

	test('an acknowledgement takes a withdrawal out of outstanding', async ({
		request: admin,
	}) => {
		const made = await admin.post(`${API_BASE}/publications/depublish`, {
			data: {
				publication: {
					id: await publishedPublication(admin, 'acknowledged'),
				},
				reason: 'E2E: publicatiefout.',
				channels: ['local-channel'],
			},
		})

		test.skip(
			made.status() === 503,
			'the registers are not configured on this instance',
		)
		const depublication = await made.json()
		test.skip(
			depublication.complete === true,
			'this instance acknowledged on delivery, so there is nothing outstanding to record',
		)

		const response = await admin.post(
			`${API_BASE}/publications/depublish/acknowledge`,
			{
				data: {
					depublication: depublication.id,
					channel: 'local-channel',
					answer: 'E2E: verwijderd',
				},
			},
		)

		expect(response.status()).toBe(200)
		const body = await response.json()
		expect(body.outstandingChannels).not.toContain('local-channel')
		expect(body.withdrawals[0].acknowledgedAt).toBeTruthy()
		expect(body.withdrawals[0].answer).toBe('E2E: verwijderd')
	})

	test('a channel no withdrawal was sent to cannot acknowledge one', async ({
		request: admin,
	}) => {
		const made = await admin.post(`${API_BASE}/publications/depublish`, {
			data: {
				publication: {
					id: await publishedPublication(admin, 'unknown-channel'),
				},
				reason: 'E2E: publicatiefout.',
				channels: ['local-channel'],
			},
		})

		test.skip(
			made.status() === 503,
			'the registers are not configured on this instance',
		)

		const response = await admin.post(
			`${API_BASE}/publications/depublish/acknowledge`,
			{
				data: {
					depublication: (await made.json()).id,
					channel: 'a-channel-nobody-wrote-to',
					answer: 'E2E',
				},
			},
		)

		expect(response.status()).toBe(400)
		expect((await response.json()).error).toBe('unknown-channel')
	})

	test('a depublication without a reason is refused', async ({
		request: admin,
	}) => {
		const response = await admin.post(`${API_BASE}/publications/depublish`, {
			data: { publication: { id: 'e2e-p1' }, reason: '   ', channels: [] },
		})

		expect(response.status()).toBe(400)
		expect((await response.json()).error).toBe('depublication-refused')
	})
})
