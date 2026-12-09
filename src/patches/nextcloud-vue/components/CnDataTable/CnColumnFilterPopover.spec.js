/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The local CnColumnFilterPopover patch: the Status filter's date range sits under the options and only takes part
 * while a status that has a date is chosen.
 */

import { mount } from '@vue/test-utils'
import CnColumnFilterPopover from './CnColumnFilterPopover.vue'

const def = {
	key: '_status',
	kind: 'enum',
	label: 'Status',
	options: [
		{ value: 'concept', label: 'Concept' },
		{ value: 'published', label: 'Published' },
	],
	range: {
		key: '_statusDate',
		for: ['published'],
		label: 'Date',
		hint: 'The publication date.',
		disabledHint: 'Choose Published to filter on its date.',
	},
}

/**
 * The panel over the Status filter, in place in the document.
 *
 * @param {object} [state] The filter's state.
 * @return {object} The mounted panel.
 */
function mountPanel(state = {}) {
	return mount(CnColumnFilterPopover, {
		props: { def, state, label: 'Status', teleport: false },
		attachTo: document.body,
	})
}

describe('the patched CnColumnFilterPopover', () => {
	it('shows the dates under the options, disabled until a dated status is chosen', async () => {
		const wrapper = mountPanel()
		const range = wrapper.find('[data-testid="cn-column-filter-date-range"]')

		expect(range.exists()).toBe(true)
		expect(range.attributes('disabled')).toBeDefined()
		expect(range.text()).toContain('Choose Published to filter on its date.')

		await wrapper
			.findAll('[data-testid="cn-column-filter-option"]')[1]
			.setValue(true)

		expect(range.attributes('disabled')).toBeUndefined()
		expect(range.text()).toContain('The publication date.')
		wrapper.unmount()
	})

	it('applies the dates with a dated status, and drops them without one', async () => {
		const wrapper = mountPanel({
			values: ['published'],
			from: '2025-01-01',
			to: '2025-12-31',
		})

		await wrapper.find('[data-testid="cn-column-filter-apply"]').trigger('click')
		await wrapper
			.findAll('[data-testid="cn-column-filter-option"]')[1]
			.setValue(false)
		await wrapper
			.findAll('[data-testid="cn-column-filter-option"]')[0]
			.setValue(true)
		await wrapper.find('[data-testid="cn-column-filter-apply"]').trigger('click')

		expect(wrapper.emitted('apply')).toEqual([
			[{ values: ['published'], from: '2025-01-01', to: '2025-12-31' }],
			[{ values: ['concept'], from: '', to: '' }],
		])
		wrapper.unmount()
	})

	it('clears the dates with the options', async () => {
		const wrapper = mountPanel({ values: ['published'], from: '2025-01-01' })

		await wrapper.find('[data-testid="cn-column-filter-clear"]').trigger('click')

		expect(wrapper.emitted('apply')).toEqual([
			[{ values: [], from: '', to: '' }],
		])
		wrapper.unmount()
	})

	it('keeps the library panel for a filter without a range', () => {
		const wrapper = mount(CnColumnFilterPopover, {
			props: {
				def: { key: 'titel', kind: 'string', label: 'Titel' },
				label: 'Titel',
				teleport: false,
			},
		})

		expect(wrapper.find('[data-testid="cn-column-filter-text"]').exists()).toBe(
			true,
		)
		expect(
			wrapper.find('[data-testid="cn-column-filter-date-range"]').exists(),
		).toBe(false)
		wrapper.unmount()
	})
})
