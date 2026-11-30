/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The ids of OpenCatalogi's Nextcloud Dashboard widgets, as each PHP widget's
 * getId() returns them (lib/Dashboard). Kept apart so the dashboardWidgets
 * entry can register them without loading the widgets.
 *
 * @spec openspec/changes/dashboard-widgets-on-demand/specs/dashboard-widgets-on-demand/spec.md
 */

export const DASHBOARD_WIDGET_IDS = [
	'opencatalogi_catalogi_widget',
	'opencatalogi_unpublished_publications_widget',
	'opencatalogi_unpublished_attachments_widget',
	'opencatalogi_most_viewed_publications_widget',
	'opencatalogi_retention_widget',
]
