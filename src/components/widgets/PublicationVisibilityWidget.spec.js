/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for `PublicationVisibilityWidget.vue`: what it reads when the
 * publication id is known, which buttons each state shows, what Publish sends,
 * and how each refusal the server can give is put into words.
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
const FILES_URL = '/apps/openregister/api/objects/reg-1/pubs/pub-1/files'

/**
 * Answer the two reads the widget makes.
 *
 * @param {object} answers The visibility and files outcomes.
 * @return {void}
 */
function answerReads({ visibility, files }) {
	axios.get.mockImplementation((url) => {
		if (url === VISIBILITY_URL) {
			return visibility
		}
		if (url === FILES_URL) {
			return files
		}
		return Promise.reject(new Error('unexpected ' + url))
	})
}

/**
 * Mount the widget for publication pub-1 and let its reads settle.
 *
 * @param {object} [props] Extra props.
 * @return {Promise<object>} The wrapper.
 */
async function mountWidget(props = {}) {
	const wrapper = mount(PublicationVisibilityWidget, {
		props: { objectId: 'pub-1', register: 'reg-1', schema: 'pubs', ...props },
		global: {
			mocks: { t: T },
			stubs: { WithdrawPublicationDialog: true },
		},
	})
	await flushPromises()
	return wrapper
}

/**
 * The data-testids of the buttons shown.
 *
 * @param {object} wrapper The widget.
 * @return {Array<string>} The test ids.
 */
function buttons(wrapper) {
	return [
		'publication-publish-now',
		'publication-publish-again',
		'publication-withdraw',
	].filter((id) => wrapper.find(`[data-testid="${id}"]`).exists())
}

beforeEach(() => {
	axios.get.mockReset()
	axios.post.mockReset()
})

describe('PublicationVisibilityWidget loading', () => {
	it('reads nothing while no publication id is known', async () => {
		await mountWidget({ objectId: '' })
		expect(axios.get).not.toHaveBeenCalled()
	})

	it('reads the state and the documents of the publication', async () => {
		answerReads({
			visibility: Promise.resolve({ data: { state: 'public' } }),
			files: Promise.resolve({
				data: {
					results: [
						{ id: 5, title: 'Besluit' },
						{ id: 6, name: 'bijlage.pdf' },
						{ id: 7 },
					],
				},
			}),
		})
		const wrapper = await mountWidget()

		expect(axios.get.mock.calls.map((call) => call[0])).toEqual([
			VISIBILITY_URL,
			FILES_URL,
		])
		expect(wrapper.vm.state).toBe('public')
		expect(wrapper.vm.documents).toEqual([
			{ id: 5, label: 'Besluit' },
			{ id: 6, label: 'bijlage.pdf' },
			{ id: 7, label: '7' },
		])
		expect(
			wrapper.find('[data-testid="publication-visibility-state"]').text(),
		).toBe('Public.')
	})

	it('shows no state and no documents when both reads fail', async () => {
		answerReads({
			visibility: Promise.reject(new Error('down')),
			files: Promise.reject(new Error('down')),
		})
		const wrapper = await mountWidget()

		expect(wrapper.vm.state).toBe('')
		expect(wrapper.vm.documents).toEqual([])
		expect(wrapper.vm.stateLabel).toBe('')
		expect(buttons(wrapper)).toEqual([])
	})

	it('treats a visibility answer without a state as unknown', async () => {
		answerReads({
			visibility: Promise.resolve({ data: {} }),
			files: Promise.resolve({ data: [] }),
		})
		const wrapper = await mountWidget()
		expect(wrapper.vm.state).toBe('')
	})
})

describe('PublicationVisibilityWidget states', () => {
	const CASES = {
		draft: ['Not published yet.', ['publication-publish-now']],
		scheduled: [
			'Scheduled: it becomes public on its publication date.',
			['publication-withdraw'],
		],
		public: ['Public.', ['publication-withdraw']],
		withdrawn: [
			'Withdrawn: readers of the public site no longer see it.',
			['publication-publish-again'],
		],
		archived: ['Archived: kept for retention, never shown publicly again.', []],
		bogus: ['', []],
	}

	for (const [state, [label, shown]] of Object.entries(CASES)) {
		it(`labels "${state}" and shows only its buttons`, async () => {
			answerReads({
				visibility: Promise.resolve({ data: { state, canPublish: true } }),
				files: Promise.resolve({ data: [] }),
			})
			const wrapper = await mountWidget()

			expect(wrapper.vm.stateLabel).toBe(label)
			expect(buttons(wrapper)).toEqual(shown)
		})
	}

	it('opens the withdraw dialog and clears the previous message', async () => {
		answerReads({
			visibility: Promise.resolve({ data: { state: 'public' } }),
			files: Promise.resolve({ data: [] }),
		})
		const wrapper = await mountWidget()
		wrapper.vm.message = 'old'

		wrapper.vm.openWithdraw()

		expect(wrapper.vm.dialogOpen).toBe(true)
		expect(wrapper.vm.message).toBe('')
	})
})

describe('PublicationVisibilityWidget audience', () => {
	it('shows a publication for everyone as Everyone, without the sign-in link line', async () => {
		answerReads({
			visibility: Promise.resolve({
				data: { state: 'public', audience: 'public' },
			}),
			files: Promise.resolve({ data: [] }),
		})
		const wrapper = await mountWidget()

		expect(wrapper.vm.audienceLabel).toBe('Everyone')
		expect(
			wrapper.find('[data-testid="publication-visibility-audience"]').text(),
		).toContain('Everyone')
		expect(
			wrapper
				.find('[data-testid="publication-visibility-audience-link"]')
				.exists(),
		).toBe(false)
	})

	it('shows a sign-in publication with its level and the link line', async () => {
		answerReads({
			visibility: Promise.resolve({
				data: {
					state: 'scheduled',
					audience: 'signedIn',
					minimumAssurance: 'substantial',
				},
			}),
			files: Promise.resolve({ data: [] }),
		})
		const wrapper = await mountWidget()

		expect(wrapper.vm.audienceLabel).toBe(
			'Readers who log in with DigiD or eHerkenning, level Substantial',
		)
		expect(
			wrapper
				.find('[data-testid="publication-visibility-audience-link"]')
				.text(),
		).toBe('The link works for readers who log in')
	})

	it('names the level High, and falls back to Everyone when the read fails', async () => {
		answerReads({
			visibility: Promise.resolve({
				data: {
					state: 'public',
					audience: 'signedIn',
					minimumAssurance: 'high',
				},
			}),
			files: Promise.resolve({ data: [] }),
		})
		const wrapper = await mountWidget()
		expect(wrapper.vm.audienceLabel).toBe(
			'Readers who log in with DigiD or eHerkenning, level High',
		)

		answerReads({
			visibility: Promise.reject(new Error('down')),
			files: Promise.resolve({ data: [] }),
		})
		await wrapper.vm.load()
		expect(wrapper.vm.audienceLabel).toBe('Everyone')
	})
})

describe('PublicationVisibilityWidget.publish', () => {
	beforeEach(() => {
		answerReads({
			visibility: Promise.resolve({ data: { state: 'draft' } }),
			files: Promise.resolve({ data: [] }),
		})
	})

	it('posts to the publish endpoint, is busy meanwhile and then shows the publication as public', async () => {
		axios.post.mockResolvedValue({ data: {} })
		const wrapper = await mountWidget()
		wrapper.vm.message = 'old'

		const pending = wrapper.vm.publish()
		expect(wrapper.vm.busy).toBe(true)
		expect(wrapper.vm.message).toBe('')
		await pending

		expect(axios.post).toHaveBeenCalledWith(
			'/apps/opencatalogi/api/publications/pub-1/publish',
		)
		expect(wrapper.vm.busy).toBe(false)
		expect(wrapper.vm.state).toBe('public')
		expect(wrapper.vm.messageType).toBe('success')
		expect(wrapper.vm.message).toBe('The publication is public.')
	})

	it('says the user may not change the publication on 403 and keeps the state', async () => {
		axios.post.mockRejectedValue({ response: { status: 403 } })
		const wrapper = await mountWidget()

		await wrapper.vm.publish()

		expect(wrapper.vm.state).toBe('draft')
		expect(wrapper.vm.busy).toBe(false)
		expect(wrapper.vm.messageType).toBe('error')
		expect(wrapper.vm.message).toBe('You may not change this publication.')
	})

	it('says someone else changed it first on 409 and reads the state again', async () => {
		axios.post.mockRejectedValue({ response: { status: 409 } })
		const wrapper = await mountWidget()
		axios.get.mockClear()
		answerReads({
			visibility: Promise.resolve({ data: { state: 'public' } }),
			files: Promise.resolve({ data: [] }),
		})

		await wrapper.vm.publish()
		await flushPromises()

		expect(wrapper.vm.messageType).toBe('error')
		expect(wrapper.vm.message).toBe(
			'Someone else changed it first. The state shown is the current one.',
		)
		expect(axios.get.mock.calls.map((call) => call[0])).toEqual([
			VISIBILITY_URL,
			FILES_URL,
		])
		expect(wrapper.vm.state).toBe('public')
	})

	it('asks to try again on any other failure, with or without a response', async () => {
		const wrapper = await mountWidget()

		axios.post.mockRejectedValueOnce({ response: { status: 500 } })
		await wrapper.vm.publish()
		expect(wrapper.vm.message).toBe('That did not work. Try again.')

		axios.post.mockRejectedValueOnce(new Error('network'))
		await wrapper.vm.publish()
		expect(wrapper.vm.messageType).toBe('error')
		expect(wrapper.vm.message).toBe('That did not work. Try again.')
		expect(wrapper.vm.state).toBe('draft')
	})
})

describe('PublicationVisibilityWidget source absence', () => {
	/**
	 * Mount with a visibility answer.
	 *
	 * @param {object} data The visibility answer.
	 * @return {Promise<object>} The wrapper.
	 */
	async function mountWith(data) {
		answerReads({
			visibility: Promise.resolve({ data }),
			files: Promise.resolve({ data: [] }),
		})
		return mountWidget()
	}

	it('shows no note for a publication its source still carries', async () => {
		const wrapper = await mountWith({ state: 'public' })

		expect(wrapper.vm.sourceAbsence).toBeNull()
		expect(
			wrapper.find('[data-testid="publication-source-absence"]').exists(),
		).toBe(false)
	})

	it('tells the editor a kept publication stays until they withdraw it', async () => {
		const since = '2026-11-14T03:00:00+00:00'
		const wrapper = await mountWith({
			state: 'public',
			sourceAbsence: { since, endedAt: null },
		})

		const note = wrapper.find('[data-testid="publication-source-absence"]')
		expect(note.exists()).toBe(true)
		expect(note.text()).toBe(
			'Its source no longer carries this publication (since '
				+ new Date(since).toLocaleString()
				+ '). It stays as it is until you withdraw it.',
		)
		expect(wrapper.vm.sourceAbsence).toEqual({ since, endedAt: null })
	})

	it('tells the editor an ended publication was taken down', async () => {
		const endedAt = '2026-11-14T03:00:00+00:00'
		const wrapper = await mountWith({
			state: 'withdrawn',
			sourceAbsence: { since: endedAt, endedAt },
		})

		expect(wrapper.vm.sourceAbsenceNote).toBe(
			'Its source no longer carries this publication and ended it on '
				+ new Date(endedAt).toLocaleString()
				+ ', so it was taken down.',
		)
	})

	it('words a missing or unreadable date without breaking', async () => {
		const bare = await mountWith({
			state: 'public',
			sourceAbsence: { since: null, endedAt: null },
		})
		expect(bare.vm.sourceAbsenceNote).toBe(
			'Its source no longer carries this publication. It stays as it is until you withdraw it.',
		)

		const garbled = await mountWith({
			state: 'public',
			sourceAbsence: { since: 'yesterday', endedAt: null },
		})
		expect(garbled.vm.sourceAbsenceNote).toBe(
			'Its source no longer carries this publication (since yesterday). It stays as it is until you withdraw it.',
		)
	})

	it('drops the note when the visibility read fails', async () => {
		answerReads({
			visibility: Promise.reject(new Error('down')),
			files: Promise.resolve({ data: [] }),
		})
		const wrapper = await mountWidget()
		expect(wrapper.vm.sourceAbsence).toBeNull()
		expect(wrapper.vm.sourceAbsenceNote).toBe('')
	})
})
