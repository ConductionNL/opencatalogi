/**
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for `WooBatchPublishedFilesWidget.vue`: the batch page's
 * published files, read from the page's object context.
 *
 * @spec openspec/changes/declarative-pages-woo-batch-detail/specs/woo-transparency/spec.md#requirement-the-woo-batch-detail-is-manifest-configuration-wbd-mf-001
 */

import { mount } from '@vue/test-utils'
import WooBatchPublishedFilesWidget from './WooBatchPublishedFilesWidget.vue'

/**
 * @param {object|null} wooPublication The batch's publication block.
 * @return {object} The wrapper.
 */
function mountWidget(wooPublication) {
	return mount(WooBatchPublishedFilesWidget, {
		global: {
			provide: {
				cnObjectContext: { objectId: 'b-1', object: { id: 'b-1', wooPublication } },
			},
		},
	})
}

describe('WooBatchPublishedFilesWidget', () => {
	it('lists each published file by name with what the publish wrote', () => {
		const wrapper = mountWidget({
			readingRoomUrl: 'https://example.org/leeszaal/1',
			embeddedTitles: {
				'b.pdf': { status: 'skipped', reason: 'encrypted' },
				'a.pdf': { status: 'written' },
			},
		})

		const rows = wrapper.findAll('[data-testid="woo-batch-embedded-title"]')
		expect(rows).toHaveLength(2)
		expect(rows[0].text()).toContain('a.pdf')
		expect(rows[0].text()).toContain('Title written into the file')
		expect(rows[0].classes()).not.toContain('woo-published-files__row--skipped')
		expect(rows[1].text()).toContain('b.pdf')
		expect(rows[1].classes()).toContain('woo-published-files__row--skipped')
		expect(wrapper.find('a').attributes('href')).toBe('https://example.org/leeszaal/1')
	})

	it('shows no link and no rows when the batch is not published', () => {
		const wrapper = mountWidget(null)

		expect(wrapper.findAll('[data-testid="woo-batch-embedded-title"]')).toHaveLength(0)
		expect(wrapper.find('a').exists()).toBe(false)
		expect(wrapper.text()).toBe('')
	})
})
