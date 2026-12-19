/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for `PubliccodeHarvest.vue` on an instance without
 * integriq: the section says the harvest needs integriq and offers no set
 * up, switch on or run button.
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import PubliccodeHarvest from './PubliccodeHarvest.vue'

jest.mock('@nextcloud/axios', () => ({
	__esModule: true,
	default: { get: jest.fn(), post: jest.fn() },
}))
jest.mock('@nextcloud/router', () => ({ generateUrl: (path) => '/nc' + path }))

const BUTTONS = [
	'publiccode-harvest-setup',
	'publiccode-harvest-enable',
	'publiccode-harvest-disable',
	'publiccode-harvest-run',
]

/**
 * Mount the section with the status the server answers.
 *
 * @param {object} status The harvest status.
 * @return {Promise<object>} The wrapper.
 */
async function section(status) {
	axios.get.mockResolvedValue({ data: status })
	const wrapper = mount(PubliccodeHarvest, {
		global: {
			mocks: {
				t: (app, text, vars = {}) =>
					text.replace(/\{(\w+)\}/g, (m, key) => String(vars[key])),
			},
		},
	})
	await flushPromises()
	return wrapper
}

describe('PubliccodeHarvest without integriq', () => {
	it('says the harvest needs integriq and shows no set up, switch on or run button', async () => {
		const wrapper = await section({ integriq: false })

		expect(
			wrapper.find('[data-testid="publiccode-harvest-needs-integriq"]').text(),
		).toContain('The GitHub harvest needs integriq')
		for (const id of BUTTONS) {
			expect(wrapper.find(`[data-testid="${id}"]`).exists()).toBe(false)
		}
		expect(axios.post).not.toHaveBeenCalled()
	})
})
