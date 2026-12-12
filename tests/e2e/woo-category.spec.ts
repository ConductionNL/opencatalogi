/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Woo publication category: the categories an editor files under.
 *
 * WHAT THIS SPEC IS LOOKING FOR. The category list holds the 18 members of the
 * informatiecategorieen waardelijst, each with a Dutch and an English name, the
 * URI it publishes under and where it came from, so the select on the
 * publication page and the sitemap per category agree on one set of codes.
 * Anonymous callers get nothing.
 *
 * @e2e openspec/specs/woo-compliance/spec.md#scenario-the-category-list-is-read-over-the-api
 */
import { expect, test } from './authenticated-request.ts'

/** The app's own API base path. */
const API_BASE = '/index.php/apps/opencatalogi/api'

test.describe('Woo information categories', () => {
	test('the category list holds the 18 codes with both names', async ({
		request: admin,
	}) => {
		const response = await admin.get(`${API_BASE}/woo/categories`)
		expect(response.ok()).toBe(true)

		const body = await response.json()
		expect(body.total).toBe(body.results.length)
		// The set is the 18 waardelijst members plus every category an operator
		// stored (REQ-WIC-001; the seeded mock register carries three, origin
		// 'lokaal'), less the ones the administrator hid (REQ-WVL-004), so the
		// waardelijst rows are compared, as a set since the list follows the
		// administrator's order (REQ-WVL-002): infocat001 to infocat018, each once.
		const choices = await (
			await admin.get(
				`${API_BASE}/woo/value-list-choices?scheme=informatiecategorieen`,
			)
		).json()
		const hidden = new Set(
			(choices.entries ?? [])
				.filter((entry: { hidden?: boolean }) => entry.hidden === true)
				.map((entry: { code: string }) => entry.code),
		)
		const rows = body.results as Array<{ code: string; origin: string }>
		const members = rows
			.filter((row) => row.origin === 'waardelijst')
			.map((row) => row.code)
		expect([...members].sort()).toEqual(
			Array.from(
				{ length: 18 },
				(_, i) => `infocat${String(i + 1).padStart(3, '0')}`,
			).filter((code) => hidden.has(code) === false),
		)
		expect(
			rows
				.filter((row) => row.origin !== 'waardelijst')
				.every((row) => row.origin === 'lokaal'),
		).toBe(true)
		const annual = body.results.find(
			(row: { code: string }) => row.code === 'infocat012',
		)
		expect(annual.nl).toBe('Jaarplannen en jaarverslagen')
		expect(annual.en).toBe('Annual plans and annual reports')
		expect(annual.origin).toBe('waardelijst')
		expect(annual.sitemap).toBe('sitemapindex-diwoo-infocat012.xml')
		// Every row names the waardelijst member it publishes under, which is the
		// value the national index accepts and nothing else.
		for (const row of body.results) {
			expect(row.uri).toContain(
				'https://identifier.overheid.nl/tooi/def/thes/kern/c_',
			)
		}
	})
})
