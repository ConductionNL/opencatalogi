/**
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit test for the WOO queue's row-action handlers.
 *
 * @spec openspec/changes/declarative-pages-woo-batch-detail/specs/woo-transparency/spec.md#requirement-the-woo-batch-detail-is-manifest-configuration-wbd-mf-001
 */

import { createDocumentQueueHandlers } from './documentQueueHandlers.js'

describe('openDocumentRedaction', () => {
	it('opens the redaction page of the card, in the batch of the address', () => {
		const push = jest.fn()
		const { openDocumentRedaction } = createDocumentQueueHandlers({
			push,
			currentParams: () => ({ id: 'batch-7', caseReference: 'Z-1' }),
		})

		expect(openDocumentRedaction({ actionId: 'redact', item: { id: 'doc-3', assessment: 'deels_openbaar' } })).toBe(true)
		expect(push).toHaveBeenCalledWith({
			name: 'WooRedaction',
			params: { id: 'batch-7', docId: 'doc-3' },
		})
	})

	it('goes nowhere without a batch id in the address or a document id', () => {
		const push = jest.fn()
		const noBatch = createDocumentQueueHandlers({ push, currentParams: () => ({}) })
		const withBatch = createDocumentQueueHandlers({ push, currentParams: () => ({ id: 'b' }) })

		expect(noBatch.openDocumentRedaction({ item: { id: 'doc-3', assessment: 'deels_openbaar' } })).toBe(false)
		expect(withBatch.openDocumentRedaction({ item: {} })).toBe(false)
		expect(withBatch.openDocumentRedaction({ item: { id: 'doc-3', assessment: 'openbaar' } })).toBe(false)
		expect(push).not.toHaveBeenCalled()
	})
})

describe('openDocumentFile', () => {
	it('opens a numeric document reference as a file', () => {
		const open = jest.fn()
		const { openDocumentFile } = createDocumentQueueHandlers({
			push: jest.fn(),
			currentParams: () => ({}),
			generateUrl: (path) => `/index.php${path}`,
			open,
		})

		expect(openDocumentFile({ item: { documentReference: '4711' } })).toBe(true)
		expect(open).toHaveBeenCalledWith('/index.php/f/4711')
	})

	it('opens nothing for a reference that is not a file id', () => {
		const open = jest.fn()
		const notify = jest.fn()
		const { openDocumentFile } = createDocumentQueueHandlers({ push: jest.fn(), currentParams: () => ({}), open, notify })

		expect(openDocumentFile({ item: { documentReference: 'ZAAK-12/doc' } })).toBe(false)
		expect(openDocumentFile({ item: null })).toBe(false)
		expect(open).not.toHaveBeenCalled()
		expect(notify).toHaveBeenCalledWith('This document is not a file in Files')
	})
})
