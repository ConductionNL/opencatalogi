/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A harvested publication on its page (REQ-HFI-005): the status card says
 * "Harvested from" with the feed's name, linking to the feed's card in the
 * admin settings. A reader who may not list the feeds sees only that it was
 * harvested, and a publication without `derivedFrom` shows no line.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.3
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import HarvestedFromLine from './HarvestedFromLine.vue'
import PublicationVisibilityWidget from './PublicationVisibilityWidget.vue'

jest.mock('@nextcloud/axios', () => ({ get: jest.fn(), post: jest.fn() }))
jest.mock('@nextcloud/router', () => ({
	generateUrl: (path, params = {}) =>
		'/index.php' + path.replace(/{(\w+)}/g, (_, key) => params[key]),
}))

const T = (app, text, vars = {}) => text.replace(/{(\w+)}/g, (_, key) => vars[key])

const VISIBILITY_URL =
	'/index.php/apps/opencatalogi/api/publications/pub-1/visibility'
const FEEDS_URL = '/index.php/apps/opencatalogi/api/harvest/feeds'
const FEEDS = {
	results: [
		{ id: 7, uuid: 'src-7', title: 'Open data Zuiddrecht' },
		{ id: 8, uuid: 'src-8', title: 'Buurgemeente' },
	],
}

/**
 * Mount the widget for publication pub-1 with the page's object.
 *
 * @param {object} object The publication as the page read it.
 * @param {Function} feeds What the feed list answers.
 * @return {Promise<object>} The wrapper.
 */
async function mountWidget(object, feeds = () => Promise.resolve({ data: FEEDS })) {
	axios.get.mockImplementation((url) => {
		if (url === VISIBILITY_URL) {
			return Promise.resolve({
				data: { state: 'draft', canPublish: true, canUpdate: true },
			})
		}
		if (url === FEEDS_URL) {
			return feeds()
		}
		return Promise.resolve({ data: { results: [] } })
	})
	const wrapper = mount(PublicationVisibilityWidget, {
		props: { objectId: 'pub-1', register: 'reg-1', schema: 'pubs' },
		global: {
			mocks: { t: T },
			provide: { cnObjectContext: { objectId: 'pub-1', object } },
			stubs: {
				WithdrawPublicationDialog: true,
				RepublishDocumentDialog: true,
			},
		},
	})
	await flushPromises()
	return wrapper
}

beforeEach(() => {
	axios.get.mockReset()
	axios.post.mockReset()
})

describe('a harvested publication on its page', () => {
	it('names the feed and links to its card', async () => {
		const wrapper = await mountWidget({
			id: 'pub-1',
			derivedFrom: 'src-8',
			source: 'https://data.example.nl/dataset/1',
		})

		const line = wrapper.find('[data-testid="publication-harvested-from"]')
		expect(line.text()).toBe('Harvested from Buurgemeente')
		const link = wrapper.find('[data-testid="publication-harvested-from-link"]')
		expect(link.attributes('href')).toBe(
			'/index.php/settings/admin/opencatalogi#harvest',
		)
		expect(link.text()).toBe('Buurgemeente')
	})

	it('says only that it was harvested when the feeds cannot be listed', async () => {
		const wrapper = await mountWidget(
			{ id: 'pub-1', derivedFrom: 'src-8' },
			() => Promise.reject(new Error('403')),
		)

		expect(
			wrapper.find('[data-testid="publication-harvested-from"]').text(),
		).toBe('Harvested from a harvest feed')
		expect(
			wrapper.find('[data-testid="publication-harvested-from-link"]').exists(),
		).toBe(false)
	})

	it('says only that it was harvested when no feed has that source any more', async () => {
		const wrapper = await mountWidget({ id: 'pub-1', derivedFrom: 'src-gone' })

		expect(
			wrapper
				.find('[data-testid="publication-harvested-from-unknown"]')
				.exists(),
		).toBe(true)
	})

	it('shows no line and reads no feeds for a publication nobody harvested', async () => {
		const wrapper = await mountWidget({ id: 'pub-1', derivedFrom: null })

		expect(
			wrapper.find('[data-testid="publication-harvested-from"]').exists(),
		).toBe(false)
		expect(axios.get.mock.calls.map(([url]) => url)).not.toContain(FEEDS_URL)
	})
})

describe('the Harvested from line on its own', () => {
	it('follows the object when the page loads another publication', async () => {
		axios.get.mockResolvedValue({ data: FEEDS })
		const wrapper = mount(HarvestedFromLine, {
			props: { object: null },
			global: { mocks: { t: T } },
		})
		await flushPromises()
		expect(wrapper.find('p').exists()).toBe(false)

		await wrapper.setProps({ object: { derivedFrom: ' src-7 ' } })
		await flushPromises()
		expect(wrapper.text()).toBe('Harvested from Open data Zuiddrecht')

		await wrapper.setProps({ object: { derivedFrom: 'src-8' } })
		await flushPromises()
		expect(wrapper.text()).toBe('Harvested from Buurgemeente')
	})
})
