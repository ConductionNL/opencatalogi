/**
 * The admin settings page splits into the tabs of board OcCatalogueSettings:
 * General, Publishing, Harvesting and Federation. Every section the page had
 * sits in the panel of its tab, and a link to the harvest feeds opens the
 * Harvesting tab.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/admin-settings/spec.md#requirement-the-admin-page-splits-into-tabs
 */

import { readFileSync } from 'node:fs'
import path from 'node:path'
import { describe, expect, it } from 'vitest'
import {
	ADMIN_TAB_IDS,
	adminTabs,
	adminTabUrl,
} from '../../src/views/settings/settingsTabs.js'

const ROOT = path.resolve(__dirname, '../..')
const SETTINGS = readFileSync(
	path.join(ROOT, 'src/views/settings/Settings.vue'),
	'utf8',
)
const TEMPLATE = SETTINGS.slice(0, SETTINGS.indexOf('</CnAdminSettingsShell>'))

const t = (app, text) => `${app}:${text}`

/**
 * The section names (`:name="t('opencatalogi', '...')"`) in a piece of template.
 * Data storage is nextcloud-vue's `CnRegisterMapping`, which draws its own
 * settings section (admin-settings 11.3), so it counts as one.
 *
 * @param {string} source - a piece of the template
 * @return {string[]} the names, in order
 */
function sectionNames(source) {
	return [
		...source.matchAll(
			/<(?:NcSettingsSection|CnRegisterMapping)\s(?:[^>"]|"[^"]*")*?:name="t\('opencatalogi', '([^']+)'\)"/gs,
		),
	].map((match) => match[1])
}

/**
 * The template inside the `tab-<id>` slot.
 *
 * @param {string} id - a tab id
 * @return {string} the slot's content
 */
function panel(id) {
	const open = `<template #tab-${id}>`
	const start = TEMPLATE.indexOf(open)
	expect(start, `slot tab-${id}`).toBeGreaterThan(-1)
	return TEMPLATE.slice(
		start + open.length,
		TEMPLATE.indexOf('\n\t\t</template>', start),
	)
}

describe('the admin settings tabs', () => {
	it('draws General, Publishing, Harvesting and Federation, General first', () => {
		expect(adminTabs(t)).toEqual([
			{ id: 'general', label: 'opencatalogi:General' },
			{ id: 'publishing', label: 'opencatalogi:Publishing' },
			{ id: 'harvest', label: 'opencatalogi:Harvesting' },
			{ id: 'federation', label: 'opencatalogi:Federation' },
		])
		expect(adminTabs(t).map((tab) => tab.id)).toEqual([...ADMIN_TAB_IDS])
	})

	it('draws the strip in the board look, mounts only the open tab and keeps it in the fragment', () => {
		const shell = TEMPLATE.slice(
			TEMPLATE.indexOf('<CnAdminSettingsShell'),
			TEMPLATE.indexOf('<template #actions>'),
		)
		expect(shell).toContain('look="board"')
		expect(shell).toContain(':tabs="adminTabs"')
		expect(shell).toContain('tabsVariant="underline"')
		expect(shell).toMatch(/\blazyTabs\b/)
		expect(shell).toMatch(/\btabInFragment\b/)
	})

	it('keeps data storage, instance mode and the rights per group on General', () => {
		const general = TEMPLATE.slice(0, TEMPLATE.indexOf('<template #tab-'))
		expect(sectionNames(general)).toEqual([
			'Data storage',
			'Instance mode',
			'Rights per group',
		])
	})

	it('puts every other section in the panel of its tab', () => {
		expect(sectionNames(panel('publishing'))).toEqual([
			'Publishing Options',
			'Council documents',
		])
		expect(sectionNames(panel('harvest'))).toEqual([
			'Woo-index harvester readiness',
			'GitHub harvest',
			'Harvest feeds',
		])
		expect(sectionNames(panel('federation'))).toEqual(['Federation sync'])
	})

	it('keeps every section the page had', () => {
		expect(sectionNames(TEMPLATE)).toHaveLength(9)
	})

	it('has no slot for a tab the strip does not draw', () => {
		const slots = [...TEMPLATE.matchAll(/<template #tab-([a-z-]+)>/g)].map(
			(match) => match[1],
		)
		expect(slots).toEqual(ADMIN_TAB_IDS.slice(1))
	})
})

describe('the address of a tab', () => {
	it('puts the tab in the fragment', () => {
		expect(
			adminTabUrl('/index.php/settings/admin/opencatalogi', 'harvest'),
		).toBe('/index.php/settings/admin/opencatalogi#harvest')
	})

	it('refuses a tab the page does not have', () => {
		expect(() =>
			adminTabUrl('/settings/admin/opencatalogi', 'section-harvest-feeds'),
		).toThrow('Unknown admin tab')
	})
})
