/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The JSON view of `ObjectModal.vue`: valid JSON applied in the JSON tab
 * becomes the structured form, invalid JSON leaves the form as it was and
 * blocks saving. Runs against a plain `this`, so no component is mounted.
 */

import ObjectModal from './ObjectModal.vue'

jest.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'test-request-token' }))
jest.mock('@codemirror/lang-json', () => ({
	json: () => ({}),
	jsonParseLinter: () => () => [],
}))
jest.mock('vue-codemirror6', () => ({ name: 'CodeMirror', render: () => null }))
jest.mock('../../store/store.js', () => ({
	catalogStore: {},
	navigationStore: {},
	objectStore: { availableRegisters: [], availableSchemas: [] },
}))

/**
 * A plain `this` with the given state and every method of the modal.
 *
 * @param {object} state - The modal state
 * @return {object} The context
 */
function vm(state) {
	const ctx = { ...state }
	for (const [name, fn] of Object.entries(ObjectModal.methods)) {
		ctx[name] = fn.bind(ctx)
	}
	return ctx
}

/**
 * Set the JSON text and run the modal's watcher on it, as Vue would.
 *
 * @param {object} ctx - The context
 * @param {string} text - The JSON text
 */
function typeJson(ctx, text) {
	ctx.jsonData = text
	ObjectModal.watch.jsonData.handler.call(ctx, text)
}

describe('ObjectModal JSON view', () => {
	it('reflects valid JSON applied in the JSON tab into the form', () => {
		const ctx = vm({ activeTab: 1, formData: { title: 'Oud' }, error: null })

		typeJson(ctx, '{"title": "Raadsbesluit", "year": 2026}')

		expect(ctx.formData).toEqual({ title: 'Raadsbesluit', year: 2026 })
		expect(ctx.error).toBe(null)
	})

	it('keeps the form and reports invalid JSON', () => {
		const ctx = vm({ activeTab: 1, formData: { title: 'Oud' }, error: null })

		typeJson(ctx, '{"title": ')

		expect(ctx.formData).toEqual({ title: 'Oud' })
		expect(ctx.isValidJson(ctx.jsonData)).toBe(false)
	})

	it('leaves the form alone while the form tab is active', () => {
		const ctx = vm({ activeTab: 0, formData: { title: 'Oud' }, error: null })

		typeJson(ctx, '{"title": "Nieuw"}')

		expect(ctx.formData).toEqual({ title: 'Oud' })
	})
})
