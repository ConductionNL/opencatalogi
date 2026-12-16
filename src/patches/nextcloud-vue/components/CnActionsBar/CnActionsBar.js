/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Local addition to `@conduction/nextcloud-vue` 2.129.0 `components/CnActionsBar/CnActionsBar.vue.js`, swapped in at
 * build time by webpack.config.js (`libraryPatches`) so this release does not take a library update.
 *
 * It is the library's actions bar, whose render also gives each bulk action's button in the selection bar the
 * action's icon (see bulkActionIcons.js). Drop it, and its entry in webpack.config.js, once the library draws a bulk
 * action's icon itself.
 *
 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-a-selection-action-shows-its-icon-plf-002
 */

import LibraryActionsBar from '@conduction/nextcloud-vue/dist/esm/components/CnActionsBar/CnActionsBar.vue.js'
import CnIcon from '@conduction/nextcloud-vue/dist/esm/components/CnIcon/CnIcon.vue.js'
import { withBulkActionIcons } from './bulkActionIcons.js'

export default {
	...LibraryActionsBar,

	/**
	 * The library's render, with the bulk actions' icons.
	 *
	 * @param {object} ctx The component's render context.
	 * @param {...unknown} rest The render's other arguments, passed on.
	 * @return {object} The rendered tree.
	 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-a-selection-action-shows-its-icon-plf-002
	 */
	render(ctx, ...rest) {
		return withBulkActionIcons(
			LibraryActionsBar.render(ctx, ...rest),
			ctx.bulkActions,
			CnIcon,
		)
	},
}
