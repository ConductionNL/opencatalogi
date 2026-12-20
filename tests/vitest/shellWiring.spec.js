/**
 * SPDX-FileCopyrightText: 2026 Conduction / OpenCatalogi Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * What the app shell hands to CnAppRoot (DSH-009) and that the listing
 * dialogs are mounted where the navigation store opens them (LST-007).
 *
 * @spec openspec/specs/dashboard/spec.md
 */

import { existsSync, readFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const ROOT = resolve(__dirname, '..', '..')
const read = (file) => readFileSync(join(ROOT, file), 'utf8')

describe('App.vue renders through CnAppRoot', () => {
	const app = read('src/App.vue')
	const root = app.match(/<CnAppRoot[\s\S]*?>/)?.[0] ?? ''

	it('opens a CnAppRoot element', () => {
		expect(root).not.toBe('')
		expect(app).toContain(
			"import { CnAppRoot } from '@conduction/nextcloud-vue'",
		)
	})

	it.each([
		['the manifest', ':manifest="manifest"'],
		['the custom components', ':customComponents="customComponents"'],
		['the page types', ':pageTypes="pageTypes"'],
		['the translate closure', ':translate="translateForApp"'],
		['the computed permissions', ':permissions="permissions"'],
	])('passes %s', (_name, binding) => {
		expect(root).toContain(binding)
	})
})

describe('listing dialogs are mounted where they are opened', () => {
	it('mounts EditListingModal from Modals.vue and its file exists', () => {
		expect(read('src/modals/Modals.vue')).toMatch(
			/<EditListingModal v-if="navigationStore.modal === 'editListing'"/,
		)
		expect(
			existsSync(join(ROOT, 'src/modals/directory/EditListingModal.vue')),
		).toBe(true)
	})

	it('mounts DeleteListingDialog from Dialogs.vue and its file exists', () => {
		expect(read('src/dialogs/Dialogs.vue')).toContain('<DeleteListingDialog />')
		expect(
			existsSync(join(ROOT, 'src/dialogs/listing/DeleteListingDialog.vue')),
		).toBe(true)
	})
})
