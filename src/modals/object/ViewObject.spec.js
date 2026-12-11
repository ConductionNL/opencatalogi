/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for the "Schema" dropdown in `ViewObject.vue`, the
 * create-publication dialog: the options are listed alphanumerically on their
 * label, whatever order the store holds.
 */

import { flushPromises, mount } from '@vue/test-utils'
import ViewObject from './ViewObject.vue'

jest.mock('@toast-ui/editor/dist/toastui-editor.css', () => ({}))

jest.mock('../../store/store.js', () => {
	const catalog = {
		id: 'catalog-1',
		title: 'Catalog',
		registers: ['1'],
		schemas: ['10', '11', '12', '13'],
	}
	return {
		catalogStore: { isLoading: false, fetchPublications: jest.fn() },
		navigationStore: {
			modal: 'viewObject',
			getTransferData: () => null,
			setDialog: jest.fn(),
			setModal: jest.fn(),
		},
		objectStore: {
			availableRegisters: [
				{
					id: 1,
					title: 'Register',
					schemas: [{ id: 10 }, { id: 11 }, { id: 12 }, { id: 13 }],
				},
			],
			availableSchemas: [
				{ id: 12, title: 'Schema 10' },
				{ id: 10, title: 'beta' },
				{ id: 13, title: 'Schema 2' },
				{ id: 11, title: 'Alpha' },
			],
			selectedAttachments: [],
			getActiveObject: () => null,
			getCollection: (type) => ({
				results: type === 'catalog' ? [catalog] : [],
			}),
			getPagination: () => ({}),
			getRelatedData: () => null,
			isLoading: () => false,
			fetchCollection: jest.fn(),
			fetchRelatedData: jest.fn(),
			setActiveObject: jest.fn(),
			setSelectedObjects: jest.fn(),
		},
	}
})

function findSelect(wrapper, inputLabel) {
	return wrapper
		.findAllComponents({ name: 'NcSelect' })
		.find((select) => select.props('inputLabel') === inputLabel)
}

describe('ViewObject schema dropdown', () => {
	beforeEach(() => {
		global.fetch = jest.fn((url) =>
			Promise.resolve({
				json: () => Promise.resolve(url.includes('/tags') ? [] : {}),
			}),
		)
	})

	afterEach(() => {
		delete global.fetch
	})

	it('lists the schemas for a new publication sorted on label', async () => {
		const wrapper = mount(ViewObject, {
			global: {
				mocks: { t: (app, text) => text },
				config: {
					globalProperties: { $route: { params: {} } },
				},
				stubs: {
					PaginationComponent: true,
					PropertiesPanel: true,
					PublishedIcon: true,
					AppTab: true,
					AppTabs: true,
				},
			},
		})
		// initializeData auto-selects the only catalog, then the only register.
		await wrapper.vm.$nextTick()
		await wrapper.vm.$nextTick()

		const schemaSelect = findSelect(wrapper, 'Schema')
		const labels = schemaSelect.findAll('li').map((li) => li.text())

		expect(labels).toEqual(['Alpha', 'beta', 'Schema 2', 'Schema 10'])
		// No custom filter, so NcSelect's built-in typing filter applies.
		expect(schemaSelect.vm.$attrs).not.toHaveProperty('filterBy')
	})
})

describe('ViewObject save and the walkthrough', () => {
	const saved = { id: 'pub-1', '@self': { id: 'pub-1', register: 1, schema: 10 } }
	let events

	/**
	 * The component state saveObject reads, without mounting the dialog.
	 *
	 * @param {boolean} isNewObject Whether the save creates the object.
	 * @return {object} The `this` for saveObject.
	 */
	function saveContext(isNewObject) {
		return {
			canSave: true,
			isNewObject,
			selectedCatalog: { id: 'catalog-1' },
			selectedRegister: { id: 1, slug: 'publication' },
			selectedSchema: { id: 10, slug: 'publication' },
			currentObject: saved,
			buildCompleteObjectData: () => ({ title: 'Besluit' }),
			getRegisterSchemaIds: () => ({ registerId: 1, schemaId: 10 }),
			closeModal: jest.fn(),
		}
	}

	function onCreated(event) {
		events.push(event.detail)
	}

	beforeEach(() => {
		events = []
		window.addEventListener('cn-walkthrough:object-created', onCreated)
		global.fetch = jest.fn(() =>
			Promise.resolve({ ok: true, json: () => Promise.resolve(saved) }),
		)
	})

	afterEach(() => {
		window.removeEventListener('cn-walkthrough:object-created', onCreated)
		delete global.fetch
	})

	it('tells the walkthrough when it creates a publication', async () => {
		await ViewObject.methods.saveObject.call(saveContext(true))

		expect(events).toEqual([
			{ register: 'publication', schema: 'publication', object: saved },
		])
	})

	it('does not tell the walkthrough when it updates a publication', async () => {
		jest.useFakeTimers()
		await ViewObject.methods.saveObject.call(saveContext(false))
		jest.useRealTimers()

		expect(events).toEqual([])
	})

	describe('the lock while saving', () => {
		const isLocked = (context) => ViewObject.computed.isLocked.call(context)

		afterEach(() => {
			jest.useRealTimers()
		})

		it('locks the dialog while the save runs and until a saved edit has closed it', async () => {
			jest.useFakeTimers()
			let respond
			global.fetch = jest.fn(
				() =>
					new Promise((resolve) => {
						respond = resolve
					}),
			)
			const context = { ...saveContext(false), closingAfterSave: false }

			const saving = ViewObject.methods.saveObject.call(context)
			expect(isLocked(context)).toBe(true)

			respond({ ok: true, json: () => Promise.resolve(saved) })
			await saving
			expect(context.isSaving).toBe(false)
			expect(isLocked(context)).toBe(true)

			jest.advanceTimersByTime(1000)
			expect(context.closeModal).toHaveBeenCalled()
		})

		it('unlocks the dialog when the save fails', async () => {
			global.fetch = jest.fn(() =>
				Promise.resolve({
					ok: false,
					status: 500,
					text: () => Promise.resolve(''),
				}),
			)
			jest.spyOn(console, 'error').mockImplementation(() => {})
			const context = { ...saveContext(false), closingAfterSave: false }

			await ViewObject.methods.saveObject.call(context)

			expect(isLocked(context)).toBe(false)
			console.error.mockRestore()
		})

		it('clears the lock when the dialog closes', () => {
			const context = { closingAfterSave: true }

			ViewObject.methods.closeModal.call(context)

			expect(context.closingAfterSave).toBe(false)
		})

		it('makes the dialog body inert while locked', async () => {
			const wrapper = mount(ViewObject, {
				global: {
					mocks: { t: (app, text) => text },
					config: {
						globalProperties: { $route: { params: {} } },
					},
					stubs: {
						PaginationComponent: true,
						PropertiesPanel: true,
						PublishedIcon: true,
						AppTab: true,
						AppTabs: true,
					},
				},
			})
			// initializeData resets the dialog state, so wait for it before locking.
			await flushPromises()
			const body = () => wrapper.find('.formContainer').element
			const inert = () => body().inert === true || body().hasAttribute('inert')

			expect(inert()).toBe(false)

			// The dialog mixes <script setup> with options, so write its reactive data directly.
			wrapper.vm.$.data.isSaving = true
			await wrapper.vm.$nextTick()
			expect(inert()).toBe(true)
			expect(body().getAttribute('aria-busy')).toBe('true')
		})

		it('cannot be closed while locked, so a running save never reaches the next dialog', async () => {
			const wrapper = mount(ViewObject, {
				global: {
					mocks: { t: (app, text) => text },
					config: {
						globalProperties: { $route: { params: {} } },
					},
					stubs: {
						PaginationComponent: true,
						PropertiesPanel: true,
						PublishedIcon: true,
						AppTab: true,
						AppTabs: true,
					},
				},
			})
			await flushPromises()
			const dialog = () => wrapper.findComponent({ name: 'NcDialog' })

			expect(dialog().vm.$attrs.canClose).toBe(true)

			wrapper.vm.$.data.isSaving = true
			await wrapper.vm.$nextTick()
			expect(dialog().vm.$attrs.canClose).toBe(false)
		})

		it('ignores a request to close while locked', () => {
			const locked = { isLocked: true, closeModal: jest.fn() }
			const unlocked = { isLocked: false, closeModal: jest.fn() }

			ViewObject.methods.handleDialogClose.call(locked, false)
			ViewObject.methods.handleDialogClose.call(unlocked, false)

			expect(locked.closeModal).not.toHaveBeenCalled()
			expect(unlocked.closeModal).toHaveBeenCalled()
		})
	})
})
