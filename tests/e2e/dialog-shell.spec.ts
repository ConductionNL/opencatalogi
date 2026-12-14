/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The shared dialog shell in opencatalogi (nextcloud-vue openspec change
 * dialog-shell, task 4.3: one confirm and one form dialog per app).
 *
 * Both dialogs live on the Glossary index (a plain CnIndexPage over the
 * glossary schema with the Delete row action on): the Add form is the
 * generic CnFormDialog and a row's Delete is CnDeleteDialog. The spec seeds
 * one term, opens Delete on it and cancels, and removes the term after.
 *
 * Checks, as the shell's own e2e (nextcloud-vue e2e/dialog-shell.e2e.js):
 * title in the shell header with the close button on its line, the dialog
 * named by its title alone, Cancel then the primary at the footer end, and
 * a destructive confirm that opens on Cancel with the error fill.
 *
 * The config supplies `use.storageState`, so specs start signed in.
 */

import type { Locator, Page } from '@playwright/test'

import { expect, test } from './authenticated-request.ts'
import { dismissOverlays } from './spec-coverage/_nav.ts'

const GLOSSARY = '/index.php/apps/opencatalogi/glossary'
const OBJECTS = '/index.php/apps/openregister/api/objects/publication/glossary'
const TERM = `Dialoogvenster dsh-${Date.now()}`
let termId = ''

/**
 * Vertical middle of a box.
 *
 * @param box A bounding box.
 * @return The y of its middle.
 */
function middle(box: { y: number; height: number }): number {
	return box.y + box.height / 2
}

/**
 * Assert the shell header: the title in the header, the close button on
 * the title's line and to its right, and the dialog named by the title.
 *
 * @param page The page.
 * @param dialog The open dialog.
 * @param name The expected title.
 */
async function expectShellHeader(
	page: Page,
	dialog: Locator,
	name: string,
): Promise<void> {
	const title = dialog.getByTestId('cn-dialog-title')
	await expect(title).toHaveText(name)
	const close = dialog.locator('.cn-dialog-header__close')
	const titleBox = await title.boundingBox()
	const closeBox = await close.boundingBox()
	expect(titleBox).not.toBeNull()
	expect(closeBox).not.toBeNull()
	expect(closeBox!.y).toBeLessThan(middle(titleBox!))
	expect(closeBox!.y + closeBox!.height).toBeGreaterThan(middle(titleBox!))
	expect(closeBox!.x).toBeGreaterThan(titleBox!.x + titleBox!.width)
	await expect(page.getByRole('dialog', { name, exact: true })).toBeVisible()
}

/**
 * Assert the footer: Cancel then the primary, on one line, at the end.
 *
 * @param page The page.
 * @param cancel The Cancel button.
 * @param primary The primary button.
 */
async function expectFooterOrder(
	page: Page,
	cancel: Locator,
	primary: Locator,
): Promise<void> {
	const cancelBox = await cancel.boundingBox()
	const primaryBox = await primary.boundingBox()
	const dialogBox = await page.locator('.modal-container').last().boundingBox()
	expect(cancelBox).not.toBeNull()
	expect(primaryBox).not.toBeNull()
	expect(dialogBox).not.toBeNull()
	expect(cancelBox!.x + cancelBox!.width).toBeLessThanOrEqual(primaryBox!.x + 1)
	expect(Math.abs(middle(cancelBox!) - middle(primaryBox!))).toBeLessThan(2)
	expect(
		dialogBox!.x + dialogBox!.width - (primaryBox!.x + primaryBox!.width),
	).toBeLessThan(48)
}

test.describe.serial('dialog shell (nextcloud-vue dialog-shell 4.3)', () => {
	test.beforeAll(async ({ request }) => {
		const response = await request.post(OBJECTS, {
			data: {
				title: TERM,
				summary: 'Een term om de verwijderbevestiging op te openen.',
			},
		})
		expect(response.ok()).toBe(true)
		const body = await response.json()
		termId = String(body.id ?? body['@self']?.id ?? '')
	})

	test.afterAll(async ({ request }) => {
		if (termId !== '') {
			await request.delete(`${OBJECTS}/${termId}`)
		}
	})

	test.beforeEach(async ({ page }) => {
		await page.goto(GLOSSARY, { waitUntil: 'domcontentloaded' })
		await expect(page.locator('[data-testid="cn-nav"]')).toBeVisible({
			timeout: 30_000,
		})
		await dismissOverlays(page)
		await expect(page.locator('tbody tr').first()).toBeVisible({
			timeout: 30_000,
		})
	})

	test('the Add form is the shell: header, title name, Cancel then the primary', async ({
		page,
	}) => {
		await page
			.getByRole('button', { name: /^(Add|Create|New)\b/ })
			.first()
			.click()
		const dialog = page.getByRole('dialog')
		await expect(dialog).toBeVisible()
		const title =
			(await dialog.getByTestId('cn-dialog-title').textContent())?.trim() ?? ''
		expect(title).toMatch(/glossary|term/i)
		await expectShellHeader(page, dialog, title)

		const cancel = dialog
			.locator('.dialog__actions')
			.getByRole('button', { name: 'Cancel', exact: true })
		const primary = dialog.locator('.dialog__actions button').last()
		await expect(cancel).toBeVisible()
		await expect(primary).toBeVisible()
		await expectFooterOrder(page, cancel, primary)

		await cancel.click()
		await expect(dialog).toHaveCount(0)
	})

	test('Delete opens on Cancel with the error fill and cancels without deleting', async ({
		page,
	}) => {
		const row = page.locator('tbody tr').filter({ hasText: TERM })
		await expect(row).toHaveCount(1)
		await row.getByRole('button', { name: 'Actions' }).click()
		await page.getByRole('menuitem', { name: 'Delete' }).click()

		const dialog = page.getByRole('dialog')
		await expect(dialog).toBeVisible()
		const title =
			(await dialog.getByTestId('cn-dialog-title').textContent())?.trim() ?? ''
		expect(title).not.toBe('')
		await expectShellHeader(page, dialog, title)

		const cancel = dialog.locator('[data-cn-dialog-cancel]')
		const primary = dialog.locator('.dialog__actions button').last()
		await expect(primary).toHaveText('Delete')
		await expect(cancel).toBeFocused()
		await expect(primary).toHaveClass(/error/)
		await expectFooterOrder(page, cancel, primary)

		await cancel.click()
		await expect(dialog).toHaveCount(0)
		await expect(row).toHaveCount(1)
	})
})
