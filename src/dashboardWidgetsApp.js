/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * OpenCatalogi's Nextcloud Dashboard widgets. This module is the async half of
 * the dashboardWidgets entry: it loads (with Vue, the nextcloud-vue code and
 * the library stylesheet) only when the Dashboard draws an OpenCatalogi
 * widget, not on every Dashboard load.
 *
 * @spec openspec/specs/dashboard/spec.md
 */

import { translatePlural as n, translate as t } from '@nextcloud/l10n'
import { generateFilePath } from '@nextcloud/router'
import { createApp } from 'vue'
import CatalogiWidget from './views/widgets/CatalogiWidget.vue'
import MostViewedPublicationsWidget from './views/widgets/MostViewedPublicationsWidget.vue'
import RetentionWidget from './views/widgets/RetentionWidget.vue'
import UnpublishedAttachmentsWidget from './views/widgets/UnpublishedAttachmentsWidget.vue'
import UnpublishedPublicationsWidget from './views/widgets/UnpublishedPublicationsWidget.vue'

/** The widget component per widget id (lib/Dashboard/*Widget::getId()). */
const COMPONENTS = {
	opencatalogi_catalogi_widget: CatalogiWidget,
	opencatalogi_unpublished_publications_widget: UnpublishedPublicationsWidget,
	opencatalogi_unpublished_attachments_widget: UnpublishedAttachmentsWidget,
	opencatalogi_most_viewed_publications_widget: MostViewedPublicationsWidget,
	opencatalogi_retention_widget: RetentionWidget,
}

/**
 * Link the library stylesheet (css/nextcloud-vue.css, copied there by the
 * build) once, before the first widget mounts.
 *
 * @param {string} version The `v` cache key the entry script was served with.
 * @return {void}
 * @spec openspec/specs/dashboard/spec.md
 */
function linkLibraryStylesheet(version) {
	if (libraryStylesheetLinked()) {
		return
	}
	const link = document.createElement('link')
	link.rel = 'stylesheet'
	link.href =
		generateFilePath('opencatalogi', 'css', 'nextcloud-vue.css')
		+ (version ? '?v=' + encodeURIComponent(version) : '')
	link.dataset.opencatalogiLibraryCss = ''
	document.head.appendChild(link)
}

/**
 * Whether the library stylesheet is already linked in the page.
 *
 * @return {boolean} True when a link for it exists.
 */
function libraryStylesheetLinked() {
	return Boolean(
		document.querySelector('link[data-opencatalogi-library-css]')
		|| document.querySelector(
			'link[href*="/opencatalogi/css/nextcloud-vue.css"]',
		),
	)
}

/**
 * Mount one OpenCatalogi widget into the panel the Dashboard gave it, with the
 * Dashboard's title and the l10n helpers.
 *
 * @param {string} id The widget id.
 * @param {HTMLElement} el The panel's content element.
 * @param {object} [context] The Dashboard's callback context (`{ widget }`).
 * @param {string} [version] The `v` cache key, for the stylesheet link.
 * @return {boolean} Whether a widget with that id was mounted.
 * @spec openspec/specs/dashboard/spec.md
 */
export function mountDashboardWidget(id, el, context = {}, version = '') {
	const component = COMPONENTS[id]
	if (!component) {
		return false
	}
	linkLibraryStylesheet(version)
	const app = createApp(component, { title: context?.widget?.title })
	app.mixin({ methods: { t, n } })
	app.mount(el)
	return true
}

/** The widget ids this module mounts. */
export const mountedWidgetIds = Object.keys(COMPONENTS)
