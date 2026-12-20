/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The per-file actions of `ViewObject.vue`: which selected files the publish
 * and depublish actions offer and act on, and adding a new tag in the label
 * editor. Each runs against a plain `this`, so no component is mounted.
 */

import ViewObject from './ViewObject.vue'
import { navigationStore, objectStore } from '../../store/store.js'

jest.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'csrf-token' }))

jest.mock('@toast-ui/editor/dist/toastui-editor.css', () => ({}))

jest.mock('../../store/store.js', () => ({
	catalogStore: {},
	navigationStore: { setDialog: jest.fn() },
	objectStore: {
		availableRegisters: [],
		availableSchemas: [],
		selectedAttachments: [],
	},
}))

/**
 * A plain `this` with the given state, every method and the computed counts.
 *
 * @param {object} state - The modal state
 * @return {object} The context
 */
function vm(state = {}) {
	const ctx = { ...state }
	for (const [name, fn] of Object.entries(ViewObject.methods)) {
		ctx[name] = fn.bind(ctx)
	}
	for (const name of ['publishableCount', 'depublishableCount']) {
		Object.defineProperty(ctx, name, {
			get: () => ViewObject.computed[name].call(ctx),
		})
	}
	return ctx
}

const published = { id: 1, name: 'besluit.pdf', accessUrl: 'https://x/s/1' }
const unpublished = { id: 2, name: 'bijlage.pdf' }

beforeEach(() => {
	navigationStore.setDialog.mockReset()
	objectStore.selectedAttachments = []
})

describe('ViewObject per-file publish actions', () => {
	it('offers depublish and not publish for a file that is already published', () => {
		objectStore.selectedAttachments = [published.id]
		const ctx = vm({ paginatedFiles: [published, unpublished] })

		expect(ctx.publishableCount).toBe(0)
		expect(ctx.depublishableCount).toBe(1)

		ctx.publishSelectedFiles()
		expect(navigationStore.setDialog).not.toHaveBeenCalled()

		ctx.depublishSelectedFiles()
		expect(navigationStore.setDialog).toHaveBeenCalledWith('massAttachment', {
			operation: 'depublish',
			attachments: [published.id],
		})
	})

	it('acts only on the files whose state allows the action', () => {
		objectStore.selectedAttachments = [published.id, unpublished.id]
		const ctx = vm({ paginatedFiles: [published, unpublished] })

		expect(ctx.publishableCount).toBe(1)
		expect(ctx.depublishableCount).toBe(1)

		ctx.publishSelectedFiles()
		expect(navigationStore.setDialog).toHaveBeenLastCalledWith(
			'massAttachment',
			{ operation: 'publish', attachments: [unpublished.id] },
		)
	})
})

describe('ViewObject tag editor', () => {
	it('adds a new tag to the file tag set and to the options', () => {
		const ctx = vm({
			labelOptionsEdit: { options: ['woo'] },
			editedTags: ['woo'],
		})
		ctx.editFileLabels({ id: 2, labels: ['woo'] })

		ctx.addNewTag('besluit')

		expect(ctx.editedTags).toEqual(['woo', 'besluit'])
		expect(ctx.labelOptionsEdit.options).toEqual(['woo', 'besluit'])
		expect(ctx.editingTags).toBe(2)
	})
})
