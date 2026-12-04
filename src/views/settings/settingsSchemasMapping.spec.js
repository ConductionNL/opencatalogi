/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The conversion between the page's per-type register and schema keys and
 * the `{ register, <type>_schema }` shape `CnRegisterMapping` reads and saves
 * (admin-settings 11.3).
 *
 * @spec openspec/changes/archive/2026-11-30-admin-settings/tasks.md#task-11-implement-the-admin-settings-vue-components
 */

import {
	registerMappingConfiguration,
	registerMappingGroups,
	registerMappingPayload,
} from './settingsSchemas.js'

describe('registerMappingGroups', () => {
	it.each([[[]], [undefined], ['catalog']])(
		'draws no group without object types (%j)',
		(types) => {
			expect(registerMappingGroups(types, 'Publications')).toEqual([])
		},
	)

	it("reads every type's schema from its own key and shares one register", () => {
		const [group] = registerMappingGroups(
			['catalog', 'pageView'],
			'Publications',
		)
		expect(group.registerConfigKey).toBe('register')
		expect(group.types.map((type) => type.configKey)).toEqual([
			'catalog_schema',
			'pageView_schema',
		])
		expect(group.types[1].label).toBe('PageView')
	})
})

describe('registerMappingConfiguration', () => {
	it('is empty for a page with nothing selected', () => {
		expect(registerMappingConfiguration(['catalog'], {}, null)).toEqual({
			register: '',
			catalog_schema: '',
		})
		expect(registerMappingConfiguration(undefined, undefined, null)).toEqual({
			register: '',
		})
	})
})

describe('registerMappingPayload', () => {
	it.each([[null], [{}], [{ register: '' }], [{ register: 0 }]])(
		'stores nothing without a register (%j)',
		(mapping) => {
			expect(registerMappingPayload(['catalog'], mapping)).toBe(null)
		},
	)

	it('stores an empty schema for a type the mapping leaves out', () => {
		expect(registerMappingPayload(['catalog'], { register: '3' })).toEqual({
			catalog_source: 'openregister',
			catalog_register: '3',
			catalog_schema: '',
		})
	})

	it('round-trips what the page hands the mapping', () => {
		const types = ['catalog', 'theme']
		const mapping = registerMappingConfiguration(
			types,
			{ catalog: { schema: { value: '12' } } },
			{ value: '5' },
		)
		expect(registerMappingPayload(types, mapping)).toEqual({
			catalog_source: 'openregister',
			catalog_register: '5',
			catalog_schema: '12',
			theme_source: 'openregister',
			theme_register: '5',
			theme_schema: '',
		})
	})
})
