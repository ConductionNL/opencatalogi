/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The outcome of a publish or a withdraw is announced (REQ-OFA-003): the
 * message lands in a polite live region that is in the page before the
 * message is, so a screen reader reads it when it appears.
 *
 * @spec openspec/changes/officer-flow-accessibility/tasks.md#task-3.2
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

const VISIBILITY_URL = '/apps/opencatalogi/api/publications/pub-1/visibility'

/**
 * Mount the widget for publication pub-1 in the given state, and let its reads settle.
 *
 * @param {string} state The state the server answers.
 * @return {Promise<object>} The wrapper.
 */
async function mountWidget(state) {
	axios.get.mockImplementation((url) => {
		if (url === VISIBILITY_URL) {
			return Promise.resolve({ data: { state, canPublish: true } })
		}
		return Promise.resolve({ data: { results: [] } })
	})
	const wrapper = mount(PublicationVisibilityWidget, {
		props: { objectId: 'pub-1', register: 'reg-1', schema: 'pubs' },
		global: {
			mocks: { t: T },
			stubs: {
				WithdrawPublicationDialog: true,
				RepublishDocumentDialog: true,
			},
		},
	})
	await flushPromises()
	return wrapper
}

/**
 * The live region of the widget.
 *
 * @param {object} wrapper The mounted widget.
 * @return {object} The region's wrapper.
 */
function region(wrapper) {
	return wrapper.find('[data-testid="publication-visibility-outcome"]')
}

beforeEach(() => {
	axios.get.mockReset()
	axios.post.mockReset()
})

describe('the publish and withdraw outcome is announced', () => {
	it('renders an empty polite status region before any move', async () => {
		const wrapper = await mountWidget('approved')

		expect(region(wrapper).exists()).toBe(true)
		expect(region(wrapper).attributes('role')).toBe('status')
		expect(region(wrapper).attributes('aria-live')).toBe('polite')
		expect(region(wrapper).attributes('aria-atomic')).toBe('true')
		expect(region(wrapper).text()).toBe('')
	})

	it('puts the publish outcome inside the region', async () => {
		const wrapper = await mountWidget('approved')
		axios.post.mockResolvedValue({ data: {} })

		await wrapper.vm.publish()
		await flushPromises()

		expect(region(wrapper).text()).toContain('The publication is public.')
	})

	it('puts the withdraw outcome inside the region', async () => {
		const wrapper = await mountWidget('public')

		wrapper.vm.showWithdrawn([])
		await flushPromises()

		expect(region(wrapper).text()).toContain(
			'Withdrawn, and every channel confirmed.',
		)
	})

	it('puts a refusal inside the region too', async () => {
		const wrapper = await mountWidget('approved')
		axios.post.mockRejectedValue({ response: { status: 500 } })

		await wrapper.vm.publish()
		await flushPromises()

		expect(region(wrapper).text()).toContain('That did not work. Try again.')
	})
	it("announces a publish made from the page's Actions menu", async () => {
		const wrapper = await mountWidget('approved')
		axios.get.mockImplementation((url) =>
			Promise.resolve(
				url === VISIBILITY_URL
					? { data: { state: 'public', canPublish: true } }
					: { data: { results: [] } },
			),
		)

		await wrapper.vm.$options.watch.lifecycleKey.call(
			wrapper.vm,
			'pub-1|public|2026-11-29T10:00:00Z|',
			'pub-1|approved||',
		)
		await flushPromises()

		expect(region(wrapper).text()).toContain('The publication is public.')
	})

	it('announces nothing when the record changed but its state did not', async () => {
		const wrapper = await mountWidget('approved')

		await wrapper.vm.$options.watch.lifecycleKey.call(
			wrapper.vm,
			'pub-1|approved|2026-12-01T10:00:00Z|',
			'pub-1|approved||',
		)
		await flushPromises()

		expect(region(wrapper).text()).toBe('')
	})
})
