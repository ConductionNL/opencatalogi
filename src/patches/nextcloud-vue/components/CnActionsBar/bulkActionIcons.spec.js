/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The local CnActionsBar patch: a bulk action's button in the selection bar gets the action's icon.
 */

import { mount } from '@vue/test-utils'
import { Fragment, h } from 'vue'
import { withBulkActionIcons } from './bulkActionIcons.js'

/** A button that draws its `icon` slot before its label, as NcButton does. */
const Button = {
	render() {
		return h('button', [this.$slots.icon?.(), this.$slots.default?.()])
	},
}

/** An icon that shows the name it draws. */
const Icon = {
	props: { name: { type: String, default: '' } },
	render() {
		return h('i', { 'data-icon': this.name })
	},
}

/**
 * A selection bar with a button per bulk action, as the library renders it, passed through the patch.
 *
 * @param {Array<object>} actions The bulk actions.
 * @return {object} The mounted bar.
 */
function mountBar(actions) {
	return mount({
		render: () =>
			withBulkActionIcons(
				h('div', [
					h(
						Fragment,
						actions.map((action) =>
							h(
								Button,
								{
									key: action.id,
									'data-testid': `cn-bulk-action-${action.id}`,
								},
								{ default: () => action.label },
							),
						),
					),
				]),
				actions,
				Icon,
			),
	})
}

describe('withBulkActionIcons', () => {
	it('gives Publish and Depublish their icons', () => {
		const wrapper = mountBar([
			{ id: 'publish', label: 'Publish', icon: 'Publish' },
			{ id: 'depublish', label: 'Depublish', icon: 'PublishOff' },
		])

		expect(
			wrapper
				.find('[data-testid="cn-bulk-action-publish"] i')
				.attributes('data-icon'),
		).toBe('Publish')
		expect(
			wrapper
				.find('[data-testid="cn-bulk-action-depublish"] i')
				.attributes('data-icon'),
		).toBe('PublishOff')
		expect(wrapper.find('[data-testid="cn-bulk-action-publish"]').text()).toBe(
			'Publish',
		)
	})

	it('leaves an action without an icon, or with a legacy icon class, as it is', () => {
		const wrapper = mountBar([
			{ id: 'lock', label: 'Lock' },
			{ id: 'old', label: 'Old', icon: 'icon-delete' },
		])

		expect(wrapper.findAll('i')).toHaveLength(0)
	})

	it('keeps an icon the button already has', () => {
		const own = () => [h('i', { 'data-icon': 'Own' })]
		const tree = h('div', [
			h(Button, { 'data-testid': 'cn-bulk-action-publish' }, { icon: own }),
		])

		withBulkActionIcons(tree, [{ id: 'publish', icon: 'Publish' }], Icon)

		expect(tree.children[0].children.icon).toBe(own)
	})
})
