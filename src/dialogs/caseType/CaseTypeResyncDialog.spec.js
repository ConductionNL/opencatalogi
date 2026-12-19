/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for `CaseTypeResyncDialog.vue`: it finds the case type the
 * entry names, lists what differs from the source with Keep or Take, and posts
 * only the taken properties.
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import CaseTypeResyncDialog from './CaseTypeResyncDialog.vue'
import { navigationStore } from '../../store/store.js'

// @nextcloud/auth ships ESM that Jest does not transform; the stores only
// read the request token and current user from it, so stub that boundary.
jest.mock('@nextcloud/auth', () => ({
	getRequestToken: () => 'tok',
	getCurrentUser: () => ({ uid: 'admin', displayName: 'Admin' }),
}))

jest.mock('@nextcloud/axios', () => ({
	__esModule: true,
	default: { get: jest.fn(), post: jest.fn() },
}))

jest.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key) =>
		({ service_catalogue_register: '31', case_type_definition_schema: '1555' })[
			key
		],
}))

const definition = {
	id: 'def-1',
	identifier: 'ZT-EVENEMENT',
	title: 'Evenementenvergunning',
}
const diff = {
	sourceVersion: '2027',
	changes: [
		{
			property: 'duration',
			localValue: '8 weken',
			sourceValue: '10 weken',
			locallyChanged: false,
		},
		{
			property: 'description',
			localValue: 'Lokaal aangepast',
			sourceValue: 'Nieuw',
			locallyChanged: true,
		},
	],
	locallyChanged: ['description'],
}

/**
 * @param {object} properties The dialog properties.
 * @return {object} The wrapper.
 */
function open(properties) {
	navigationStore.setDialog('caseTypeResync', properties)
	return mount(CaseTypeResyncDialog)
}

/**
 * Open the dialog with an CnDialog that renders its actions, so the buttons can be pressed.
 *
 * @param {object} properties The dialog properties.
 * @return {object} The wrapper.
 */
function openWithActions(properties) {
	navigationStore.setDialog('caseTypeResync', properties)
	return mount(CaseTypeResyncDialog, {
		global: {
			stubs: {
				CnDialog: {
					template:
						'<div><slot /><footer><slot name="actions" /></footer></div>',
				},
				NcButton: {
					props: ['disabled'],
					emits: ['click'],
					template:
						'<button :disabled="disabled" @click="$emit(\'click\')"><slot name="icon" /><slot /></button>',
				},
				NcLoadingIcon: { template: '<span class="applying" />' },
			},
		},
	})
}

describe('CaseTypeResyncDialog', () => {
	beforeEach(() => {
		jest.spyOn(console, 'log').mockImplementation(() => {})
		axios.get.mockImplementation((url) =>
			Promise.resolve({
				data: url.includes('/resync') ? diff : { results: [definition] },
			}),
		)
		axios.post.mockResolvedValue({ data: definition })
	})

	afterEach(() => {
		jest.clearAllMocks()
		jest.restoreAllMocks()
	})

	it('finds the case type by its identifier and lists what differs', async () => {
		const wrapper = open({
			caseType: 'ZT-EVENEMENT',
			entryTitle: 'Evenementenvergunning',
		})
		await flushPromises()

		const [lookupUrl, lookup] = axios.get.mock.calls[0]
		expect(lookupUrl).toMatch(/\/apps\/openregister\/api\/objects\/31\/1555$/)
		expect(lookup.params).toEqual({ identifier: 'ZT-EVENEMENT', _limit: 1 })
		expect(axios.get.mock.calls[1][0]).toMatch(
			/\/apps\/opencatalogi\/api\/case-types\/def-1\/resync$/,
		)
		expect(
			wrapper
				.findAll('tbody tr')
				.map((row) => row.attributes('data-property')),
		).toEqual(['duration', 'description'])
		expect(wrapper.vm.choices).toEqual({ duration: 'take', description: 'keep' })
	})

	it('posts only the taken properties', async () => {
		const wrapper = open({ caseType: 'ZT-EVENEMENT' })
		await flushPromises()

		await wrapper.vm.apply()

		expect(axios.post).toHaveBeenCalledTimes(1)
		const [url, body] = axios.post.mock.calls[0]
		expect(url).toMatch(/\/case-types\/def-1\/resync$/)
		expect(body).toEqual({ accepted: ['duration'] })
		expect(wrapper.vm.state).toBe('done')
	})

	it('takes the choice made on a row', async () => {
		const wrapper = open({ caseType: 'ZT-EVENEMENT' })
		await flushPromises()

		const radios = wrapper
			.find('tbody tr[data-property="duration"]')
			.findAllComponents({ name: 'NcCheckboxRadioSwitch' })
		expect(radios).toHaveLength(2)
		await radios[0].vm.$emit('update:modelValue', 'keep')
		expect(wrapper.vm.choices.duration).toBe('keep')

		const description = wrapper
			.find('tbody tr[data-property="description"]')
			.findAllComponents({ name: 'NcCheckboxRadioSwitch' })
		await description[1].vm.$emit('update:modelValue', 'take')
		expect(wrapper.vm.choices).toEqual({ duration: 'keep', description: 'take' })

		await wrapper.vm.apply()
		expect(axios.post.mock.calls[0][1]).toEqual({ accepted: ['description'] })
	})

	it('resyncs from its button, shows the spinner meanwhile, then offers only Close', async () => {
		let answer
		axios.post.mockImplementation(
			() =>
				new Promise((resolve) => {
					answer = resolve
				}),
		)
		const setDialog = jest.spyOn(navigationStore, 'setDialog')
		const wrapper = openWithActions({ caseType: 'ZT-EVENEMENT' })
		await flushPromises()

		expect(
			wrapper.findAll('footer button').map((button) => button.text()),
		).toEqual(['Cancel', 'Resync'])
		await wrapper.findAll('footer button')[1].trigger('click')
		await wrapper.vm.$nextTick()
		expect(wrapper.find('footer .applying').exists()).toBe(true)
		expect(
			wrapper.findAll('footer button')[1].attributes('disabled'),
		).toBeDefined()

		answer({ data: definition })
		await flushPromises()

		const buttons = wrapper.findAll('footer button')
		expect(buttons.map((button) => button.text())).toEqual(['Close'])
		await buttons[0].trigger('click')
		expect(setDialog).toHaveBeenCalledWith(false)
	})

	it('says an entry without a case type has nothing to resync', async () => {
		const wrapper = open({ caseType: '', entryTitle: 'Afschrift' })
		await flushPromises()

		expect(axios.get).not.toHaveBeenCalled()
		expect(wrapper.vm.state).toBe('no-case-type')
		expect(wrapper.text()).toContain('starts no case type')
	})

	it('offers nothing to apply for an entry without a case type, only Close', async () => {
		const wrapper = openWithActions({ caseType: '', entryTitle: 'Afschrift' })
		await flushPromises()

		expect(wrapper.text()).toContain('starts no case type')
		expect(wrapper.find('.case-type-resync__table').exists()).toBe(false)
		expect(wrapper.findAll('footer button')).toHaveLength(1)
	})

	it("shows the server's reason when the source cannot be reached", async () => {
		axios.get.mockImplementation((url) =>
			url.includes('/resync')
				? Promise.reject({
						response: {
							data: {
								message: 'The national catalogue is unreachable.',
							},
						},
					})
				: Promise.resolve({ data: { results: [definition] } }),
		)
		const wrapper = open({ caseType: 'ZT-EVENEMENT' })
		await flushPromises()

		expect(wrapper.vm.state).toBe('error')
		expect(wrapper.text()).toContain('The national catalogue is unreachable.')
		expect(axios.post).not.toHaveBeenCalled()
	})
})
