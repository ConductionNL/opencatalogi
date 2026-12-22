/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * DeleteListingDialog runs in the dialog shell: CnDialog's `name` draws the
 * heading and names the dialog, so the body carries no title of its own.
 *
 * @spec openspec/specs/dashboard/spec.md
 */

import { shallowMount } from '@vue/test-utils'
import DeleteListingDialog from './DeleteListingDialog.vue'

jest.mock('../../store/store.js', () => ({
	navigationStore: { dialog: 'deleteListing', setDialog: jest.fn() },
	objectStore: {
		getActiveObject: () => ({ id: 'listing-1', title: 'Zuiddrecht catalogue' }),
		deleteObject: jest.fn(),
	},
}))

jest.mock('@conduction/nextcloud-vue', () => ({
	CnDialog: { name: 'CnDialog', props: ['name'], template: '<div><slot /></div>' },
}))

describe('DeleteListingDialog', () => {
	it('gives the shell its title and draws none of its own', () => {
		const wrapper = shallowMount(DeleteListingDialog, {
			global: {
				mocks: {
					t: (app, text, vars) => text.replace('{name}', vars?.name ?? ''),
				},
				stubs: {
					CnDialog: {
						name: 'CnDialog',
						props: ['name'],
						template: '<div class="cn-dialog"><slot /></div>',
					},
				},
			},
		})
		expect(wrapper.findComponent({ name: 'CnDialog' }).props('name')).toBe(
			'Delete Listing',
		)
		expect(wrapper.find('h2').exists()).toBe(false)
		expect(wrapper.text()).toContain(
			'Do you want to delete the listing Zuiddrecht catalogue?',
		)
	})
})
