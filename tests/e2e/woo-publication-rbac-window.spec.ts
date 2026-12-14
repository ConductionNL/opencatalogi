/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * THE WOO PUBLICATION SCHEMA'S OWN READ RULES DECIDE WHO SEES A PUBLICATION.
 *
 * openregister deprecate-published-metadata (phase 7 and 8): OpenRegister no
 * longer keeps `@self.published`; a publication is public by its own
 * `publicationDate` / `depublicationDate`, through the `$now` rules in
 * lib/Settings/publication_register.json. This reads four publications in the
 * four positions of the window through OpenRegister's objects API, as an
 * anonymous caller and as the administrator: the anonymous caller gets exactly
 * the ones inside their window, the administrator all four.
 */
import { expect, test } from './authenticated-request.ts'
import {
	BASE,
	Fixtures,
	REG_PUBLICATION,
	SCHEMA_PUBLICATION,
} from './workflows/_fixtures.ts'

/** A moment relative to now, in days. */
function daysFromNow(days: number): string {
	return new Date(Date.now() + days * 86400000).toISOString()
}

test.describe('Woo publication visibility by its own dates', () => {
	const fx = new Fixtures()

	test.beforeAll(async () => {
		await fx.init()
	})

	test.afterAll(async () => {
		await fx.cleanupAll()
		await fx.dispose()
	})

	test('an anonymous caller reads exactly the publications inside their window', async ({
		request: admin,
		playwright,
	}) => {
		const seeded = {
			open: await fx.createPublication(
				'rbac-open',
				{ status: 'published', publicationDate: daysFromNow(-7) },
				REG_PUBLICATION,
			),
			window: await fx.createPublication(
				'rbac-window',
				{
					status: 'published',
					publicationDate: daysFromNow(-7),
					depublicationDate: daysFromNow(7),
				},
				REG_PUBLICATION,
			),
			scheduled: await fx.createPublication(
				'rbac-scheduled',
				{ status: 'published', publicationDate: daysFromNow(7) },
				REG_PUBLICATION,
			),
			withdrawn: await fx.createPublication(
				'rbac-withdrawn',
				{
					status: 'published',
					publicationDate: daysFromNow(-30),
					depublicationDate: daysFromNow(-1),
				},
				REG_PUBLICATION,
			),
		}
		const expected: Record<keyof typeof seeded, boolean> = {
			open: true,
			window: true,
			scheduled: false,
			withdrawn: false,
		}

		const anonymous = await playwright.request.newContext({
			baseURL: BASE,
			storageState: { cookies: [], origins: [] },
		})
		try {
			for (const [name, publication] of Object.entries(seeded) as Array<
				[keyof typeof seeded, { id: string }]
			>) {
				const path = `/index.php/apps/openregister/api/objects/${REG_PUBLICATION}/${SCHEMA_PUBLICATION}/${publication.id}`

				const asAdmin = await admin.get(path)
				expect(
					asAdmin.status(),
					`the administrator reads the ${name} publication`,
				).toBe(200)

				const asAnyone = await anonymous.get(path)
				if (expected[name] === true) {
					expect(
						asAnyone.status(),
						`an anonymous caller reads the ${name} publication`,
					).toBe(200)
				} else {
					expect(
						asAnyone.status(),
						`an anonymous caller does not read the ${name} publication`,
					).toBeGreaterThanOrEqual(400)
				}
			}
		} finally {
			await anonymous.dispose()
		}
	})
})
