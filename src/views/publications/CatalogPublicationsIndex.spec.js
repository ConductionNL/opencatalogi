/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for `CatalogPublicationsIndex.vue`: the catalog it resolves
 * from the slug, the pair and endpoint it hands CnIndexPage, and where a row
 * of each schema opens.
 */

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { reactive } from 'vue'
import CatalogPublicationsIndex from './CatalogPublicationsIndex.vue'
import { navigationStore, objectStore } from '../../store/store.js'

jest.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'token-1' }))

/**
 * A menu entry as the store keeps it.
 *
 * @param {string} slug The catalog slug.
 * @param {Array<number>} registers The register ids.
 * @param {Array<number>} schemas The schema ids.
 * @return {object} The entry.
 */
function catalog(slug, registers, schemas) {
	return { id: `id-${slug}`, slug, title: `Title ${slug}`, registers, schemas }
}

/**
 * Mount the page the way CnPageRenderer does: config and route params as
 * props and attrs.
 *
 * @param {object} [options] Mount options.
 * @param {string} [options.slug] The route's catalog slug.
 * @param {object} [options.query] The route query.
 * @param {object} [options.publicationPairConfig] Props for the publication pair only.
 * @param {object} [options.otherPairConfig] Props for any other page pair only.
 * @param {object} [options.sidebar] The CnIndexPage sidebar config.
 * @param {object} [options.actionToggles] The page's show toggles.
 * @param {object} [options.handlers] The app's handler map, as CnAppRoot provides it.
 * @return {{wrapper: object, route: object, router: object}} The mounted page and its route doubles.
 */
function mountPage({
	slug = 'woo',
	query = {},
	register = '19',
	schema = '173',
	publicationPairConfig = undefined,
	otherPairConfig = undefined,
	sidebar = undefined,
	actionToggles = { showAdd: true, selectable: true },
	handlers = {},
} = {}) {
	const route = reactive({ params: { catalogSlug: slug }, query })
	const router = {
		push: jest.fn((location) => {
			if (location.query) {
				route.query = location.query
			}
			return Promise.resolve()
		}),
	}
	const wrapper = mount(CatalogPublicationsIndex, {
		props: {
			catalogSlug: slug,
			register,
			schema,
			publicationPairConfig,
			otherPairConfig,
			sidebar,
			actionToggles,
			documentationUrl: 'https://example.org/docs',
			onRowClick: jest.fn(),
		},
		global: {
			provide: { cnCustomComponents: handlers },
			mocks: {
				t: (app, text, vars = {}) =>
					text.replace(/{(\w+)}/g, (match, key) => vars[key] ?? match),
				$route: route,
				$router: router,
			},
		},
	})
	return { wrapper, route, router }
}

const indexPage = (wrapper) => wrapper.findComponent({ name: 'CnIndexPage' })

// A page left mounted would react to the next test's menu list.
enableAutoUnmount(afterEach)

describe('CatalogPublicationsIndex', () => {
	let walk
	let lookup

	beforeEach(() => {
		objectStore.menuCatalogs = []
		walk = jest.spyOn(objectStore, 'fetchMenuCatalogs').mockResolvedValue()
		lookup = jest
			.spyOn(objectStore, 'fetchMenuCatalogBySlug')
			.mockResolvedValue(null)
		global.fetch = jest.fn(() => Promise.resolve({ ok: false }))
	})

	afterEach(() => {
		jest.restoreAllMocks()
		delete global.fetch
	})

	it('says the catalog was not found for an unknown slug', async () => {
		const { wrapper } = mountPage({ slug: 'nope' })
		await flushPromises()

		expect(walk).toHaveBeenCalledWith(0)
		expect(lookup).toHaveBeenCalledWith('nope')
		expect(indexPage(wrapper).exists()).toBe(false)
		expect(wrapper.text()).toContain('Catalog not found')
	})

	it('shows a loading state while the catalog list loads on a deep link', async () => {
		let release
		walk.mockReturnValue(
			new Promise((resolve) => {
				release = resolve
			}),
		)
		const { wrapper } = mountPage()
		await flushPromises()

		expect(wrapper.find('.nc-loading-icon-stub').exists()).toBe(true)

		objectStore.menuCatalogs = [catalog('woo', [19], [173])]
		release()
		await flushPromises()

		expect(lookup).not.toHaveBeenCalled()
		expect(indexPage(wrapper).props('schema')).toBe('173')
	})

	it('lists a catalog the menu list lacks, found by the slug lookup', async () => {
		lookup.mockResolvedValue(catalog('woo', [19], [184]))
		const { wrapper } = mountPage()
		await flushPromises()

		expect(indexPage(wrapper).props('register')).toBe('19')
		expect(indexPage(wrapper).props('schema')).toBe('184')
	})

	it('says when the catalog lookup fails', async () => {
		lookup.mockRejectedValue(new Error('offline'))
		jest.spyOn(console, 'warn').mockImplementation(() => {})
		const { wrapper } = mountPage()
		await flushPromises()

		expect(wrapper.text()).toContain('Could not load the catalog')
	})

	it('points a catalog without numeric registers or schemas to its detail page', async () => {
		objectStore.menuCatalogs = [catalog('woo', [], [173])]
		const { wrapper } = mountPage()
		await flushPromises()

		expect(indexPage(wrapper).exists()).toBe(false)
		expect(wrapper.text()).toContain(
			'This catalog has no registers or schemas configured',
		)
		expect(wrapper.findComponent({ name: 'NcButton' }).props('to')).toEqual({
			name: 'CatalogDetail',
			params: { id: 'id-woo' },
		})
	})

	it("lists all of the catalog's pairs from its endpoint, under the page heading", async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const { wrapper } = mountPage()
		await flushPromises()

		const page = indexPage(wrapper)
		expect(walk).not.toHaveBeenCalled()
		expect(page.props('register')).toBe('19')
		expect(page.props('schema')).toBe('173')
		expect(page.props('collectionUrl')).toMatch(
			/\/apps\/opencatalogi\/api\/woo$/,
		)
		expect(page.props('showTitle')).toBe(true)
		expect(page.props('description')).toBe(
			'Manage your publications and their status',
		)
		expect(page.vm.$.vnode.key).toBe('woo:19:173')
		expect(wrapper.findComponent({ name: 'NcSelect' }).exists()).toBe(false)
	})

	it('passes the action toggles and the rest of the config through', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173])]
		const { wrapper } = mountPage()
		await flushPromises()

		const attrs = indexPage(wrapper).vm.$attrs
		expect(attrs.showAdd).toBe(true)
		expect(attrs.selectable).toBe(true)
		expect(attrs.documentationUrl).toBe('https://example.org/docs')
		expect(attrs.actionToggles).toBeUndefined()
		expect(attrs.onRowClick).toBeUndefined()
	})

	it('opens a clicked publication on its detail page in this catalog', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173])]
		const { wrapper, router } = mountPage()
		await flushPromises()

		const page = indexPage(wrapper)
		const row = { id: 'abc', '@self': { id: 'abc', register: 19, schema: 173 } }
		expect(page.props('rowClickToView')).toBe(true)
		const target = {
			name: 'PublicationDetail',
			params: { catalogSlug: 'woo', id: 'abc' },
		}
		expect(page.props('viewTo')(row)).toEqual(target)
		expect(page.props('viewTo')({})).toBeNull()

		page.vm.$emit('row-click', row)
		page.vm.$emit('view', row)
		page.vm.$emit('row-aux-click', row, new MouseEvent('auxclick'))

		expect(router.push).toHaveBeenCalledTimes(3)
		for (const call of router.push.mock.calls) {
			expect(call[0]).toEqual(target)
		}
	})

	it('opens a row of another schema on the generic detail page for its pair', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const { wrapper, router } = mountPage()
		await flushPromises()

		const page = indexPage(wrapper)
		const rule = { id: 'r1', '@self': { id: 'r1', register: 19, schema: 184 } }
		const target = {
			name: 'CatalogObjectDetail',
			params: { catalogSlug: 'woo', register: '19', schema: '184', id: 'r1' },
		}
		expect(page.props('viewTo')(rule)).toEqual(target)
		expect(page.props('viewTo')({ id: 'r2', '@self': {} })).toBeNull()

		page.vm.$emit('view', rule)
		page.vm.$emit('row-click', rule)

		expect(router.push).toHaveBeenCalledTimes(2)
		for (const call of router.push.mock.calls) {
			expect(call[0]).toEqual(target)
		}
		expect(page.vm.formDialogItem).toBeFalsy()
	})

	it('sends a ctrl or middle click on a row of another schema to its detail page, not the form', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const { wrapper, router } = mountPage()
		await flushPromises()

		// The library's openRowTarget (mocked here as a push) opens such clicks in a new tab.
		const rule = { id: 'r1', '@self': { id: 'r1', register: 19, schema: 184 } }
		const page = indexPage(wrapper)
		page.vm.$emit('row-click', rule, new MouseEvent('click', { ctrlKey: true }))
		page.vm.$emit(
			'row-aux-click',
			rule,
			new MouseEvent('auxclick', { button: 1 }),
		)

		expect(router.push).toHaveBeenCalledTimes(2)
		expect(router.push.mock.calls[0][0]).toMatchObject({
			name: 'CatalogObjectDetail',
		})
		expect(page.vm.formDialogItem).toBeFalsy()
	})

	it('opens a row without a numeric register or schema in the form for its schema', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const { wrapper, router } = mountPage()
		await flushPromises()

		const page = indexPage(wrapper)
		const row = {
			id: 'x1',
			'@self': { id: 'x1', register: 'woo', schema: 'rule' },
		}
		expect(page.props('viewTo')(row)).toBeNull()

		page.vm.$emit(
			'row-aux-click',
			row,
			new MouseEvent('auxclick', { button: 1 }),
		)
		expect(page.vm.formDialogItem).toBeFalsy()

		page.vm.$emit('row-click', row)
		expect(page.vm.formDialogItem).toEqual(row)

		page.vm.formDialogItem = null
		page.vm.$emit('view', row)
		expect(page.vm.formDialogItem).toEqual(row)
		expect(router.push).not.toHaveBeenCalled()
	})

	it("shows the publication's own actions on publication rows only", async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const publicationPairConfig = {
			columns: ['@self.name', 'status'],
			actions: [
				'builtin:view',
				{ id: 'file-list', handler: 'openPublicationFiles' },
			],
		}
		const { wrapper } = mountPage({ publicationPairConfig })
		await flushPromises()

		const attrs = indexPage(wrapper).vm.$attrs
		expect(attrs.columns).toEqual(publicationPairConfig.columns)
		expect(attrs.actions[0]).toBe('builtin:view')
		expect(attrs.actions[1]).toMatchObject({
			id: 'file-list',
			handler: 'openPublicationFiles',
		})
		expect(
			attrs.actions[1].visible({ '@self': { register: 19, schema: 173 } }),
		).toBe(true)
		expect(
			attrs.actions[1].visible({ '@self': { register: 19, schema: 184 } }),
		).toBe(false)
		expect(attrs.publicationPairConfig).toBeUndefined()
	})

	it("keeps an action's own visible rule on publication rows", async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const publicationPairConfig = {
			actions: [
				{ id: 'hidden', visible: false },
				{ id: 'published', visible: (row) => row.status === 'published' },
			],
		}
		const { wrapper } = mountPage({ publicationPairConfig })
		await flushPromises()

		const [hidden, published] = indexPage(wrapper).vm.$attrs.actions
		const self = { register: 19, schema: 173 }
		expect(hidden.visible({ '@self': self })).toBe(false)
		expect(published.visible({ '@self': self, status: 'published' })).toBe(true)
		expect(published.visible({ '@self': self, status: 'draft' })).toBe(false)
		expect(
			published.visible({
				'@self': { register: 19, schema: 184 },
				status: 'published',
			}),
		).toBe(false)
	})

	it('colors publication cards by their status and leaves other rows plain', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const { wrapper } = mountPage()
		await flushPromises()

		const { cardAccent } = indexPage(wrapper).vm.$attrs
		const self = { register: 19, schema: 173 }
		const expected = {
			public: { variant: 'success', icon: 'ListBoxOutline', label: 'Public' },
			scheduled: {
				variant: 'warning',
				icon: 'ClockOutline',
				label: 'Scheduled',
			},
			draft: { variant: 'warning', icon: 'Pencil', label: 'Draft' },
			in_review: { variant: 'warning', icon: 'Pencil', label: 'In review' },
			approved: { variant: 'warning', icon: 'Pencil', label: 'Approved' },
			withdrawn: {
				variant: 'error',
				icon: 'AlertOutline',
				label: 'Withdrawn',
			},
			archived: { variant: 'info', icon: 'ArchiveOutline', label: 'Archived' },
		}
		for (const [state, accent] of Object.entries(expected)) {
			expect(cardAccent({ '@self': self, state })).toEqual(accent)
		}
		expect(
			cardAccent({ '@self': self, publicationDate: '2020-01-01' }),
		).toBeNull()
		expect(
			cardAccent({ '@self': { register: 19, schema: 184 }, state: 'public' }),
		).toBeNull()
	})

	it('takes the status from the server state, not from the dates', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173])]
		const { wrapper } = mountPage()
		await flushPromises()

		const { cardAccent } = indexPage(wrapper).vm.$attrs
		const self = { register: 19, schema: 173 }
		const pastDates = {
			publicationDate: '2020-01-01',
			depublicationDate: '2021-01-01',
		}
		expect(
			cardAccent({
				'@self': self,
				state: 'draft',
				publicationDate: '2020-01-01',
			}),
		).toMatchObject({ icon: 'Pencil' })
		expect(
			cardAccent({ '@self': self, state: 'draft', ...pastDates }),
		).toMatchObject({ icon: 'Pencil' })
		expect(cardAccent({ '@self': self, state: 'scheduled' })).toMatchObject({
			icon: 'ClockOutline',
		})
		expect(
			cardAccent({ '@self': self, state: 'archived', ...pastDates }),
		).toMatchObject({ icon: 'ArchiveOutline' })
	})

	it('starts each publication row with its status icon, colored by status, and leaves other rows plain', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const { wrapper } = mountPage()
		await flushPromises()

		const { rowIcon, rowClass } = indexPage(wrapper).vm.$attrs
		const self = { register: 19, schema: 173 }
		const published = { '@self': self, state: 'public' }
		const withdrawn = { '@self': self, state: 'withdrawn' }
		const draft = {
			'@self': self,
			state: 'draft',
			publicationDate: '2020-01-01',
		}
		const archived = { '@self': self, state: 'archived' }
		const other = { '@self': { register: 19, schema: 184 }, state: 'public' }

		expect(rowIcon(published)).toBe('ListBoxOutline')
		expect(rowClass(published)).toBe('publication-row--success')
		expect(rowIcon(withdrawn)).toBe('AlertOutline')
		expect(rowClass(withdrawn)).toBe('publication-row--error')
		expect(rowIcon(draft)).toBe('Pencil')
		expect(rowClass(draft)).toBe('publication-row--warning')
		expect(rowIcon(archived)).toBe('ArchiveOutline')
		expect(rowClass(archived)).toBe('publication-row--info')
		expect(rowIcon(other)).toBe('')
		expect(rowClass(other)).toBe('')
	})

	it('uses the first pair, with the other-pair config, for a catalog without the publication pair', async () => {
		objectStore.menuCatalogs = [catalog('code', [19], [184])]
		const otherPairConfig = { columns: ['@self.name', '@self.summary'] }
		const { wrapper, router } = mountPage({
			slug: 'code',
			publicationPairConfig: { columns: ['title'] },
			otherPairConfig,
		})
		await flushPromises()

		const page = indexPage(wrapper)
		expect(page.props('schema')).toBe('184')
		expect(page.props('rowClickToView')).toBe(true)
		expect(page.vm.$attrs.columns).toEqual(otherPairConfig.columns)
		expect(page.vm.$attrs.otherPairConfig).toBeUndefined()

		page.vm.$emit('row-click', {
			id: 'abc',
			'@self': { register: 19, schema: 184 },
		})
		expect(router.push).toHaveBeenCalledWith({
			name: 'CatalogObjectDetail',
			params: {
				catalogSlug: 'code',
				register: '19',
				schema: '184',
				id: 'abc',
			},
		})
	})

	it('keeps the other-pair config off a page whose pair is the publication pair', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const { wrapper } = mountPage({
			otherPairConfig: { columns: ['@self.summary'] },
		})
		await flushPromises()

		expect(indexPage(wrapper).vm.$attrs.columns).toBeUndefined()
	})

	it('passes the sidebar config through to the index page', async () => {
		objectStore.menuCatalogs = [catalog('code', [19], [184])]
		const sidebar = { enabled: true, showMetadata: true }
		const { wrapper } = mountPage({ slug: 'code', sidebar })
		await flushPromises()

		expect(indexPage(wrapper).vm.$attrs.sidebar).toEqual(sidebar)
	})

	it('opens rows on the generic detail page while the publication ids are unresolved', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173])]
		const { wrapper } = mountPage({
			register: '@resolve:publication_register',
			schema: '@resolve:publication_schema',
		})
		await flushPromises()

		const row = { id: 'abc', '@self': { register: 19, schema: 173 } }
		expect(indexPage(wrapper).props('viewTo')(row)).toMatchObject({
			name: 'CatalogObjectDetail',
		})
	})

	it('re-resolves when the catalog slug changes', async () => {
		objectStore.menuCatalogs = [
			catalog('woo', [19], [173]),
			catalog('code', [19], [184]),
		]
		const { wrapper } = mountPage()
		await flushPromises()
		expect(indexPage(wrapper).vm.$.vnode.key).toBe('woo:19:173')

		await wrapper.setProps({ catalogSlug: 'code' })
		await flushPromises()

		expect(indexPage(wrapper).props('schema')).toBe('184')
		expect(indexPage(wrapper).vm.$.vnode.key).toBe('code:19:184')

		await wrapper.setProps({ catalogSlug: 'gone' })
		await flushPromises()

		expect(lookup).toHaveBeenCalledWith('gone')
		expect(wrapper.text()).toContain('Catalog not found')
	})

	it('looks a catalog up again when the menu list reloads', async () => {
		lookup.mockResolvedValue(catalog('woo', [19], [173]))
		const { wrapper } = mountPage()
		await flushPromises()
		expect(indexPage(wrapper).props('schema')).toBe('173')

		// Its scope was edited.
		lookup.mockResolvedValue(catalog('woo', [19], [184]))
		objectStore.menuCatalogs = [catalog('other', [19], [173])]
		await flushPromises()

		expect(walk).toHaveBeenCalledTimes(1)
		expect(lookup).toHaveBeenCalledTimes(2)
		expect(indexPage(wrapper).props('schema')).toBe('184')

		// It was deleted.
		lookup.mockResolvedValue(null)
		objectStore.menuCatalogs = []
		await flushPromises()

		expect(indexPage(wrapper).exists()).toBe(false)
		expect(wrapper.text()).toContain('Catalog not found')
	})

	it('edits every row with numeric ids in the object modal and another row in its form', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const setActive = jest
			.spyOn(objectStore, 'setActiveObject')
			.mockImplementation(() => {})
		const setModal = jest
			.spyOn(navigationStore, 'setModal')
			.mockImplementation(() => {})
		const { wrapper, router } = mountPage()
		await flushPromises()

		const page = indexPage(wrapper)
		expect(page.vm.$attrs.editOpensDetail).toBe(true)
		const publication = {
			id: 'abc',
			'@self': { id: 'abc', register: 19, schema: 173 },
		}
		const component = {
			id: 'c1',
			'@self': { id: 'c1', register: 19, schema: 184 },
		}
		const slugRow = {
			id: 's1',
			'@self': { id: 's1', register: 'code', schema: 'component' },
		}

		page.vm.$emit('edit-open', publication)
		expect(setActive).toHaveBeenCalledWith('publication', publication)
		expect(setModal).toHaveBeenCalledWith('viewObject')

		page.vm.$emit('edit-open', component)
		expect(setActive).toHaveBeenCalledWith('publication', component)
		expect(setModal).toHaveBeenCalledTimes(2)

		page.vm.$emit('edit-open', slugRow)
		expect(page.vm.formDialogItem).toEqual(slugRow)
		expect(setModal).toHaveBeenCalledTimes(2)
		expect(router.push).not.toHaveBeenCalled()
	})

	it('opens the create publication modal from the add button', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173])]
		const setActive = jest
			.spyOn(objectStore, 'setActiveObject')
			.mockImplementation(() => {})
		const setModal = jest
			.spyOn(navigationStore, 'setModal')
			.mockImplementation(() => {})
		const { wrapper } = mountPage()
		await flushPromises()

		indexPage(wrapper).vm.$emit('add')

		expect(setActive).toHaveBeenCalledWith('publication', null)
		expect(setModal).toHaveBeenCalledWith('viewObject')
	})

	it.each([
		['the publication pair', 'woo', [173]],
		['another schema as its first pair', 'code', [184, 185]],
	])(
		'names the add button like the dashboard on a catalog with %s',
		async (_, slug, schemas) => {
			objectStore.menuCatalogs = [catalog(slug, [19], schemas)]
			const { wrapper } = mountPage({ slug })
			await flushPromises()

			expect(indexPage(wrapper).vm.$attrs.addLabel).toBe('New Publication')
		},
	)

	it('discards a lookup that resolves after a slug switch', async () => {
		let releaseLookup
		lookup.mockReturnValue(
			new Promise((resolve) => {
				releaseLookup = resolve
			}),
		)
		const { wrapper } = mountPage({ slug: 'old' })
		await flushPromises()
		expect(lookup).toHaveBeenCalledWith('old')

		objectStore.menuCatalogs = [catalog('code', [19], [184])]
		await wrapper.setProps({ catalogSlug: 'code' })
		await flushPromises()
		releaseLookup(catalog('old', [19], [173]))
		await flushPromises()

		expect(wrapper.vm.lookedUpCatalog).toBeNull()
		expect(indexPage(wrapper).props('schema')).toBe('184')
		expect(indexPage(wrapper).vm.$.vnode.key).toBe('code:19:184')
	})
	describe('selection bar actions', () => {
		const bulkActions = [
			{
				id: 'lock',
				label: 'Lock',
				handler: 'openSelectionDialog',
				props: { dialog: 'massLockObjects' },
			},
			{ id: 'export', label: 'Export', handler: 'emit' },
		]
		const row = (id) => ({ id, '@self': { id, register: 19, schema: 173 } })

		afterEach(() => {
			navigationStore.setModal(false)
			navigationStore.setDialog(false)
		})

		it('calls a named handler with the selected rows and the action props', async () => {
			objectStore.menuCatalogs = [catalog('woo', [19], [173])]
			const openSelectionDialog = jest.fn(() => true)
			const { wrapper } = mountPage({
				publicationPairConfig: { bulkActions },
				handlers: { openSelectionDialog },
			})
			await flushPromises()

			const page = indexPage(wrapper)
			page.vm.selectedObjects = [row('a'), row('b'), row('c')]
			const [lock, exportAction] = page.vm.$attrs.bulkActions
			expect(exportAction).toEqual(bulkActions[1])
			expect(typeof lock.handler).toBe('function')

			lock.handler({ actionId: 'lock', selectedIds: ['a', 'c'], count: 2 })

			expect(openSelectionDialog).toHaveBeenCalledWith({
				actionId: 'lock',
				selectedIds: ['a', 'c'],
				count: 2,
				objects: [row('a'), row('c')],
				props: { dialog: 'massLockObjects' },
			})
		})

		it('reloads the list and clears the selection when the opened dialog closes', async () => {
			objectStore.menuCatalogs = [catalog('woo', [19], [173])]
			const openSelectionDialog = jest.fn(() => {
				navigationStore.setDialog('massLockObjects')
				return true
			})
			const { wrapper } = mountPage({
				publicationPairConfig: { bulkActions },
				handlers: { openSelectionDialog },
			})
			await flushPromises()

			const page = indexPage(wrapper)
			page.vm.selectedObjects = [row('a')]
			page.vm.$attrs.bulkActions[0].handler({ selectedIds: ['a'], count: 1 })
			await flushPromises()
			expect(page.vm.refreshCount).toBe(0)

			navigationStore.setDialog(false)
			await flushPromises()

			expect(page.vm.refreshCount).toBe(1)
			expect(page.vm.selectedObjects).toEqual([])
		})

		it('does not reload after a handler that opened nothing', async () => {
			objectStore.menuCatalogs = [catalog('woo', [19], [173])]
			const { wrapper } = mountPage({
				publicationPairConfig: { bulkActions },
				handlers: { openSelectionDialog: jest.fn(() => false) },
			})
			await flushPromises()

			const page = indexPage(wrapper)
			page.vm.$attrs.bulkActions[0].handler({ selectedIds: [], count: 0 })
			navigationStore.setDialog('massValidateObjects')
			await flushPromises()
			navigationStore.setDialog(false)
			await flushPromises()

			expect(page.vm.refreshCount).toBe(0)
		})

		it('hides the selection actions when the page has no delete action', async () => {
			objectStore.menuCatalogs = [catalog('woo', [19], [173])]
			const { wrapper } = mountPage({
				publicationPairConfig: { bulkActions },
				actionToggles: { selectable: true, showDeleteAction: false },
				handlers: { openSelectionDialog: jest.fn() },
			})
			await flushPromises()

			expect(indexPage(wrapper).vm.$attrs.bulkActions).toEqual([])
		})

		it("keeps an action's menu flag when it binds the handler", async () => {
			objectStore.menuCatalogs = [catalog('woo', [19], [173])]
			const { wrapper } = mountPage({
				publicationPairConfig: {
					bulkActions: [{ ...bulkActions[0], menu: true }],
				},
				handlers: { openSelectionDialog: jest.fn() },
			})
			await flushPromises()

			const [lock] = indexPage(wrapper).vm.$attrs.bulkActions
			expect(typeof lock.handler).toBe('function')
			expect(lock.menu).toBe(true)
		})

		it('binds the selection actions of a catalog without the publication pair', async () => {
			objectStore.menuCatalogs = [catalog('woo', [19], [184])]
			const openSelectionDialog = jest.fn(() => true)
			const { wrapper } = mountPage({
				otherPairConfig: { bulkActions },
				handlers: { openSelectionDialog },
			})
			await flushPromises()

			const page = indexPage(wrapper)
			const other = {
				id: 'a',
				'@self': { id: 'a', register: 19, schema: 184 },
			}
			page.vm.selectedObjects = [other]
			page.vm.$attrs.bulkActions[0].handler({ selectedIds: ['a'], count: 1 })

			expect(openSelectionDialog).toHaveBeenCalledWith(
				expect.objectContaining({
					objects: [other],
					props: { dialog: 'massLockObjects' },
				}),
			)
		})

		it('offers Publish and Depublish in the manifest for every catalog', () => {
			const manifest = require('../../manifest.json')
			const config = manifest.pages.find((p) => p.id === 'Publications').config
			const ids = (actions) =>
				actions
					.filter(
						(action) =>
							typeof action === 'object'
							&& action.handler === 'openSelectionDialog'
							&& action.props?.dialog?.match(
								/^mass(De)?publishObjects$/i,
							),
					)
					.map((action) => action.id)

			expect(ids(config.otherPairConfig.bulkActions)).toEqual([
				'publish',
				'depublish',
			])
			expect(ids(config.otherPairConfig.actions)).toEqual([
				'publish',
				'depublish',
			])
			expect(ids(config.publicationPairConfig.actions)).toEqual([
				'publish',
				'depublish',
			])
		})

		it('puts Lock, Unlock, Validate, Merge and Migrate under More in the manifest', () => {
			const manifest = require('../../manifest.json')
			const config = manifest.pages.find((p) => p.id === 'Publications').config
			const underMore = config.publicationPairConfig.bulkActions
				.filter((action) => action.menu === true)
				.map((action) => action.id)
			const asButtons = config.publicationPairConfig.bulkActions
				.filter((action) => action.menu !== true)
				.map((action) => action.id)

			expect(underMore).toEqual([
				'lock',
				'unlock',
				'validate',
				'merge',
				'migrate',
			])
			expect(asButtons).toEqual(['publish', 'depublish'])
		})
	})

	describe('publish and depublish row actions', () => {
		const actions = [
			'builtin:view',
			{
				id: 'publish',
				handler: 'openSelectionDialog',
				props: { dialog: 'massPublishObjects' },
			},
			{
				id: 'depublish',
				handler: 'openSelectionDialog',
				props: { dialog: 'massDepublishObjects' },
			},
		]
		/**
		 * A row of schema 184, whose schema has Dutch date properties.
		 *
		 * @param {object} dates Its date properties.
		 * @return {object} The row.
		 */
		const woo = (dates = {}) => ({
			id: 'w1',
			...dates,
			'@self': { id: 'w1', register: 19, schema: 184 },
		})

		beforeEach(() => {
			objectStore.settings = {
				availableRegisters: [
					{
						id: 19,
						schemas: [
							{
								id: 184,
								properties: {
									publicatiedatum: {},
									depublicatiedatum: {},
								},
							},
						],
					},
				],
			}
		})

		afterEach(() => {
			objectStore.settings = null
			navigationStore.setDialog(false)
		})

		it('shows Publish on a row not yet published and Depublish on a published one, of any schema', async () => {
			objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
			const { wrapper } = mountPage({
				publicationPairConfig: { actions },
				handlers: { openSelectionDialog: jest.fn() },
			})
			await flushPromises()

			const [, publish, depublish] = indexPage(wrapper).vm.$attrs.actions
			const concept = woo()
			const live = woo({ publicatiedatum: '2020-01-01' })
			expect([publish.visible(concept), depublish.visible(concept)]).toEqual([
				true,
				false,
			])
			expect([publish.visible(live), depublish.visible(live)]).toEqual([
				false,
				true,
			])
		})

		it('offers Publish and Depublish in the selection bar only for a selected row they apply to', async () => {
			objectStore.menuCatalogs = [catalog('woo', [19], [184])]
			objectStore.settings.availableRegisters[0].schemas.push({
				id: 185,
				properties: { publicatiedatum: {} },
			})
			const { wrapper } = mountPage({
				otherPairConfig: { bulkActions: actions.slice(1) },
				handlers: { openSelectionDialog: jest.fn() },
			})
			await flushPromises()

			const page = indexPage(wrapper)
			const offered = async (rows) => {
				page.vm.selectedObjects = rows
				page.vm.$emit(
					'select',
					rows.map((row) => row.id),
				)
				await flushPromises()
				return page.vm.$attrs.bulkActions.map((action) => action.id)
			}
			const noEnd = (dates) => ({
				...woo(dates),
				id: 'n1',
				'@self': { id: 'n1', register: 19, schema: 185 },
			})

			expect(await offered([])).toEqual([])
			expect(await offered([woo()])).toEqual(['publish'])
			expect(await offered([woo({ publicatiedatum: '2020-01-01' })])).toEqual([
				'depublish',
			])
			expect(
				await offered([noEnd({ publicatiedatum: '2020-01-01' })]),
			).toEqual([])
			expect(
				await offered([
					noEnd(),
					woo({ id: 'w3', publicatiedatum: '2020-01-01' }),
				]),
			).toEqual(['publish', 'depublish'])
		})

		it('opens a dialog on its row only for openSelectionDialog, so another handler with a modal stays a publication action', async () => {
			objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
			const openPublicationModal = jest.fn()
			const { wrapper } = mountPage({
				publicationPairConfig: {
					actions: [
						{
							id: 'other',
							label: 'Other',
							handler: 'openPublicationModal',
							props: { modal: 'somePublicationModal' },
						},
					],
				},
				handlers: { openPublicationModal, openSelectionDialog: jest.fn() },
			})
			await flushPromises()

			const [other] = indexPage(wrapper).vm.$attrs.actions
			expect(other.handler).toBe('openPublicationModal')
			expect(other.visible(woo())).toBe(false)
			expect(
				other.visible({ id: 'p1', '@self': { register: 19, schema: 173 } }),
			).toBe(true)
		})

		it('follows the selected rows as the list reloads them, without a new selection', async () => {
			objectStore.menuCatalogs = [catalog('woo', [19], [184])]
			const { wrapper } = mountPage({
				otherPairConfig: { bulkActions: actions.slice(1) },
				handlers: { openSelectionDialog: jest.fn() },
			})
			await flushPromises()

			const page = indexPage(wrapper)
			const live = woo({ publicatiedatum: '2020-01-01' })
			page.vm.selectedObjects = [live]
			page.vm.$emit('select', [live.id])
			await flushPromises()
			expect(page.vm.$attrs.bulkActions.map((action) => action.id)).toEqual([
				'depublish',
			])

			page.vm.selectedObjects = [{ ...live, depublicatiedatum: '2020-02-01' }]
			await flushPromises()
			expect(page.vm.$attrs.bulkActions.map((action) => action.id)).toEqual([
				'publish',
			])

			page.vm.selectedObjects = []
			await flushPromises()
			expect(page.vm.$attrs.bulkActions.map((action) => action.id)).toEqual([])
		})

		it('opens the dialog on its own row and reloads the list when it closes, keeping the selection', async () => {
			objectStore.menuCatalogs = [catalog('woo', [19], [184])]
			const openSelectionDialog = jest.fn(() => {
				navigationStore.setDialog('massDepublishObjects')
				return true
			})
			const { wrapper } = mountPage({
				otherPairConfig: { actions },
				handlers: { openSelectionDialog },
			})
			await flushPromises()

			const page = indexPage(wrapper)
			const selected = woo({ id: 'w2' })
			page.vm.selectedObjects = [selected]
			const row = woo({ publicatiedatum: '2020-01-01' })
			page.vm.$attrs.actions[2].handler(row)

			expect(openSelectionDialog).toHaveBeenCalledWith({
				objects: [row],
				props: { dialog: 'massDepublishObjects' },
			})
			await flushPromises()
			navigationStore.setDialog(false)
			await flushPromises()

			expect(page.vm.refreshCount).toBe(1)
			expect(page.vm.selectedObjects).toEqual([selected])
		})
	})

	describe('the single-delete dialog', () => {
		const deleteDialog = {
			title: 'Delete publication',
			message: 'Do you want to delete "{name}"? This action cannot be undone.',
			description:
				'The publication and its attachments disappear from the public page and from the Woo sitemap. Archiving keeps them for the retention term instead.',
		}
		const publication = { id: 'p1', '@self': { register: 19, schema: 173 } }
		const publiccode = { id: 'c1', '@self': { register: 19, schema: 184 } }

		it('words the dialog for a publication and keeps the generic dialog for another schema', async () => {
			objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
			const { wrapper } = mountPage({
				publicationPairConfig: { deleteDialog },
			})
			await flushPromises()
			const page = indexPage(wrapper)

			// Nothing is being deleted yet: the library's own words.
			expect(page.vm.$attrs.deleteDialog).toBeNull()

			page.vm.actionTargetItem = publication
			await flushPromises()
			expect(indexPage(wrapper).vm.$attrs.deleteDialog).toEqual(deleteDialog)

			page.vm.actionTargetItem = publiccode
			await flushPromises()
			expect(indexPage(wrapper).vm.$attrs.deleteDialog).toBeNull()
		})

		it('follows the new index page after the catalog changes', async () => {
			objectStore.menuCatalogs = [
				catalog('woo', [19], [173, 184]),
				catalog('other', [19], [173]),
			]
			const { wrapper } = mountPage({
				publicationPairConfig: { deleteDialog },
			})
			await flushPromises()
			await wrapper.setProps({ catalogSlug: 'other' })
			await flushPromises()

			indexPage(wrapper).vm.actionTargetItem = publication
			await flushPromises()
			expect(indexPage(wrapper).vm.$attrs.deleteDialog).toEqual(deleteDialog)
		})

		it('gives a catalog without the publication pair no publication words', async () => {
			objectStore.menuCatalogs = [catalog('code', [19], [184])]
			const { wrapper } = mountPage({
				slug: 'code',
				publicationPairConfig: { deleteDialog },
			})
			await flushPromises()
			const page = indexPage(wrapper)
			page.vm.actionTargetItem = publiccode
			await flushPromises()

			expect(indexPage(wrapper).vm.$attrs.deleteDialog).toBeUndefined()
		})

		it('sets the publication words on the manifest publication pair only', () => {
			const manifest = require('../../manifest.json')
			const config = manifest.pages.find((p) => p.id === 'Publications').config
			expect(config.publicationPairConfig.deleteDialog).toEqual(deleteDialog)
			expect(config.otherPairConfig?.deleteDialog).toBeUndefined()
			expect(config.deleteDialog).toBeUndefined()
		})
	})
})
