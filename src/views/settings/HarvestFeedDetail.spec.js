/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The harvest feed page as rendered (HarvestFeedDetailTest): the header,
 * the last and next run, the records counted per status, the error trend
 * with its numbers as text, the runs table with a run's errors in a dialog,
 * paging, and Run now posting to OpenRegister's source sync and to nothing
 * else. Only HTTP, the route and the Nextcloud globals are mocked.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import HarvestFeedDetail from './HarvestFeedDetail.vue'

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
	const slotted = (tag) => ({
		inheritAttrs: false,
		props: ['type', 'variant', 'disabled', 'name'],
		emits: ['click', 'closing'],
		render() {
			return render(
				tag,
				{
					disabled: this.disabled,
					'data-testid': this.$attrs['data-testid'],
					'data-name': this.name,
					onClick: () => this.$emit('click'),
				},
				this.$slots.default?.(),
			)
		},
	})
	return {
		NcButton: slotted('button'),
		NcNoteCard: slotted('div'),
		NcLoadingIcon: slotted('span'),
		CnDialog: slotted('section'),
	}
})

function t(app, text, vars = {}) {
	return text.replace(/\{(\w+)\}/g, (m, key) => String(vars[key]))
}

/**
 * The Nextcloud plural global: the singular for one, else the plural.
 *
 * @param {string} app The app id.
 * @param {string} singular The singular form.
 * @param {string} plural The plural form.
 * @param {number} count The count.
 * @param {object} vars The placeholders.
 * @return {string}
 */
function n(app, singular, plural, count, vars = {}) {
	return t(app, count === 1 ? singular : plural, vars)
}

const status = {
	feed: {
		id: 7,
		uuid: 'src-7',
		title: 'Open data Zuiddrecht',
		type: 'opencatalogi.dcat-jsonld',
		config: { sourceUrl: 'https://data.example.nl/catalog.jsonld' },
		syncEnabled: true,
	},
	flow: { id: 'flow-7', enabled: true, cron: '15 3 * * *', retentionDays: 30 },
	nextRun: '2026-11-29T03:15:00+00:00',
	latestRun: {
		id: 'run-2',
		status: 'completed',
		updated: '2026-11-28T03:15:09+00:00',
		summary: { gathered: 3 },
	},
}

/**
 * A flow run as OpenRegister lists it.
 *
 * @param {string} uuid The run.
 * @param {object} summary Its harvest summary.
 * @return {object} The run.
 */
function run(uuid, summary) {
	return {
		uuid,
		status: 'completed',
		created: '2026-11-28T03:15:00+00:00',
		updated: '2026-11-28T03:15:09+00:00',
		items: [summary],
	}
}

const runs = [
	run('run-2', {
		status: 'partial',
		created: 2,
		errors: 1,
		errorList: [
			{
				externalId: 'https://data.example.nl/dataset/untitled',
				message: 'dct:title: Less than 1 values',
			},
		],
	}),
	run('run-1', { status: 'success', created: 3, errors: 0 }),
]

/**
 * Answer the page's reads.
 *
 * @param {object} answers Overrides per url.
 * @return {void}
 */
function answer(answers = {}) {
	axios.get.mockImplementation((url) => {
		if (url in answers) {
			return answers[url]()
		}
		if (url === '/apps/opencatalogi/api/harvest/feeds/7/status') {
			return Promise.resolve({ data: status })
		}
		if (url === '/apps/openregister/api/sources/7/sync-records') {
			return Promise.resolve({
				data: {
					results: [
						{ status: 'imported' },
						{ status: 'imported' },
						{ status: 'conflict' },
						{ status: 'imported', tombstoned: true },
					],
				},
			})
		}
		if (url === '/apps/openregister/api/flow-runs') {
			return Promise.resolve({ data: { results: runs, limit: 20, offset: 0 } })
		}
		return Promise.reject(new Error('unexpected ' + url))
	})
}

/**
 * Mount the page for source 7.
 *
 * @return {Promise<object>} The wrapper.
 */
async function mountPage() {
	const wrapper = mount(HarvestFeedDetail, {
		global: { mocks: { t, n, $route: { params: { sourceId: '7' } } } },
	})
	await flushPromises()
	return wrapper
}

beforeEach(() => {
	axios.get.mockReset()
	axios.post.mockReset()
	axios.put.mockReset()
})

describe('HarvestFeedDetail', () => {
	it('shows the header, the last and next run and the records per status', async () => {
		answer()
		const wrapper = await mountPage()

		expect(wrapper.find('h2').text()).toBe('Open data Zuiddrecht')
		expect(wrapper.text()).toContain('https://data.example.nl/catalog.jsonld')
		expect(
			wrapper.find('[data-testid="harvest-feed-detail-last-run"]').text(),
		).toContain('Datasets found: 3.')
		expect(
			wrapper.find('[data-testid="harvest-feed-detail-next-run"]').text(),
		).toMatch(/^Next run: /)
		const records = wrapper
			.find('[data-testid="harvest-feed-detail-records"]')
			.findAll('li')
			.map((li) => li.text())
		expect(records).toEqual(['conflict: 1', 'imported: 3', 'Tombstoned: 1'])
	})

	it('reads the feed a mounting detail page names, before the route', async () => {
		answer()
		const wrapper = mount(HarvestFeedDetail, {
			props: { objectId: 7 },
			global: { mocks: { t, n, $route: { params: { sourceId: '99' } } } },
		})
		await flushPromises()

		expect(axios.get).toHaveBeenCalledWith(
			'/apps/opencatalogi/api/harvest/feeds/7/status',
		)
		expect(wrapper.find('h2').text()).toBe('Open data Zuiddrecht')
	})

	it("lists the runs from the flow, with the errors trend as text, and opens a run's errors", async () => {
		answer()
		const wrapper = await mountPage()

		expect(axios.get).toHaveBeenCalledWith('/apps/openregister/api/flow-runs', {
			params: { flowId: 'flow-7', limit: 20, offset: 0 },
		})
		const rows = wrapper.findAll('tbody tr')
		expect(rows).toHaveLength(2)
		expect(rows[0].text()).toContain('partial')
		expect(rows[0].text()).toContain('9 s')
		const trend = wrapper
			.find('[data-testid="harvest-feed-detail-trend"]')
			.findAll('li')
			.map((li) => li.text())
		expect(trend).toHaveLength(2)
		expect(trend[0]).toMatch(/: 0 errors$/)
		expect(trend[1]).toMatch(/: 1 error$/)

		await rows[0].trigger('click')
		const dialog = wrapper.find('[data-testid="harvest-feed-detail-run-dialog"]')
		expect(dialog.text()).toContain('Status: partial')
		expect(
			dialog.find('[data-testid="harvest-feed-detail-run-errors"]').text(),
		).toBe(
			'https://data.example.nl/dataset/untitled: dct:title: Less than 1 values',
		)

		await rows[1].trigger('keydown', { key: 'Enter' })
		expect(
			wrapper.find('[data-testid="harvest-feed-detail-run-dialog"]').text(),
		).toContain('This run reported no errors.')
	})

	it("posts Run now to OpenRegister's source sync and to nothing else, then reads the page again", async () => {
		answer()
		axios.post.mockResolvedValue({ data: { runId: 'run-3', flowId: 'flow-7' } })
		const wrapper = await mountPage()
		const reads = axios.get.mock.calls.length

		await wrapper
			.find('[data-testid="harvest-feed-detail-run"]')
			.trigger('click')
		await flushPromises()

		expect(axios.post).toHaveBeenCalledTimes(1)
		expect(axios.post).toHaveBeenCalledWith(
			'/apps/openregister/api/sources/7/sync',
		)
		expect(axios.put).not.toHaveBeenCalled()
		expect(axios.get.mock.calls.length).toBeGreaterThan(reads)
	})

	it('shows the already-running refusal of Run now', async () => {
		answer()
		axios.post.mockRejectedValue({
			response: {
				status: 409,
				data: { error: 'Sync failed', message: 'already-running' },
			},
		})
		const wrapper = await mountPage()

		await wrapper
			.find('[data-testid="harvest-feed-detail-run"]')
			.trigger('click')
		await flushPromises()

		expect(
			wrapper.find('[data-testid="harvest-feed-detail-refusal"]').text(),
		).toBe('This feed is already running. Wait for that run to end.')
	})

	it('switches the feed off through the feed route', async () => {
		answer()
		axios.put.mockResolvedValue({ data: {} })
		const wrapper = await mountPage()

		await wrapper
			.find('[data-testid="harvest-feed-detail-switch"]')
			.trigger('click')
		await flushPromises()

		expect(axios.put).toHaveBeenCalledWith(
			'/apps/opencatalogi/api/harvest/feeds/7',
			{ syncEnabled: false },
		)
	})

	it('pages to older runs and back', async () => {
		const twenty = Array.from({ length: 20 }, (_, i) =>
			run('run-' + i, { errors: i }),
		)
		answer({
			'/apps/openregister/api/flow-runs': () =>
				Promise.resolve({ data: { results: twenty } }),
		})
		const wrapper = await mountPage()

		expect(
			wrapper
				.find('[data-testid="harvest-feed-detail-newer"]')
				.attributes('disabled'),
		).toBeDefined()
		await wrapper
			.find('[data-testid="harvest-feed-detail-older"]')
			.trigger('click')
		await flushPromises()
		expect(axios.get).toHaveBeenLastCalledWith(
			'/apps/openregister/api/flow-runs',
			{ params: { flowId: 'flow-7', limit: 20, offset: 20 } },
		)
		expect(
			wrapper.find('[data-testid="harvest-feed-detail-trend"]').exists(),
		).toBe(false)

		await wrapper
			.find('[data-testid="harvest-feed-detail-newer"]')
			.trigger('click')
		await flushPromises()
		expect(axios.get).toHaveBeenLastCalledWith(
			'/apps/openregister/api/flow-runs',
			{ params: { flowId: 'flow-7', limit: 20, offset: 0 } },
		)
	})

	it('shows the refusal for a feed it cannot read, and no runs for a feed without a flow', async () => {
		answer({
			'/apps/opencatalogi/api/harvest/feeds/7/status': () =>
				Promise.reject({
					response: {
						status: 403,
						data: {
							error: 'Only an administrator manages harvest feeds.',
						},
					},
				}),
		})
		const refused = await mountPage()
		expect(
			refused.find('[data-testid="harvest-feed-detail-error"]').text(),
		).toBe('Only an administrator manages harvest feeds.')
		expect(axios.get.mock.calls.map(([url]) => url)).not.toContain(
			'/apps/openregister/api/flow-runs',
		)

		answer({
			'/apps/opencatalogi/api/harvest/feeds/7/status': () =>
				Promise.resolve({ data: { ...status, flow: null, nextRun: null } }),
		})
		const noFlow = await mountPage()
		expect(
			noFlow.find('[data-testid="harvest-feed-detail-no-runs"]').exists(),
		).toBe(true)
		expect(
			noFlow.find('[data-testid="harvest-feed-detail-next-run"]').text(),
		).toBe('Next run: not scheduled')
	})
})
