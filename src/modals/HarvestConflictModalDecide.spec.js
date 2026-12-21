/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `HarvestConflictModal.vue` decide(): a refused resolution shows the reason
 * and keeps the conflict listed (nothing is emitted as resolved); an accepted
 * one tells the page which row left. The method runs against a plain `this`.
 */

import axios from '@nextcloud/axios'
import HarvestConflictModal from './HarvestConflictModal.vue'
import { ACTIONS } from '../services/harvestReview.js'

jest.mock('@nextcloud/axios', () => ({
	__esModule: true,
	default: { post: jest.fn() },
}))
jest.mock('@nextcloud/router', () => ({
	generateUrl: (path, vars = {}) =>
		path.replace(/\{(\w+)\}/g, (m, key) => vars[key]),
}))
jest.mock('@nextcloud/vue', () => ({}))

/**
 * A plain `this` for the modal.
 *
 * @return {object} The context.
 */
function vm() {
	const ctx = {
		...HarvestConflictModal.data(),
		row: { key: '7:3', sourceId: 7, recordId: 3 },
		fields: [],
		t: (app, text) => text,
		$emit: jest.fn(),
	}
	for (const [name, fn] of Object.entries(HarvestConflictModal.methods)) {
		ctx[name] = fn.bind(ctx)
	}
	return ctx
}

afterEach(() => {
	jest.clearAllMocks()
})

describe('HarvestConflictModal decide', () => {
	it('says the publication may not be changed and keeps the conflict listed on a 403', async () => {
		const refused = new Error('refused')
		refused.response = { status: 403, data: { error: 'Forbidden' } }
		axios.post.mockRejectedValue(refused)
		const ctx = vm()

		await ctx.decide(ACTIONS.harvested)

		expect(ctx.error).toBe('You may not change this publication')
		expect(ctx.$emit).not.toHaveBeenCalled()
		expect(ctx.busy).toBe(false)
	})

	it('tells the page which row left once the decision is accepted', async () => {
		axios.post.mockResolvedValue({ data: {} })
		const ctx = vm()

		await ctx.decide(ACTIONS.keep)

		expect(ctx.error).toBe('')
		expect(ctx.$emit).toHaveBeenCalledWith('resolved', '7:3')
	})
})
