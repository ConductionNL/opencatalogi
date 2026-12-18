/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * InstanceModeConfirmDialog renders inside the CnDialog shell it imports
 * itself. The admin settings bundle registers no component globally, so a
 * missing import left `<CnDialog>` an unknown element: the question showed
 * inline on the settings page and no dialog opened (live e2e
 * instance-staging-mode.spec.ts:49, 8 Dec 2026). No stub is passed here, so
 * the test fails again if the import goes.
 *
 * @spec openspec/changes/archive/2026-11-25-instance-staging-mode/specs/admin-settings/spec.md#requirement-an-administrator-puts-the-instance-in-staging-req-stg-001
 */

import { mount } from '@vue/test-utils'
import InstanceModeConfirmDialog from './InstanceModeConfirmDialog.vue'

jest.mock('@nextcloud/l10n', () => ({ translate: (app, text) => text }))

/**
 * Mount the dialog without any global stubs.
 *
 * @param {object} props Props to override.
 * @return {object} The wrapper.
 */
function mountDialog(props = {}) {
	return mount(InstanceModeConfirmDialog, {
		props: { open: true, mode: 'staging', ...props },
		global: { mocks: { t: (app, text) => text } },
	})
}

describe('InstanceModeConfirmDialog', () => {
	it('opens in the CnDialog shell it imports, named for the change', () => {
		const wrapper = mountDialog()

		const dialog = wrapper.findComponent({ name: 'CnDialog' })
		expect(dialog.exists()).toBe(true)
		expect(dialog.props('name')).toBe('Change the instance mode')
		expect(wrapper.find('cndialog').exists()).toBe(false)
	})

	it('asks the staging question inside the dialog', () => {
		const wrapper = mountDialog()

		expect(wrapper.findComponent({ name: 'CnDialog' }).text()).toContain(
			'Hand-overs are kept as dry runs',
		)
	})

	it('asks the production question when switching back', () => {
		const wrapper = mountDialog({ mode: 'production' })

		expect(wrapper.findComponent({ name: 'CnDialog' }).text()).toContain(
			'Put this instance back in production?',
		)
	})

	it('renders nothing while closed', () => {
		const wrapper = mountDialog({ open: false })

		expect(wrapper.findComponent({ name: 'CnDialog' }).exists()).toBe(false)
	})
})
