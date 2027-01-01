/**
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit test for the WOO queue's row-action handlers.
 *
 * @spec openspec/changes/declarative-pages-woo-batch-detail/specs/woo-transparency/spec.md#requirement-the-woo-batch-detail-is-manifest-configuration-wbd-mf-001
 */

import { createWooQueueHandlers } from './wooQueueHandlers.js'

describe('openWooRedaction', () => {
	it('opens the redaction page of the card, in the batch of the address', () => {
		const push = jest.fn()
		const { openWooRedaction } = createWooQueueHandlers({
			push,
			currentParams: () => ({ id: 'batch-7', caseReference: 'Z-1' }),
		})

		expect(openWooRedaction({ actionId: 'redact', item: { id: 'doc-3' } })).toBe(true)
		expect(push).toHaveBeenCalledWith({
			name: 'WooRedaction',
			params: { id: 'batch-7', docId: 'doc-3' },
		})
	})

	it('goes nowhere without a batch id in the address or a document id', () => {
		const push = jest.fn()
		const noBatch = createWooQueueHandlers({ push, currentParams: () => ({}) })
		const withBatch = createWooQueueHandlers({ push, currentParams: () => ({ id: 'b' }) })

		expect(noBatch.openWooRedaction({ item: { id: 'doc-3' } })).toBe(false)
		expect(withBatch.openWooRedaction({ item: {} })).toBe(false)
		expect(push).not.toHaveBeenCalled()
	})
})
