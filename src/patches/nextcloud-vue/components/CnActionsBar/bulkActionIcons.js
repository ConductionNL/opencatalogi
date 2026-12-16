/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The part of the local CnActionsBar patch that gives a bulk action its icon (see CnActionsBar.js next to it).
 *
 * The selection bar draws a bulk action from `bulkActions` as a button with its label only, while its own Copy
 * selected and Delete selected carry an icon, and so does a bulk action under its More menu. This adds the action's
 * `icon` to its button in the tree the library's render returns.
 *
 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-a-selection-action-shows-its-icon-plf-002
 */

import { h } from 'vue'

/** The `data-testid` the library gives a bulk action's button, before the action's id. */
const BULK_TEST_ID = 'cn-bulk-action-'

/**
 * The icon name of each bulk action that has one, by its button's `data-testid`. A legacy `icon-*` class is left
 * out, as the library's header actions leave it out.
 *
 * @param {Array<object>} actions The bulk actions.
 * @return {Map<string, string>} The icon names.
 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-a-selection-action-shows-its-icon-plf-002
 */
function iconsByTestId(actions) {
	const icons = new Map()
	for (const action of Array.isArray(actions) ? actions : []) {
		const icon = action?.icon
		if (typeof icon === 'string' && icon !== '' && !icon.startsWith('icon-')) {
			icons.set(BULK_TEST_ID + action.id, icon)
		}
	}
	return icons
}

/**
 * Give every bulk action's button in a rendered tree the action's icon, unless it already has one.
 *
 * @param {object} tree The tree the library's render returned.
 * @param {Array<object>} actions The bulk actions.
 * @param {object} Icon The component that draws an icon by `name`.
 * @return {object} The same tree.
 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-a-selection-action-shows-its-icon-plf-002
 */
export function withBulkActionIcons(tree, actions, Icon) {
	const icons = iconsByTestId(actions)
	if (icons.size === 0) {
		return tree
	}
	const visit = (node) => {
		if (Array.isArray(node)) {
			node.forEach(visit)
			return
		}
		if (!node || typeof node !== 'object') {
			return
		}
		const name = icons.get(node.props?.['data-testid'])
		const slots = node.children
		if (
			name
			&& slots
			&& typeof slots === 'object'
			&& !Array.isArray(slots)
			&& !slots.icon
		) {
			slots.icon = () => [h(Icon, { name, size: 20 })]
		}
		if (Array.isArray(slots)) {
			slots.forEach(visit)
		}
	}
	visit(tree)
	return tree
}
