/**
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for `WooBatchReviewWidget.vue` (REQ-WRV-002).
 *
 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-a-rejected-batch-or-document-goes-back-to-its-author-with-the-reason-req-wrv-002
 */

jest.mock('@nextcloud/event-bus', () => ({ emit: jest.fn(), subscribe: jest.fn(), unsubscribe: jest.fn() }))

import { emit } from '@nextcloud/event-bus'
import { mount } from '@vue/test-utils'
import WooBatchReviewWidget from './WooBatchReviewWidget.vue'

/**
 * @param {object} batch The page's record.
 * @return {object} The wrapper.
 */
function mountWidget(batch) {
	return mount(WooBatchReviewWidget, {
		global: {
			provide: { cnObjectContext: { objectId: 'b-1', object: batch } },
			stubs: {
				BatchReviewPanel: {
					name: 'BatchReviewPanel',
					props: ['batchId', 'caseReference'],
					emits: ['changed'],
					template: '<div class="review-panel-stub" />',
				},
				NcNoteCard: { template: '<div class="note"><slot /></div>' },
			},
		},
	})
}

describe('WooBatchReviewWidget', () => {
	it('shows the last reason a batch in progress was sent back', () => {
		const wrapper = mountWidget({
			status: 'in_progress',
			rejections: [
				{ by: 'anna', at: '2026-12-01T10:00:00Z', reason: 'first' },
				{ by: 'bert', at: '2026-12-02T10:00:00Z', reason: 'Grounds missing on doc 3' },
			],
		})

		const note = wrapper.find('[data-testid="woo-batch-rejection"]')
		expect(note.exists()).toBe(true)
		expect(note.text()).toContain('bert')
		expect(note.text()).toContain('Grounds missing on doc 3')
		expect(note.text()).not.toContain('first')
		expect(wrapper.findComponent({ name: 'BatchReviewPanel' }).exists()).toBe(false)
	})

	it('shows the review panel while the batch is ready for review, and reads the page again after a move', async () => {
		const wrapper = mountWidget({ status: 'ready_for_review', caseReference: 'Z-9', rejections: [{ reason: 'old' }] })

		const panel = wrapper.findComponent({ name: 'BatchReviewPanel' })
		expect(panel.props()).toEqual({ batchId: 'b-1', caseReference: 'Z-9' })
		expect(wrapper.find('[data-testid="woo-batch-rejection"]').exists()).toBe(false)

		await panel.vm.$emit('changed')
		expect(emit).toHaveBeenCalledWith('cn:page:refresh', {})
	})

	it('shows nothing for an approved batch', () => {
		const wrapper = mountWidget({ status: 'approved', rejections: [{ reason: 'old' }] })

		expect(wrapper.find('[data-testid="woo-batch-rejection"]').exists()).toBe(false)
		expect(wrapper.findComponent({ name: 'BatchReviewPanel' }).exists()).toBe(false)
	})
})
