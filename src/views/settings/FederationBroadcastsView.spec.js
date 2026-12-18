/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The federation settings show where the latest broadcast to each peer stands,
 * from `GET /api/federation/broadcasts`; a dead letter is set apart with its
 * last error, a delivered line shows when it was delivered (FED-OR-002).
 *
 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/tasks.md#task-7-vue-admin-panel--federation-broadcast-status-surface
 */

import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import FederationBroadcastsView, {
	shortMoment,
} from './FederationBroadcastsView.vue'

jest.mock('@nextcloud/axios', () => ({
	__esModule: true,
	default: { get: jest.fn() },
}))
jest.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))

/**
 * The translation the page's global `t` gives, with its placeholders filled.
 *
 * @param {string} app The app id.
 * @param {string} text The source string.
 * @param {object} [vars] The placeholder values.
 * @return {string} The string.
 */
function t(app, text, vars) {
	return text.replace(/\{(\w+)\}/g, (match, key) =>
		vars && key in vars ? vars[key] : match,
	)
}

const DEAD = {
	url: 'https://down.example.nl/index.php/apps/opencatalogi/api/directory',
	status: 'dead-letter',
	attempts: 3,
	nextRetryAt: null,
	lastError: 'Connection refused',
	statusCode: null,
	at: '2026-11-29T03:10:00+00:00',
}

const DELIVERED = {
	url: 'https://up.example.nl/index.php/apps/opencatalogi/api/directory',
	status: 'delivered',
	attempts: 1,
	nextRetryAt: null,
	lastError: null,
	statusCode: 200,
	at: '2026-11-29T04:00:00+00:00',
}

const RETRYING = {
	url: 'https://slow.example.nl/index.php/apps/opencatalogi/api/directory',
	status: 'retrying',
	attempts: 2,
	nextRetryAt: '2026-11-29T04:05:00+00:00',
	lastError: 'HTTP 503',
	statusCode: 503,
	at: '2026-11-29T04:01:00+00:00',
}

/**
 * Mount the panel and let its read settle.
 *
 * @return {Promise<object>} The wrapper.
 */
async function mountPanel() {
	const wrapper = mount(FederationBroadcastsView, { global: { mocks: { t } } })
	await flushPromises()
	return wrapper
}

beforeEach(() => {
	axios.get.mockReset()
})

describe('FederationBroadcastsView', () => {
	it('reads the broadcast lines from the federation endpoint', async () => {
		axios.get.mockResolvedValue({
			data: { delegated: true, results: [DEAD, DELIVERED] },
		})
		const wrapper = await mountPanel()

		expect(axios.get).toHaveBeenCalledWith(
			'/apps/opencatalogi/api/federation/broadcasts',
		)
		const rows = wrapper.findAll('[data-testid="federation-broadcast-row"]')
		expect(rows).toHaveLength(2)
		expect(rows[0].text()).toContain(DEAD.url)
		expect(rows[1].text()).toContain(DELIVERED.url)
	})

	it('sets a dead letter apart and shows its last error', async () => {
		axios.get.mockResolvedValue({
			data: { delegated: true, results: [DEAD, DELIVERED] },
		})
		const wrapper = await mountPanel()

		const [dead, delivered] = wrapper.findAll(
			'[data-testid="federation-broadcast-row"]',
		)
		expect(dead.classes()).toContain('federation-broadcasts__row--dead-letter')
		expect(dead.text()).toContain('Dead letter: gave up on 2026-11-29 03:10')
		expect(dead.find('[data-testid="federation-broadcast-error"]').text()).toBe(
			'Connection refused',
		)
		expect(delivered.classes()).not.toContain(
			'federation-broadcasts__row--dead-letter',
		)
	})

	it('shows when a delivered line was delivered', async () => {
		axios.get.mockResolvedValue({
			data: { delegated: true, results: [DELIVERED] },
		})
		const wrapper = await mountPanel()

		const row = wrapper.find('[data-testid="federation-broadcast-row"]')
		expect(row.text()).toContain('Delivered on 2026-11-29 04:00')
		expect(row.find('[data-testid="federation-broadcast-error"]').text()).toBe(
			'',
		)
	})

	it('shows when a retrying line is tried next', async () => {
		axios.get.mockResolvedValue({
			data: { delegated: true, results: [RETRYING] },
		})
		const wrapper = await mountPanel()

		expect(
			wrapper.find('[data-testid="federation-broadcast-row"]').text(),
		).toContain('Retrying, next attempt on 2026-11-29 04:05')
	})

	it('says broadcasts go out directly when OpenRegister cannot deliver per peer', async () => {
		axios.get.mockResolvedValue({ data: { delegated: false, results: [] } })
		const wrapper = await mountPanel()

		expect(
			wrapper.find('[data-testid="federation-broadcasts-direct"]').exists(),
		).toBe(true)
		expect(
			wrapper.findAll('[data-testid="federation-broadcast-row"]'),
		).toHaveLength(0)
	})

	it('says so when no broadcast was sent yet', async () => {
		axios.get.mockResolvedValue({ data: { delegated: true, results: [] } })
		const wrapper = await mountPanel()

		expect(
			wrapper.find('[data-testid="federation-broadcasts-empty"]').text(),
		).toBe('No broadcast has been sent yet.')
	})

	it('shows an error when the lines cannot be read, and reads again on Refresh', async () => {
		axios.get
			.mockRejectedValueOnce(new Error('403'))
			.mockResolvedValue({ data: { delegated: true, results: [DELIVERED] } })
		const wrapper = await mountPanel()

		expect(
			wrapper.find('[data-testid="federation-broadcasts-error"]').text(),
		).toBe('The broadcast status could not be loaded.')

		await wrapper
			.find('[data-testid="federation-broadcasts-refresh"]')
			.trigger('click')
		await flushPromises()

		expect(axios.get).toHaveBeenCalledTimes(2)
		expect(
			wrapper.find('[data-testid="federation-broadcasts-error"]').exists(),
		).toBe(false)
		expect(
			wrapper.findAll('[data-testid="federation-broadcast-row"]'),
		).toHaveLength(1)
	})

	it('writes a moment to the minute, and a dash without one', () => {
		expect(shortMoment('2026-11-29T04:00:59+00:00')).toBe('2026-11-29 04:00')
		expect(shortMoment(null)).toBe('-')
	})
})
