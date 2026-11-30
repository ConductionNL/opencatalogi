/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The harvest review page as rendered (board OcOogstBeoordelen): one row per
 * conflict record OpenRegister returns, the empty state, the selection bar
 * only with a selection, and a bulk action that removes what settled and
 * lists what failed with its reason. Only HTTP and the Nextcloud globals are
 * mocked; the @nextcloud/vue components are stubbed to render their slots.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.1
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.3
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import HarvestReview from './HarvestReview.vue'

jest.mock('@nextcloud/axios', () => ({
	__esModule: true,
	default: { get: jest.fn(), post: jest.fn() },
}))
jest.mock('@nextcloud/router', () => ({
	generateUrl: (path, vars = {}) =>
		path.replace(/\{(\w+)\}/g, (m, key) => vars[key]),
}))
jest.mock('@nextcloud/vue', () => {
	const { h: render } = require('vue')
	const slotted = (tag, cls) => ({
		inheritAttrs: false,
		props: ['type', 'variant', 'disabled', 'name'],
		emits: ['click'],
		render() {
			return render(
				tag,
				{
					class: cls,
					disabled: this.disabled,
					'data-testid': this.$attrs['data-testid'],
					onClick: () => this.$emit('click'),
				},
				[this.name ?? '', this.$slots.default?.()],
			)
		},
	})
	return {
		NcButton: slotted('button', 'nc-button'),
		NcEmptyContent: slotted('div', 'nc-empty'),
		NcLoadingIcon: slotted('span', 'nc-loading'),
		NcNoteCard: slotted('div', 'nc-note-card'),
	}
})

/**
 * The translate stub.
 *
 * @param {string} app The app.
 * @param {string} text The text.
 * @param {object} vars The placeholders.
 * @return {string} The text with its placeholders filled.
 */
function t(app, text, vars = {}) {
	return text.replace(/\{(\w+)\}/g, (m, key) => String(vars[key]))
}

const options = {
	global: {
		mocks: { t },
		stubs: {
			'router-link': { props: ['to'], template: '<a><slot /></a>' },
			HarvestConflictModal: {
				name: 'HarvestConflictModal',
				props: ['row'],
				template: '<div data-testid="modal-stub" />',
			},
		},
	},
}

const feed = {
	id: 7,
	title: 'Regio open data',
	application: 'opencatalogi',
	targetRegister: '3',
	targetSchema: '9',
	config: { targetCatalog: 'c1' },
}
function record(id) {
	return {
		id,
		externalId: 'ext-' + id,
		status: 'conflict',
		objectUuid: 'u' + id,
		conflictReason: 'local-edited',
		updated: '2026-11-28T09:12:00Z',
		mappedData: { title: 'Harvested ' + id },
	}
}

/**
 * Answer the sources, the conflicts, the catalogues and the local objects.
 *
 * @param {Array<object>} conflicts The conflict records of the one feed.
 * @return {void}
 */
function answer(conflicts) {
	axios.get.mockImplementation((url) => {
		if (url.endsWith('/sync-records')) {
			return Promise.resolve({ data: { results: conflicts } })
		}
		if (url.endsWith('/api/sources')) {
			return Promise.resolve({ data: { results: [feed] } })
		}
		if (url.endsWith('/api/catalogi')) {
			return Promise.resolve({
				data: { results: [{ id: 'c1', slug: 'woo' }] },
			})
		}
		const object = url.match(/objects\/3\/9\/(u\d+)$/)
		return Promise.resolve({ data: { title: 'Local ' + object[1] } })
	})
}

afterEach(() => {
	jest.clearAllMocks()
})

describe('HarvestReview', () => {
	it('lists exactly the conflict records the route returns', async () => {
		answer([record(1), record(2)])
		const wrapper = mount(HarvestReview, options)
		await flushPromises()
		const rows = wrapper.findAll('tbody tr')
		expect(rows).toHaveLength(2)
		expect(rows[0].text()).toContain('Local u1')
		expect(rows[0].text()).toContain('Dataset: Harvested 1')
		expect(rows[0].text()).toContain('Someone edited the publication here')
		expect(wrapper.find('[data-testid="harvest-review-empty"]').exists()).toBe(
			false,
		)
		expect(axios.get).toHaveBeenCalledWith(
			'/apps/openregister/api/sources/7/sync-records',
			{ params: { status: 'conflict' } },
		)
	})

	it('says nothing waits for a decision when there is no conflict', async () => {
		answer([])
		const wrapper = mount(HarvestReview, options)
		await flushPromises()
		expect(wrapper.find('[data-testid="harvest-review-empty"]').text()).toBe(
			'Nothing waits for a decision.',
		)
		expect(wrapper.find('table').exists()).toBe(false)
	})

	it('shows the bulk actions only for a selection, then drops what settled and lists what failed', async () => {
		answer([record(1), record(2)])
		const wrapper = mount(HarvestReview, options)
		await flushPromises()
		expect(
			wrapper.find('[data-testid="harvest-review-selection"]').exists(),
		).toBe(false)

		const boxes = wrapper.findAll('tbody input[type="checkbox"]')
		await boxes[0].setValue(true)
		await boxes[1].setValue(true)
		expect(
			wrapper.find('[data-testid="harvest-review-selection"]').text(),
		).toContain('Selected: 2')

		axios.post.mockResolvedValue({
			data: {
				results: [
					{ recordId: 1, status: 200 },
					{ recordId: 2, status: 403, error: 'Not allowed' },
				],
			},
		})
		await wrapper
			.find('[data-testid="harvest-review-bulk-keep-local"]')
			.trigger('click')
		await flushPromises()

		expect(axios.post).toHaveBeenCalledWith(
			'/apps/openregister/api/sources/7/sync-records/resolve',
			{
				resolutions: [
					{ recordId: 1, action: 'keep-local' },
					{ recordId: 2, action: 'keep-local' },
				],
			},
		)
		const rows = wrapper.findAll('tbody tr')
		expect(rows).toHaveLength(1)
		expect(rows[0].text()).toContain('Local u2')
		expect(
			wrapper.find('[data-testid="harvest-review-failed"]').text(),
		).toContain('Local u2: Not allowed')
	})

	it('opens the decision modal for a row', async () => {
		answer([record(1)])
		const wrapper = mount(HarvestReview, options)
		await flushPromises()
		await wrapper
			.find('[data-testid="harvest-review-decide-7:1"]')
			.trigger('click')
		expect(
			wrapper.findComponent({ name: 'HarvestConflictModal' }).props('row').key,
		).toBe('7:1')
	})
})
