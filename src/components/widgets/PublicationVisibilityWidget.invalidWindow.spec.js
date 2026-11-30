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

/**
 * Mount the widget for a scheduled publication, as the detail page hands it in.
 *
 * @param {object} objectData The loaded publication.
 * @return {Promise<object>} The wrapper.
 */
async function mountWidget(objectData) {
	axios.get.mockImplementation((url) =>
		Promise.resolve({
			data: url.endsWith('/visibility') ? { state: 'scheduled' } : [],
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
})
