/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Confirming the publish dialog publishes the active publication, or
 * depublishes it when it is published, through the OpenRegister route the
 * publication list uses; a failed request shows its message.
 *
 * @spec openspec/specs/publications/spec.md
 */

import { flushPromises, mount } from '@vue/test-utils'
import { h } from 'vue'
import PublishPublicationDialog from './PublishPublicationDialog.vue'

jest.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'token' }))

jest.mock('../../store/store.js', () => ({
	navigationStore: { dialog: 'publishPublication', setDialog: jest.fn() },
	catalogStore: { fetchPublications: jest.fn() },
	objectStore: { getActiveObject: jest.fn(), setActiveObject: jest.fn() },
}))

const {
	navigationStore,
	catalogStore,
	objectStore,
} = require('../../store/store.js')

const CnDialog = {
	name: 'CnDialog',
	render() {
		return h('section', [this.$slots.default?.()])
	},
}
const NcButton = {
	name: 'NcButton',
	emits: ['click'],
	render() {
		return h(
			'button',
			{ onClick: () => this.$emit('click') },
			this.$slots.default?.(),
		)
	},
}
const NcNoteCard = {
	name: 'NcNoteCard',
	props: ['type'],
	render() {
		return h('div', { class: `note-${this.type}` }, this.$slots.default?.())
	},
}

const T = (app, text, vars = {}) => text.replace(/{(\w+)}/g, (_, key) => vars[key])

/**
 * Mount the dialog.
 *
 * @return {object} The wrapper.
 */
function mountDialog() {
	return mount(PublishPublicationDialog, {
		global: {
			mocks: { t: T },
			stubs: {
				CnDialog,
				NcButton,
				NcNoteCard,
				NcLoadingIcon: true,
				Publish: true,
			},
		},
	})
}

/**
 * Answer the next fetch.
 *
 * @param {boolean} ok Whether the response is a success.
 * @param {object} body The JSON body.
 * @return {void}
 */
function answer(ok, body) {
	global.fetch = jest.fn().mockResolvedValue({
		ok,
		status: ok ? 200 : 500,
		json: () => Promise.resolve(body),
	})
}

/**
 * Set the active publication.
 *
 * @param {string} status The publication's status.
 * @return {void}
 */
function activePublication(status) {
	objectStore.getActiveObject.mockReturnValue({
		id: 'p1',
		title: 'Woo besluit',
		status,
		'@self': { register: '3', schema: '7' },
	})
}

describe('PublishPublicationDialog', () => {
	beforeEach(() => {
		jest.clearAllMocks()
	})

	it('publishes an unpublished publication and shows the success note', async () => {
		activePublication('Draft')
		answer(true, { id: 'p1', status: 'Published' })
		const wrapper = mountDialog()

		expect(wrapper.text()).toContain('Publish publication: Woo besluit')
		await wrapper.find('[data-testid="publish-confirm"]').trigger('click')
		await flushPromises()

		expect(global.fetch).toHaveBeenCalledWith(
			'/index.php/apps/openregister/api/objects/3/7/p1/publish',
			{ method: 'POST', headers: { requesttoken: 'token' } },
		)
		expect(objectStore.setActiveObject).toHaveBeenCalledWith(
			'publication',
			expect.objectContaining({ id: 'p1', status: 'Published' }),
		)
		expect(catalogStore.fetchPublications).toHaveBeenCalled()
		expect(wrapper.text()).toContain('Publication successfully published')
	})

	it('depublishes a published publication and shows the success note', async () => {
		activePublication('Published')
		answer(true, { id: 'p1', status: 'Draft' })
		const wrapper = mountDialog()

		expect(wrapper.text()).toContain('Depublish publication: Woo besluit')
		await wrapper.find('[data-testid="publish-confirm"]').trigger('click')
		await flushPromises()

		expect(global.fetch.mock.calls[0][0]).toBe(
			'/index.php/apps/openregister/api/objects/3/7/p1/depublish',
		)
		expect(wrapper.text()).toContain('Publication successfully depublished')
	})

	it('shows the message of a failed request and throws nothing', async () => {
		activePublication('Draft')
		answer(false, { error: 'Not allowed to publish' })
		const wrapper = mountDialog()

		await wrapper.find('[data-testid="publish-confirm"]').trigger('click')
		await flushPromises()

		expect(wrapper.find('[data-testid="publish-error-message"]').text()).toBe(
			'Not allowed to publish',
		)
		expect(wrapper.find('[data-testid="publish-success"]').exists()).toBe(false)
		expect(objectStore.setActiveObject).not.toHaveBeenCalled()
	})

	it('closes through the navigation store', async () => {
		activePublication('Draft')
		const wrapper = mountDialog()

		await wrapper.findAll('button')[0].trigger('click')

		expect(navigationStore.setDialog).toHaveBeenCalledWith(false)
	})
})
