/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for the "Schemas" dropdown in `CatalogModal.vue`: the options
 * are listed alphanumerically on their label, whatever order the store holds.
 */

import { mount } from '@vue/test-utils'
import CatalogModal from './CatalogModal.vue'

// The staff access fields show for administrators only.
jest.mock('../../composables/useIsAdmin.js', () => ({
	useIsAdmin: () => ({ isAdmin: { value: false }, loaded: { value: true } }),
}))
jest.mock('../../services/nextcloudGroups.js', () => ({
	getNextcloudGroups: () => Promise.resolve([]),
}))

jest.mock('../../store/store.js', () => ({
	navigationStore: { modal: 'catalog', setModal: jest.fn() },
	objectStore: {
		availableRegisters: [
			{ id: 1, title: 'Register A', schemas: [{ id: 10 }, { id: 11 }] },
			{ id: 2, title: 'Register B', schemas: [{ id: 12 }, { id: 13 }] },
			// Carries schema 10 too, as a magic-mapper register carries the schemas of another.
			{ id: 3, title: 'Register C', schemas: [{ id: 10 }] },
		],
		availableSchemas: [
			{ id: 10, title: 'beta', registerId: 3, registerTitle: 'Register C' },
			{
				id: 12,
				title: 'Schema 10',
				registerId: 2,
				registerTitle: 'Register B',
			},
			{ id: 10, title: 'beta', registerId: 1, registerTitle: 'Register A' },
			{
				id: 13,
				title: 'Schema 2',
				registerId: 2,
				registerTitle: 'Register B',
			},
			{ id: 11, title: 'Alpha', registerId: 1, registerTitle: 'Register A' },
		],
		getActiveObject: () => null,
		getCollection: () => ({ results: [] }),
		getState: () => ({ success: null }),
		isLoading: () => false,
	},
}))

function mountModal() {
	return mount(CatalogModal, {
		global: {
			mocks: { t: (app, text) => text },
		},
	})
}

function findSelect(wrapper, inputLabel) {
	return wrapper
		.findAllComponents({ name: 'NcSelect' })
		.find((select) => select.props('inputLabel') === inputLabel)
}

async function choose(wrapper, inputLabel, value) {
	findSelect(wrapper, inputLabel).vm.$emit('update:modelValue', value)
	await wrapper.vm.$nextTick()
}

function optionLabels(wrapper, inputLabel) {
	return findSelect(wrapper, inputLabel)
		.findAll('li')
		.map((li) => li.text())
}

const bothRegisters = [
	{ id: 1, label: 'Register A' },
	{ id: 2, label: 'Register B' },
]

describe('CatalogModal schema dropdown', () => {
	it('lists the schemas of the selected registers sorted on label', async () => {
		const wrapper = mountModal()

		await choose(wrapper, 'Registers*', bothRegisters)

		expect(optionLabels(wrapper, 'Schemas*')).toEqual([
			'Alpha (Register A)',
			'beta (Register A)',
			'Schema 2 (Register B)',
			'Schema 10 (Register B)',
		])
	})

	it('names a schema several registers carry after the selected register', async () => {
		const wrapper = mountModal()

		await choose(wrapper, 'Registers*', [{ id: 1, label: 'Register A' }])

		expect(optionLabels(wrapper, 'Schemas*')).toEqual([
			'Alpha (Register A)',
			'beta (Register A)',
		])
	})

	it('keeps the sort order when a selected schema drops out of the list', async () => {
		const wrapper = mountModal()

		await choose(wrapper, 'Registers*', bothRegisters)
		await choose(wrapper, 'Schemas*', [{ id: 10, label: 'beta (Register A)' }])

		expect(optionLabels(wrapper, 'Schemas*')).toEqual([
			'Alpha (Register A)',
			'Schema 2 (Register B)',
			'Schema 10 (Register B)',
		])
	})
})

describe('CatalogModal save and publish', () => {
	const { objectStore } = jest.requireMock('../../store/store.js')

	/**
	 * The component state saveCatalog and togglePublished read, for an edited catalogue, without mounting the dialog.
	 *
	 * @param {string} [published] The catalogue's publication date.
	 * @return {object} The `this` for saveCatalog and togglePublished.
	 */
	function editContext(published) {
		return {
			isEdit: true,
			isSaving: false,
			isPublishing: false,
			publishError: '',
			catalogi: {
				id: 'cat-1',
				title: 'WOO',
				slug: 'woo',
				status: { id: 'stable', label: 'Stable' },
				filters: {},
				published,
			},
			selectedOrganization: null,
			selectedRegisters: [{ id: 1 }],
			selectedSchemas: [{ id: 10 }],
			closeModal: jest.fn(),
		}
	}

	/** A promise the test resolves or rejects itself. */
	function held() {
		let resolve
		let reject
		const promise = new Promise((res, rej) => {
			resolve = res
			reject = rej
		})
		return { promise, resolve, reject }
	}

	beforeEach(() => {
		jest.useFakeTimers()
		objectStore.updateObject = jest.fn(() => Promise.resolve({}))
		objectStore.patchObject = jest.fn(() => Promise.resolve({}))
	})

	afterEach(() => {
		jest.useRealTimers()
		delete objectStore.updateObject
		delete objectStore.patchObject
	})

	it('locks the dialog while a save runs, and closes it after a saved edit', async () => {
		const request = held()
		objectStore.updateObject = jest.fn(() => request.promise)
		const context = editContext()

		const saving = CatalogModal.methods.saveCatalog.call(context)
		expect(context.isSaving).toBe(true)

		request.resolve({})
		await saving
		expect(context.isSaving).toBe(false)
		jest.advanceTimersByTime(2000)
		expect(context.closeModal).toHaveBeenCalled()
	})

	it('unlocks the dialog and stays open when the save fails', async () => {
		objectStore.updateObject = jest.fn(() => Promise.reject(new Error('500')))
		const context = editContext()

		await CatalogModal.methods.saveCatalog.call(context)

		expect(context.isSaving).toBe(false)
		jest.advanceTimersByTime(2000)
		expect(context.closeModal).not.toHaveBeenCalled()
	})

	it('keeps the publication date on a save', async () => {
		const context = editContext('2026-01-01T00:00:00+00:00')

		await CatalogModal.methods.saveCatalog.call(context)

		expect(objectStore.updateObject.mock.calls[0][2].published).toBe(
			'2026-01-01T00:00:00+00:00',
		)
	})

	it('publishes by setting only the date, leaving the form open and editable', async () => {
		jest.setSystemTime(new Date('2026-12-09T10:00:00.000Z'))
		const request = held()
		objectStore.patchObject = jest.fn(() => request.promise)
		const context = editContext()
		context.isPublished = false

		const publishing = CatalogModal.methods.togglePublished.call(context)
		expect(context.isPublishing).toBe(true)
		expect(context.isSaving).toBe(false)
		expect(objectStore.patchObject).toHaveBeenCalledWith('catalog', 'cat-1', {
			published: '2026-12-09T10:00:00.000Z',
		})

		request.resolve({ id: 'cat-1', published: '2026-12-09T10:00:00+00:00' })
		await publishing
		expect(context.isPublishing).toBe(false)
		// The button reads the stored date at once, and the dialog stays open.
		expect(context.catalogi.published).toBe('2026-12-09T10:00:00+00:00')
		expect(context.catalogi.title).toBe('WOO')
		jest.advanceTimersByTime(2000)
		expect(context.closeModal).not.toHaveBeenCalled()
		expect(objectStore.updateObject).not.toHaveBeenCalled()
	})

	it('depublishes by clearing only the date', async () => {
		objectStore.patchObject = jest.fn(() =>
			Promise.resolve({ id: 'cat-1', published: null }),
		)
		const context = editContext('2026-01-01T00:00:00+00:00')
		context.isPublished = true

		await CatalogModal.methods.togglePublished.call(context)

		expect(objectStore.patchObject).toHaveBeenCalledWith('catalog', 'cat-1', {
			published: null,
		})
		expect(context.catalogi.published).toBeNull()
	})

	it('says so when publishing fails, and keeps the date as it was', async () => {
		objectStore.patchObject = jest.fn(() => Promise.reject(new Error('500')))
		const context = editContext()
		context.isPublished = false

		await CatalogModal.methods.togglePublished.call(context)

		expect(context.publishError).toBe('The catalog could not be published.')
		expect(context.catalogi.published).toBeUndefined()
		expect(context.isPublishing).toBe(false)
	})

	it('leaves the form alone when the dialog moved on before the publish returned', async () => {
		const request = held()
		objectStore.patchObject = jest.fn(() => request.promise)
		const context = editContext()
		context.isPublished = false

		const publishing = CatalogModal.methods.togglePublished.call(context)
		context.catalogi = { id: '', title: '' }
		request.resolve({ id: 'cat-1', published: '2026-12-09T10:00:00+00:00' })
		await publishing

		expect(context.catalogi).toEqual({ id: '', title: '' })
	})

	it('keeps the form, Save and Publish after a failed save, with the edits, so it can be saved again', async () => {
		const getState = objectStore.getState
		const getActiveObject = objectStore.getActiveObject
		objectStore.getState = () => ({
			success: false,
			error: 'Failed to update catalog object',
		})
		objectStore.getActiveObject = () => ({
			id: 'cat-1',
			title: 'WOO',
			slug: 'woo',
			status: 'stable',
			registers: [],
			schemas: [],
		})
		try {
			const wrapper = mountModal()
			await wrapper.vm.$nextTick()

			expect(wrapper.find('.form-group').exists()).toBe(true)
			expect(wrapper.find('[data-testid="catalog-save"]').exists()).toBe(true)
			const publish = wrapper.find('[data-testid="catalog-publish"]')
			expect(publish.exists()).toBe(true)
			expect(publish.attributes('disabled')).toBeUndefined()
		} finally {
			objectStore.getState = getState
			objectStore.getActiveObject = getActiveObject
		}
	})

	it('gives no publish error to a dialog that moved on before the publish failed', async () => {
		const request = held()
		objectStore.patchObject = jest.fn(() => request.promise)
		const context = editContext()
		context.isPublished = false

		const publishing = CatalogModal.methods.togglePublished.call(context)
		context.catalogi = { id: '', title: '' }
		request.reject(new Error('500'))
		await publishing

		expect(context.publishError).toBe('')
	})

	it('reads a past date as published and a future or missing one as not', () => {
		const isPublished = (published) =>
			CatalogModal.computed.isPublished.call({ catalogi: { published } })

		expect(isPublished('2020-01-01T00:00:00.000Z')).toBe(true)
		expect(isPublished('2999-01-01T00:00:00.000Z')).toBe(false)
		expect(isPublished(undefined)).toBe(false)
	})

	it('draws the dialog locked while a save runs: no close, Cancel and Save disabled, the fields read-only', async () => {
		const wrapper = mountModal()
		const modal = () => wrapper.findComponent({ name: 'NcModal' })
		const cancel = () => wrapper.find('.modalCloseButton')
		const save = () => wrapper.find('[data-testid="catalog-save"]')
		const fields = () =>
			wrapper
				.findAllComponents({ name: 'NcTextField' })
				.map((field) => field.vm.$attrs.disabled ?? field.props('disabled'))

		expect(modal().vm.$attrs.noClose).toBe(false)
		expect(cancel().attributes('disabled')).toBeUndefined()

		// The dialog mixes <script setup> with options, so write its reactive data directly.
		wrapper.vm.$.data.isSaving = true
		await wrapper.vm.$nextTick()

		expect(modal().vm.$attrs.noClose).toBe(true)
		expect(cancel().attributes('disabled')).toBeDefined()
		expect(save().attributes('disabled')).toBeDefined()
		expect(fields().length).toBeGreaterThan(0)
		expect(fields().every((disabled) => disabled === true)).toBe(true)
	})
})
