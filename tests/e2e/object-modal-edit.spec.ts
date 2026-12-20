/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The object view/edit modal, opened with a publication row's Edit action.
 *
 * WHAT THIS SPEC IS LOOKING FOR. The modal names the object and the schema it
 * resolved ("<title> (Publication)") and lists that schema's properties with
 * the object's values. Emptying a required property keeps Save disabled and
 * names the missing field, so an editor cannot store a publication without a
 * title from this modal.
 *
 * @e2e retrofit-2026-05-26-object-modals::modal-opens-for-an-existing-object
 * @e2e retrofit-2026-05-26-object-modals::required-fields-block-save
 */
import type { Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'
import { publicationCatalog } from './publication-catalog.ts'
import { APP, dismissOverlays } from './spec-coverage/_nav.ts'
import { rowAction } from './workflows/_crud.ts'
import { Fixtures, REG_PUBLICATION } from './workflows/_fixtures.ts'

test.describe('Object view/edit modal', () => {
	const fx = new Fixtures()
	let path = ''
	let title = ''

	test.beforeAll(async ({ request }) => {
		await fx.init()
		path = (await publicationCatalog(request, `${fx.prefix}-objm`)).path
		const seeded = await fx.createPublication(
			'object modal',
			{},
			REG_PUBLICATION,
		)
		title = String(seeded.raw?.title)
	})

	test.afterAll(async () => {
		await fx.cleanupAll()
		await fx.dispose()
	})

	/**
	 * Open the seeded publication's Edit modal from the list.
	 *
	 * @param page The page.
	 */
	async function openEdit(page: Page) {
		await page.goto(`${APP}${path}&_search=${encodeURIComponent(fx.prefix)}`)
		await dismissOverlays(page)
		await rowAction(page, title, 'edit')
		const dialog = page.getByRole('dialog')
		await expect(dialog).toBeVisible({ timeout: 15_000 })
		return dialog
	}

	/**
	 * The property row of the modal's table whose name button reads `name`.
	 *
	 * @param page The page.
	 * @param name The property's title.
	 */
	function propertyRow(page: Page, name: string) {
		return page
			.getByRole('dialog')
			.locator('tr')
			.filter({
				has: page.locator(
					'button.cn-advanced-form-dialog__prop-name-button',
					{
						hasText: new RegExp(`^\\s*${name}\\s*$`),
					},
				),
			})
			.first()
	}

	// @e2e retrofit-2026-05-26-object-modals::modal-opens-for-an-existing-object
	test('Modal opens for an existing object', async ({ page }) => {
		const dialog = await openEdit(page)

		await expect(dialog.getByRole('heading').first()).toHaveText(
			`${title} (Publication)`,
		)
		// The rows come from the resolved publication schema, filled with the
		// object's own values.
		await expect(propertyRow(page, 'Title')).toContainText(title)
		await expect(propertyRow(page, 'Summary')).toContainText(
			`Fixture publication for ${fx.prefix}`,
		)
		await expect(propertyRow(page, 'Woo information category')).toBeVisible()
	})

	// @e2e retrofit-2026-05-26-object-modals::required-fields-block-save
	test('Required fields block save', async ({ page }) => {
		const dialog = await openEdit(page)
		const save = dialog.getByRole('button', { name: /^(Save|Opslaan)$/ })
		await expect(save).toBeEnabled()

		const row = propertyRow(page, 'Title')
		await row.locator('button.cn-advanced-form-dialog__prop-name-button').click()
		await row.getByRole('textbox', { name: 'Title' }).fill('')

		await expect(save).toBeDisabled()
		await expect(save).toHaveAttribute('title', 'Required fields missing: Title')
	})
})
