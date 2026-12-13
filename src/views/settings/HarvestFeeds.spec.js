/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Harvest feeds section as rendered: one card per feed with its source
 * and Never run or its last run with the count found, Run now through
 * OpenRegister's sync route with the `already-running` refusal shown, Switch
 * off and on through the feed route, the empty state, and New opening the
 * feed modal. Only HTTP and the Nextcloud globals are mocked; the
 * @nextcloud/vue components are stubbed to render their slots.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import HarvestFeeds from './HarvestFeeds.vue'
import { feedLastRunLabel, runRefusal } from '../../services/harvestFeedLabels.js'

jest.mock('@nextcloud/axios', () => ({
	__esModule: true,
	default: { get: jest.fn(), post: jest.fn(), put: jest.fn() },
}))
jest.mock('@nextcloud/router', () => ({
	generateUrl: (path, vars = {}) =>
		path.replace(/\{(\w+)\}/g, (m, key) => vars[key]),
}))
jest.mock('@nextcloud/l10n', () => ({
	translate: (app, text, vars = {}) =>
		text.replace(/\{(\w+)\}/g, (m, key) => String(vars[key])),
}))
jest.mock('@nextcloud/vue', () => {
	const { h: render } = require('vue')
	const slotted = (tag, cls) => ({
		inheritAttrs: false,
		props: ['type', 'variant', 'disabled'],
		emits: ['click'],
		render() {
			return render(
				tag,
				{
					class: cls,
					'data-type': this.type,
					disabled: this.disabled,
					'data-testid': this.$attrs['data-testid'],
					onClick: () => this.$emit('click'),
				},
				this.$slots.default?.(),
			)
		},
	})
	return {
		NcButton: slotted('button', 'nc-button'),
		NcNoteCard: slotted('div', 'nc-note-card'),
		NcLoadingIcon: slotted('span', 'nc-loading'),
	}
})

function t(app, text, vars = {}) {
	return text.replace(/\{(\w+)\}/g, (m, key) => String(vars[key]))
}
const options = {
	global: {
		mocks: { t },
		stubs: {
			HarvestFeedModal: {
				name: 'HarvestFeedModal',
				props: ['feed'],
				template: '<div data-testid="feed-modal-stub" />',
			},
		},
	},
}

const neverRun = {
	id: 7,
	title: 'Open data Zuiddrecht',
	config: {
		sourceUrl: 'https://data.example.nl/catalog.jsonld',
		targetCatalog: 'c-1',
	},
	syncEnabled: true,
	lastSyncDate: null,
}
const ran = {
	id: 8,
	title: 'Buurgemeente',
	config: { sourceSlug: 'buur-dcat', targetCatalog: 'c-1' },
	syncEnabled: false,
	lastSyncDate: '2026-11-28T03:15:09+00:00',
	lastSyncStatus: 'success',
}

/**
 * Answer the feed list and each feed's status.
 *
 * @param {Array<object>} feeds The feeds.
 * @param {object} statuses The status per feed id.
 * @return {void}
 */
function answer(feeds, statuses = {}) {
	axios.get.mockImplementation((url) => {
		const status = url.match(/feeds\/(\d+)\/status$/)
		if (status) {
			return Promise.resolve({
				data: statuses[status[1]] ?? { latestRun: null },
			})
		}
		return Promise.resolve({ data: { results: feeds } })
	})
}

beforeEach(() => {
	axios.get.mockReset()
	axios.post.mockReset()
	axios.put.mockReset()
})

describe('HarvestFeeds rendered', () => {
	it('shows one card per feed with its source and Never run or its last run', async () => {
		answer([neverRun, ran], {
			8: {
				latestRun: {
					id: 'r',
					status: 'completed',
					updated: '2026-11-28T03:15:09+00:00',
					summary: { gathered: 3, created: 3 },
				},
			},
		})
		const wrapper = mount(HarvestFeeds, options)
		await flushPromises()

		const cards = wrapper.findAll('li')
		expect(cards).toHaveLength(2)
		expect(cards[0].find('h3').text()).toBe('Open data Zuiddrecht')
		expect(cards[0].find('h3 a').attributes('href')).toBe(
			'/apps/opencatalogi/settings/harvest/7',
		)
		expect(cards[0].text()).toContain('https://data.example.nl/catalog.jsonld')
		expect(wrapper.find('[data-testid="harvest-feed-last-run-7"]').text()).toBe(
			'Never run',
		)
		expect(cards[1].text()).toContain('buur-dcat')
		const line = wrapper.find('[data-testid="harvest-feed-last-run-8"]').text()
		expect(line).toContain('Last run')
		expect(line).toContain('Datasets found: 3.')
		expect(wrapper.find('[data-testid="harvest-feed-switch-7"]').text()).toBe(
			'Switch off',
		)
		expect(wrapper.find('[data-testid="harvest-feed-switch-8"]').text()).toBe(
			'Switch on',
		)
		expect(axios.get).toHaveBeenCalledWith(
			'/apps/opencatalogi/api/harvest/feeds/8/status',
		)
	})

	it('shows the empty state and opens the modal on New', async () => {
		answer([])
		const wrapper = mount(HarvestFeeds, options)
		await flushPromises()

		expect(wrapper.find('[data-testid="harvest-feeds-empty"]').exists()).toBe(
			true,
		)
		expect(wrapper.find('[data-testid="feed-modal-stub"]').exists()).toBe(false)
		await wrapper.find('[data-testid="harvest-feeds-new"]').trigger('click')
		const modal = wrapper.findComponent({ name: 'HarvestFeedModal' })
		expect(modal.exists()).toBe(true)
		expect(modal.props('feed')).toBeNull()
	})

	it('starts a run through OpenRegister and shows the already-running refusal', async () => {
		answer([neverRun])
		axios.post.mockRejectedValueOnce({
			response: {
				status: 409,
				data: { error: 'Sync failed', message: 'already-running' },
			},
		})
		const wrapper = mount(HarvestFeeds, options)
		await flushPromises()

		await wrapper.find('[data-testid="harvest-feed-run-7"]').trigger('click')
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(
			'/apps/openregister/api/sources/7/sync',
		)
		expect(wrapper.find('[data-testid="harvest-feed-refusal-7"]').text()).toBe(
			'This feed is already running. Wait for that run to end.',
		)
	})

	it('switches a feed off and on through the feed route', async () => {
		answer([neverRun, ran])
		axios.put.mockResolvedValue({ data: {} })
		const wrapper = mount(HarvestFeeds, options)
		await flushPromises()

		await wrapper.find('[data-testid="harvest-feed-switch-7"]').trigger('click')
		await flushPromises()
		expect(axios.put).toHaveBeenCalledWith(
			'/apps/opencatalogi/api/harvest/feeds/7',
			{ syncEnabled: false },
		)

		await wrapper.find('[data-testid="harvest-feed-switch-8"]').trigger('click')
		await flushPromises()
		expect(axios.put).toHaveBeenCalledWith(
			'/apps/opencatalogi/api/harvest/feeds/8',
			{ syncEnabled: true },
		)
	})

	it('opens the modal on a feed to edit it, and reloads after a save', async () => {
		answer([neverRun])
		const wrapper = mount(HarvestFeeds, options)
		await flushPromises()

		await wrapper.find('[data-testid="harvest-feed-edit-7"]').trigger('click')
		const modal = wrapper.findComponent({ name: 'HarvestFeedModal' })
		expect(modal.props('feed')).toEqual(neverRun)

		const reads = axios.get.mock.calls.length
		modal.vm.$emit('saved', {})
		await flushPromises()
		expect(wrapper.findComponent({ name: 'HarvestFeedModal' }).exists()).toBe(
			false,
		)
		expect(axios.get.mock.calls.length).toBeGreaterThan(reads)
	})

	it('shows the refusal when the feeds cannot be read', async () => {
		axios.get.mockRejectedValue({
			response: {
				status: 403,
				data: { error: 'Only an administrator manages harvest feeds.' },
			},
		})
		const wrapper = mount(HarvestFeeds, options)
		await flushPromises()

		expect(wrapper.find('[data-testid="harvest-feeds-error"]').text()).toBe(
			'Only an administrator manages harvest feeds.',
		)
	})
})

describe('harvest feed labels', () => {
	it('reads a run skipped because another held the lock', () => {
		const line = feedLastRunLabel(
			{},
			{
				status: 'stopped',
				error: 'already-running',
				updated: '2026-11-28T03:15:09+00:00',
				summary: null,
			},
		)
		expect(line).toContain(
			'skipped, because another run of this feed was still going',
		)
	})

	it('falls back to the source fields and counts the summary counters', () => {
		expect(
			feedLastRunLabel(
				{
					lastSyncDate: '2026-11-28T03:15:09+00:00',
					lastSyncStatus: 'failed',
				},
				null,
			),
		).toMatch(/^Last run .*: failed\.$/)
		expect(
			feedLastRunLabel(
				{},
				{
					status: 'completed',
					created: '2026-11-28T03:15:00+00:00',
					summary: { created: 1, updated: 0, errors: 0 },
				},
			),
		).toContain('Datasets found: 1.')
		expect(feedLastRunLabel({}, { status: 'running', summary: null })).toContain(
			'at an unknown time: still running.',
		)
	})

	it('words a refused run', () => {
		expect(runRefusal({ message: 'already-running' })).toBe(
			'This feed is already running. Wait for that run to end.',
		)
		expect(runRefusal({ error: 'Not Found' })).toBe('Not Found')
		expect(runRefusal(undefined)).toBe(
			'The run could not be started. Try again.',
		)
	})
})
