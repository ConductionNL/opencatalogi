/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Visibility card shows an error while the publication's depublication
 * date falls on or before its coming publication date, because it then never
 * goes live.
 *
 * @spec openspec/specs/publications/spec.md
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import PublicationVisibilityWidget from './PublicationVisibilityWidget.vue'

jest.mock('@nextcloud/axios', () => ({ get: jest.fn(), post: jest.fn() }))
jest.mock('@nextcloud/router', () => ({
	generateUrl: (path, params = {}) =>
		path.replace(/{(\w+)}/g, (_, key) => params[key]),
}))

const T = (app, text, vars = {}) => text.replace(/{(\w+)}/g, (_, key) => vars[key])
const ERROR = '[data-testid="publication-visibility-invalid-window"]'
const STATE = '[data-testid="publication-visibility-state"]'
const NEVER_OPENS = {
	publicationDate: '2999-12-02T00:00:00Z',
	depublicationDate: '2999-12-01T00:00:00Z',
}

/**
 * Mount the widget for a publication, as the detail page hands it in.
 *
 * @param {object} objectData The loaded publication.
 * @param {string} [state] The state the server answers.
 * @return {Promise<object>} The wrapper.
 */
async function mountWidget(objectData, state = 'scheduled') {
	axios.get.mockImplementation((url) =>
		Promise.resolve({
			data: url.endsWith('/visibility') ? { state } : [],
		}),
	)
	const wrapper = mount(PublicationVisibilityWidget, {
		props: { objectId: 'pub-1', register: 'reg-1', schema: 'pubs', objectData },
		global: {
			mocks: { t: T },
			stubs: { WithdrawPublicationDialog: true },
		},
	})
	await flushPromises()
	return wrapper
}

describe('PublicationVisibilityWidget invalid window', () => {
	it('shows an error when the window closes before it opens', async () => {
		const wrapper = await mountWidget({
			publicationDate: '2999-12-02T00:00:00Z',
			depublicationDate: '2999-12-01T00:00:00Z',
		})

		expect(wrapper.find(ERROR).text()).toBe(
			'This publication never goes live: its depublication date is on or before its publication date. Change one of the dates.',
		)
	})

	it('says nothing for a window that opens before it closes', async () => {
		const wrapper = await mountWidget({
			publicationDate: '2999-12-01T00:00:00Z',
			depublicationDate: '2999-12-02T00:00:00Z',
		})

		expect(wrapper.find(ERROR).exists()).toBe(false)
	})

	it('says nothing once a scheduled publication was taken down', async () => {
		const wrapper = await mountWidget({
			publicationDate: '2999-12-01T00:00:00Z',
			depublicationDate: '2020-01-01T00:00:00Z',
		})

		expect(wrapper.find(ERROR).exists()).toBe(false)
	})

	it('shows the error instead of the scheduled label', async () => {
		const wrapper = await mountWidget(NEVER_OPENS)

		expect(wrapper.find(STATE).exists()).toBe(false)
	})

	it('drops the error once the publication is published now', async () => {
		axios.post.mockResolvedValue({ data: { state: 'public' } })
		const wrapper = await mountWidget(NEVER_OPENS)

		await wrapper.vm.publish()
		await flushPromises()

		expect(wrapper.find(ERROR).exists()).toBe(false)
		expect(wrapper.find(STATE).text()).toBe('Public.')
	})

	it('says nothing while the server says the publication is not scheduled', async () => {
		const wrapper = await mountWidget(NEVER_OPENS, 'withdrawn')

		expect(wrapper.find(ERROR).exists()).toBe(false)
	})
})
