/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The tabs of the admin settings page (board OcCatalogusBeheer, hydra
 * admin-settings-tabs). The shell keeps the open tab in the fragment
 * (`#<id>`), so these ids are also the addresses other screens link to.
 */

/** The tab ids, in the order the strip draws them; the first is General. */
export const ADMIN_TAB_IDS = Object.freeze(['general', 'publishing', 'harvest', 'federation'])

/**
 * The tab strip of the admin settings page.
 *
 * The labels are literal catalogue keys so the l10n scanners find them.
 *
 * @param {function(string, string): string} t - the Nextcloud translate function
 * @return {Array<{id: string, label: string}>} the tabs, General first
 * @spec openspec/changes/admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-page-splits-into-tabs
 */
export function adminTabs(t) {
	return [
		{ id: 'general', label: t('opencatalogi', 'General') },
		{ id: 'publishing', label: t('opencatalogi', 'Publishing') },
		{ id: 'harvest', label: t('opencatalogi', 'Harvesting') },
		{ id: 'federation', label: t('opencatalogi', 'Federation') },
	]
}

/**
 * The address of one tab of the admin settings page.
 *
 * @param {string} base - the page address, e.g. generateUrl('/settings/admin/opencatalogi')
 * @param {string} id - one of ADMIN_TAB_IDS
 * @return {string} the address with the tab in the fragment
 * @spec openspec/changes/admin-settings-tabs/specs/admin-settings/spec.md#requirement-the-admin-page-splits-into-tabs
 */
export function adminTabUrl(base, id) {
	if (!ADMIN_TAB_IDS.includes(id)) {
		throw new Error(`Unknown admin tab: ${id}`)
	}
	return `${base}#${id}`
}
