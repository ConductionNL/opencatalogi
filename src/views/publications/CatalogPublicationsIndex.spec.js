/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for `CatalogPublicationsIndex.vue`: the catalog it resolves
 * from the slug, the pair and endpoint it hands CnIndexPage, and where a row
 * of each schema opens.
 */

import { ICON_MAP } from '@conduction/nextcloud-vue'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { h, reactive } from 'vue'
import CatalogPublicationsIndex from './CatalogPublicationsIndex.vue'
import manifest from '../../manifest.json'
import { navigationStore, objectStore } from '../../store/store.js'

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

/** The question mark the library's CnIcon draws for a name it does not know. */
const UnknownIcon = {
	render: () => h('span', { class: 'help-circle-outline-icon' }),
}

/**
 * A row's icon cell as CnDataTable 2.129.0 renders it: the icon the name resolves to, for every row.
 *
 * @param {string} name The icon name rowIcon gives the row.
 * @return {object} The mounted cell.
 */
function iconCell(name) {
	const icon = ICON_MAP[name] || UnknownIcon
	return mount({
		render: () =>
			h('table', [
				h('tr', [
					h('td', { class: 'cn-table-col--icon' }, [
						h(icon, { size: 20 }),
					]),
				]),
			]),
	})
}

// A page left mounted would react to the next test's menu list.
enableAutoUnmount(afterEach)

describe('CatalogPublicationsIndex', () => {
	let walk
	let lookup

	beforeEach(() => {
		objectStore.menuCatalogs = []
		// Register 19: schema 173 declares publication dates, so its rows have a status; schema 184 declares none.
		// The status follows the dates alone, whatever the schema.
		objectStore.settings = {
			availableRegisters: [
				{
					id: 19,
					schemas: [
						{
							id: 173,
							properties: {
								title: {},
								publicationDate: {},
								depublicationDate: {},
							},
						},
						{ id: 184, properties: { titel: {} } },
					],
				},
			],
		}
		walk = jest.spyOn(objectStore, 'fetchMenuCatalogs').mockResolvedValue()
		lookup = jest
			.spyOn(objectStore, 'fetchMenuCatalogBySlug')
			.mockResolvedValue(null)
		global.fetch = jest.fn(() => Promise.resolve({ ok: false }))
	})

	afterEach(() => {
		jest.restoreAllMocks()
		delete global.fetch
		objectStore.settings = null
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

	it('leaves a row click to select the row, with no row opening a page', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const { wrapper } = mountPage()
		await flushPromises()

		// Without rowClickToView, CnIndexPage selects a row on a selectable page when it is clicked.
		const page = indexPage(wrapper)
		expect(page.props('rowClickToView')).toBe(false)
		expect(page.props('viewTo')).toBeNull()
		expect(page.vm.$.vnode.props).not.toHaveProperty('onRowClick')
		expect(page.vm.$.vnode.props).not.toHaveProperty('onRowAuxClick')
		expect(page.vm.$attrs.selectable).toBe(true)
	})

	it('labels the Status filter in the user language and leaves the other columns alone', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173])]
		const columns = [
			{ key: '@self.name', label: 'Name', filterField: '@self.name' },
			{
				key: 'status',
				label: 'Status',
				filterField: '_status',
				enum: ['concept', 'scheduled', 'published', 'depublished'],
			},
		]
		const { wrapper } = mountPage({ publicationPairConfig: { columns } })
		await flushPromises()

		const [nameColumn, statusColumn] = indexPage(wrapper).vm.$attrs.columns
		expect(nameColumn).toMatchObject(columns[0])
		expect(nameColumn).not.toHaveProperty('enumLabels')
		expect(statusColumn.enumLabels).toEqual({
			concept: 'Concept',
			scheduled: 'Scheduled',
			published: 'Published',
			depublished: 'Depublished',
			invalid: 'Never goes live',
		})
		// Each status's option shows the icon its rows show.
		expect(statusColumn.enumIcons).toEqual({
			concept: { variant: 'warning', icon: 'Pencil' },
			scheduled: { variant: 'info', icon: 'CalendarClock' },
			published: { variant: 'success', icon: 'ListBoxOutline' },
			depublished: { variant: 'error', icon: 'AlertOutline' },
			invalid: { variant: 'error', icon: 'AlertCircleOutline' },
		})
		expect(statusColumn.enum).toEqual(columns[1].enum)
		// The date range is for the statuses that have a date, not Concept or Never goes live.
		expect(statusColumn.filterRange).toMatchObject({
			key: '_statusDate',
			for: ['scheduled', 'published', 'depublished'],
		})
	})

	it('names the date range in the Status chip', () => {
		const range = { range: { key: '_statusDate' } }
		const summary = (state) =>
			CatalogPublicationsIndex.methods.filterSummary.call(
				{ rangeSummary: CatalogPublicationsIndex.methods.rangeSummary },
				{
					kind: 'enum',
					options: [{ value: 'published', label: 'Published' }],
					...range,
				},
				state,
			)

		expect(summary({ values: ['published'], from: '2025-01-01', to: '' })).toBe(
			'Published, from 2025-01-01',
		)
		expect(summary({ values: ['published'], from: '', to: '' })).toBe(
			'Published',
		)
	})

	describe('the active filters above the list', () => {
		const status = {
			key: 'status',
			label: 'Status',
			filterField: '_status',
			enum: ['concept', 'published'],
			enumLabels: { concept: 'Concept', published: 'Published' },
		}
		const name = { key: '@self.name', label: 'Name', filterField: '@self.name' }

		/**
		 * The page's `this` with an index page holding these filters, without mounting it.
		 *
		 * @param {object} filters The index page's active filters.
		 * @param {string} [search] Its search term.
		 * @return {object} The context.
		 */
		function context(filters, search = '') {
			const index = {
				effectiveActiveFilters: filters,
				effectiveSchema: {
					properties: { titel: { type: 'string', title: 'Titel' } },
				},
				effectiveSearchValue: search,
				renderedColumns: [name, status],
				onColumnFilterEvent: jest.fn(),
				onSearchEvent: jest.fn(),
				onClearFilters: jest.fn(),
			}
			const self = { $refs: { index }, indexProps: { columns: [] } }
			for (const method of [
				'activeFilterChips',
				'columnFilterChips',
				'filterChip',
				'filterKeyLabel',
				'filterSummary',
				'removeFilterChip',
				'clearAllFilters',
				'emptyStateName',
				'emptyStateDescription',
			]) {
				self[method] = CatalogPublicationsIndex.methods[method].bind(self)
			}
			return self
		}

		it('shows every filter, a column filter, one on a column not shown, and the search term', () => {
			const page = context(
				{
					'@self[name][like]': ['zzzz'],
					_status: ['published'],
					'titel[like]': ['sssss'],
				},
				'golfslag',
			)

			expect(page.activeFilterChips().map((chip) => chip.text)).toEqual([
				'Name: zzzz',
				'Status: Published',
				'Titel: sssss',
				'Search: golfslag',
			])
			expect(page.emptyStateName()).toBe('No publications match these filters')
			expect(page.emptyStateDescription()).not.toBe('')
		})

		it('removes one filter at a time, whichever kind it is', () => {
			const page = context(
				{ '@self[name][like]': ['zzzz'], 'titel[like]': ['sssss'] },
				'golfslag',
			)
			const [nameChip, titelChip, searchChip] = page.activeFilterChips()

			page.removeFilterChip(nameChip)
			page.removeFilterChip(titelChip)
			page.removeFilterChip(searchChip)

			const remove = page.$refs.index.onColumnFilterEvent
			expect(remove).toHaveBeenCalledWith({
				key: '@self.name',
				params: { '@self[name][like]': [] },
			})
			expect(remove).toHaveBeenCalledWith({
				key: 'titel[like]',
				params: { 'titel[like]': [] },
			})
			expect(page.$refs.index.onSearchEvent).toHaveBeenCalledWith('')
		})

		it('clears every filter at once', () => {
			const page = context({ _status: ['concept'] })

			page.clearAllFilters()

			expect(page.$refs.index.onClearFilters).toHaveBeenCalled()
		})

		it('shows nothing, and the plain empty text, when no filter is set', () => {
			const page = context({ 'titel[like]': [] })

			expect(page.activeFilterChips()).toEqual([])
			expect(page.emptyStateName()).toBe('No publications found')
			expect(page.emptyStateDescription()).toBe('')
		})
	})

	it('offers no View action, since Edit opens the same object modal', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const { wrapper } = mountPage()
		await flushPromises()

		expect(indexPage(wrapper).vm.$.vnode.props).not.toHaveProperty('onView')

		const config = manifest.pages.find(
			(page) => page.id === 'Publications',
		).config
		expect(config.actionToggles.showViewAction).toBe(false)
		for (const pair of ['publicationPairConfig', 'otherPairConfig']) {
			expect(config[pair].actions).not.toContain('builtin:view')
		}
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
		expect(
			cardAccent({ '@self': self, publicationDate: '2020-01-01' }),
		).toMatchObject({ variant: 'success', icon: 'ListBoxOutline' })
		expect(
			cardAccent({
				'@self': self,
				publicationDate: '2020-01-01',
				depublicationDate: '2021-01-01',
			}),
		).toMatchObject({ variant: 'error', icon: 'AlertOutline' })
		expect(cardAccent({ '@self': self })).toMatchObject({
			variant: 'warning',
			icon: 'Pencil',
		})
		expect(
			cardAccent({ '@self': self, publicationDate: '2999-01-01' }),
		).toMatchObject({ variant: 'info', icon: 'CalendarClock' })
		expect(
			cardAccent({
				'@self': self,
				publicationDate: '2999-01-02',
				depublicationDate: '2999-01-01',
			}),
		).toMatchObject({ variant: 'error', icon: 'AlertCircleOutline' })
		expect(
			cardAccent({
				'@self': { register: 19, schema: 184 },
				publicationDate: '2020-01-01',
			}),
		).toBeNull()
	})

	describe('the cards', () => {
		const columns = [
			{ key: '@self.name', label: 'Name' },
			{ key: 'status', label: 'Status', filterField: '_status' },
			{ key: '@self.files', label: 'Files' },
			{ key: '@self.updated', label: 'Updated' },
			'kenmerk',
		]
		const publication = {
			id: 'a',
			'@self': {
				register: 19,
				schema: 173,
				name: 'Besluit op een Woo-verzoek',
				files: [1, 2],
				updated: '2026-01-02T10:00:00+00:00',
			},
			title: 'Not the name',
			publicationDate: '2020-01-01',
			kenmerk: 'WOO-2026-0001',
		}

		/**
		 * Mount the page with the given columns, and draw the card it hands CnIndexPage for a row.
		 *
		 * @param {object} row The card's row.
		 * @param {Array<object|string>} [pageColumns] The page's columns.
		 * @return {Promise<{wrapper: object, card: object}>} The page and the card.
		 */
		async function drawCard(row, pageColumns = columns) {
			objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
			const { wrapper } = mountPage({
				publicationPairConfig: { columns: pageColumns },
			})
			await flushPromises()
			const page = indexPage(wrapper)
			const card = mount({
				render: () => page.vm.$slots.card({ object: row, selected: false }),
			})
			return { wrapper, card }
		}

		it('titles a card with the title column and lists the other columns, in order, as the table reads them', async () => {
			const { card } = await drawCard(publication)

			expect(card.find('.cn-object-card__title').text()).toBe(
				'Besluit op een Woo-verzoek',
			)
			expect(
				card
					.findAll('.catalog-publications__card-fact-label')
					.map((label) => label.text()),
			).toEqual(['Status', 'Files', 'Updated', 'kenmerk'])
			const facts = card
				.findAll('.catalog-publications__card-fact')
				.map((fact) => fact.text())
			expect(facts[0]).toMatch(/^Status\s*Published on /)
			expect(facts[1]).toBe('Files')
			expect(
				card.findComponent({ name: 'NcCounterBubble' }).vm.$attrs.count,
			).toBe(2)
			expect(facts[2]).toMatch(/^Updated/)
			expect(facts[2]).toContain(
				new Date('2026-01-02T10:00:00+00:00').toLocaleString(),
			)
			expect(facts[3]).toMatch(/^kenmerk\s*WOO-2026-0001$/)
		})

		it("draws another schema's row from its own fields, with no status line", async () => {
			const { card } = await drawCard({
				id: 'b',
				'@self': { register: 19, schema: 184, name: 'Component' },
				kenmerk: 'C-1',
			})

			expect(card.find('.cn-object-card__title').text()).toBe('Component')
			expect(card.text()).not.toMatch(/Published on|Concept/)
			expect(card.text()).toContain('C-1')
		})

		it('takes the link column for the title, and follows the columns the page shows', async () => {
			const { card } = await drawCard(publication, [
				'kenmerk',
				{ key: '@self.name', label: 'Name', link: true },
				{ key: '__internal', label: 'Hidden' },
			])

			expect(card.find('.cn-object-card__title').text()).toBe(
				'Besluit op een Woo-verzoek',
			)
			expect(
				card
					.findAll('.catalog-publications__card-fact-label')
					.map((label) => label.text()),
			).toEqual(['kenmerk'])
		})

		it('marks the card of a publication that never goes live, as its row, and not a depublished one', async () => {
			const neverLive = await drawCard({
				...publication,
				publicationDate: '2999-01-02',
				depublicationDate: '2999-01-01',
			})
			const depublished = await drawCard({
				...publication,
				depublicationDate: '2021-01-01',
			})

			expect(neverLive.card.find('.cn-object-card').classes()).toContain(
				'publication-row--never-live',
			)
			expect(depublished.card.find('.cn-object-card').classes()).not.toContain(
				'publication-row--never-live',
			)
		})

		it('shows the full title on hover while the card cuts it off, and nothing while it fits', async () => {
			const { card } = await drawCard(publication)
			const heading = card.find('.cn-object-card__title')
			/**
			 * Lay the heading out at a width.
			 *
			 * @param {number} scrollWidth The width of its text.
			 * @param {number} clientWidth The width it is given.
			 */
			const layOut = (scrollWidth, clientWidth) => {
				Object.defineProperty(heading.element, 'scrollWidth', {
					value: scrollWidth,
					configurable: true,
				})
				Object.defineProperty(heading.element, 'clientWidth', {
					value: clientWidth,
					configurable: true,
				})
			}

			layOut(400, 200)
			await heading.trigger('mouseover')
			expect(heading.attributes('title')).toBe('Besluit op een Woo-verzoek')

			layOut(200, 200)
			await heading.trigger('mouseover')
			expect(heading.attributes('title')).toBeUndefined()
		})

		it('selects a card through the index page, as its row is, and leaves its click to that', async () => {
			const { wrapper } = await drawCard(publication)
			const page = indexPage(wrapper)
			const listeners = wrapper.vm.cardListeners(publication)

			expect(listeners).not.toHaveProperty('click')
			listeners.select()
			expect(page.vm.internalSelectedIds).toEqual(['a'])
			expect(page.emitted('select')).toEqual([[['a']]])
			listeners.select()
			expect(page.vm.internalSelectedIds).toEqual([])
		})
	})

	it('marks a publication row whose window never opens as an error', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const { wrapper } = mountPage()
		await flushPromises()

		const { rowClass } = indexPage(wrapper).vm.$attrs
		const self = { register: 19, schema: 173 }
		const neverOpens = {
			publicationDate: '2999-01-02',
			depublicationDate: '2999-01-01',
		}
		expect(rowClass({ '@self': self, ...neverOpens })).toBe(
			'publication-row--error publication-row--never-live',
		)
		expect(
			rowClass({
				'@self': self,
				publicationDate: '2999-01-01',
				depublicationDate: '2999-01-02',
			}),
		).toBe('publication-row--info')
		expect(
			rowClass({ '@self': { register: 19, schema: 184 }, ...neverOpens }),
		).toBe('')
	})

	describe('the day a status line shows', () => {
		const formatDay = (value) =>
			CatalogPublicationsIndex.methods.formatDay.call({}, value)

		it('shows a date-only value as the day it names, the moment the status reads, in any time zone', () => {
			// The status reads 2024-01-01 as its start in UTC; shown in UTC, it is that day wherever the user is.
			expect(formatDay('2024-01-01')).toBe(
				new Date(Date.UTC(2024, 0, 1)).toLocaleDateString(undefined, {
					timeZone: 'UTC',
				}),
			)
		})

		it('shows a date and time as the day it falls on where the user is, and anything else as it is', () => {
			const moment = '2024-06-15T12:00:00Z'

			expect(formatDay(moment)).toBe(new Date(moment).toLocaleDateString())
			expect(formatDay('soon')).toBe('soon')
			expect(formatDay('')).toBe('—')
		})
	})

	describe('the never-goes-live line in the title cell', () => {
		const LABEL =
			'Never goes live: the depublication date is on or before the publication date'
		const self = { register: 19, schema: 173 }
		const neverOpens = {
			'@self': self,
			publicationDate: '2999-01-02',
			depublicationDate: '2999-01-01',
		}
		const opens = {
			'@self': self,
			publicationDate: '2999-01-01',
			depublicationDate: '2999-01-02',
		}

		/**
		 * The attrs CnIndexPage gets for a publication column config.
		 *
		 * @param {object} publicationPairConfig The config.
		 * @return {Promise<object>} The attrs.
		 */
		async function attrsFor(publicationPairConfig) {
			objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
			const { wrapper } = mountPage({ publicationPairConfig })
			await flushPromises()
			return indexPage(wrapper).vm.$attrs
		}

		it('is the second line of an object title column', async () => {
			const updated = { key: '@self.updated', label: 'Updated' }
			const { columns } = await attrsFor({
				columns: [{ key: '@self.name', label: 'Name' }, updated],
			})

			expect(columns[0]).toMatchObject({ key: '@self.name', label: 'Name' })
			expect(columns[0].secondary(neverOpens)).toBe(LABEL)
			expect(columns[0].secondary(opens)).toBe('')
			expect(columns[1]).toEqual(updated)
		})

		it('goes on the link column when one is marked', async () => {
			const { columns } = await attrsFor({
				columns: ['status', { key: '@self.name', link: true }],
			})

			expect(columns[0]).toBe('status')
			expect(columns[1].secondary(neverOpens)).toBe(LABEL)
		})

		it('reaches a schema-key title column through columnOverrides', async () => {
			const { columns, columnOverrides } = await attrsFor({
				columns: ['title', 'status'],
				columnOverrides: { title: { width: '200px' } },
			})

			expect(columns).toEqual(['title', 'status'])
			expect(columnOverrides.title.width).toBe('200px')
			expect(columnOverrides.title.secondary(neverOpens)).toBe(LABEL)
			expect(columnOverrides.title.secondary(opens)).toBe('')
		})

		it('keeps the second line a column has of its own for other rows', async () => {
			const { columns } = await attrsFor({
				columns: [{ key: '@self.name', secondary: (row) => row.summary }],
			})

			expect(columns[0].secondary(neverOpens)).toBe(LABEL)
			expect(columns[0].secondary({ ...opens, summary: 'Notes' })).toBe(
				'Notes',
			)
		})
	})

	it('starts each publication row with its status icon, colored by status, and leaves other rows plain', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const { wrapper } = mountPage()
		await flushPromises()

		const { rowIcon, rowClass } = indexPage(wrapper).vm.$attrs
		const self = { register: 19, schema: 173 }
		const published = { '@self': self, publicationDate: '2020-01-01' }
		const depublished = { ...published, depublicationDate: '2021-01-01' }
		const scheduled = { '@self': self, publicationDate: '2999-01-01' }
		const concept = { '@self': self }
		const other = {
			'@self': { register: 19, schema: 184 },
			publicationDate: '2020-01-01',
		}

		expect(rowIcon(published)).toBe('ListBoxOutline')
		expect(rowClass(published)).toBe('publication-row--success')
		expect(rowIcon(depublished)).toBe('AlertOutline')
		expect(rowClass(depublished)).toBe('publication-row--error')
		expect(rowIcon(scheduled)).toBe('CalendarClock')
		expect(rowClass(scheduled)).toBe('publication-row--info')
		expect(rowIcon(concept)).toBe('Pencil')
		expect(rowClass(concept)).toBe('publication-row--warning')
		expect(rowClass(other)).toBe('')
	})

	it("draws no icon in the icon cell of another schema's row in a catalog with publications", async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const { wrapper } = mountPage()
		await flushPromises()

		const { rowIcon } = indexPage(wrapper).vm.$attrs
		const other = { '@self': { register: 19, schema: 184 } }

		expect(
			iconCell(rowIcon(other)).find('td.cn-table-col--icon').element.children,
		).toHaveLength(0)
	})

	it('gives a catalog without publications no icon column', async () => {
		objectStore.menuCatalogs = [catalog('code', [19], [184, 185])]
		const { wrapper } = mountPage({ slug: 'code' })
		await flushPromises()

		expect(indexPage(wrapper).vm.$attrs.rowIcon).toBeNull()
	})

	describe('a catalog that files its publications per schema, under the Dutch date names', () => {
		const dated = { register: 2, schema: 20 }
		const undated = { register: 2, schema: 21 }

		beforeEach(() => {
			objectStore.settings = {
				availableRegisters: [
					{
						id: 2,
						schemas: [
							{
								id: 20,
								properties: {
									publicatiedatum: {},
									depublicatiedatum: {},
								},
							},
							{ id: 21, properties: { title: {} } },
						],
					},
				],
			}
			objectStore.menuCatalogs = [catalog('woo', [2], [20, 21])]
		})

		afterEach(() => {
			objectStore.settings = null
		})

		it('starts each row of a dated schema with its status icon, read from the Dutch dates', async () => {
			const { wrapper } = mountPage()
			await flushPromises()

			const { rowIcon, rowClass } = indexPage(wrapper).vm.$attrs
			const published = { '@self': dated, publicatiedatum: '2020-01-01' }

			expect(rowIcon(published)).toBe('ListBoxOutline')
			expect(rowClass(published)).toBe('publication-row--success')
			expect(rowIcon({ ...published, depublicatiedatum: '2021-01-01' })).toBe(
				'AlertOutline',
			)
			expect(rowIcon({ '@self': dated, publicatiedatum: '2999-01-01' })).toBe(
				'CalendarClock',
			)
			expect(rowIcon({ '@self': dated })).toBe('Pencil')
		})

		it('leaves a row of a schema without a publication date plain', async () => {
			const { wrapper } = mountPage()
			await flushPromises()

			const { rowIcon, rowClass } = indexPage(wrapper).vm.$attrs
			const other = { '@self': undated, publicatiedatum: '2020-01-01' }

			expect(rowIcon(other)).toBe('PublicationRowNoStatus')
			expect(rowClass(other)).toBe('')
		})

		it('reads a schema that declares both namings under the English one, as the Status filter does', async () => {
			objectStore.settings.availableRegisters[0].schemas.push({
				id: 22,
				properties: {
					publicationDate: {},
					publicatiedatum: {},
					depublicatiedatum: {},
				},
			})
			const { wrapper } = mountPage()
			await flushPromises()

			const row = {
				'@self': { register: 2, schema: 22 },
				publicationDate: null,
				publicatiedatum: '2020-01-01',
				depublicatiedatum: '2020-02-01',
			}

			// The English publication date is read, not the Dutch one, and the Dutch depublication date: without that, a concept.
			expect(wrapper.vm.statusLine(row)).toMatch(/^Depublished on /)
			expect(wrapper.vm.statusLine({ ...row, depublicatiedatum: null })).toBe(
				'Concept',
			)
		})

		it('marks a dated row whose window never opens', async () => {
			const { wrapper } = mountPage({
				otherPairConfig: { columns: [{ key: '@self.name', label: 'Name' }] },
			})
			await flushPromises()

			const { rowClass, columns } = indexPage(wrapper).vm.$attrs
			const neverOpens = {
				'@self': dated,
				publicatiedatum: '2999-01-02',
				depublicatiedatum: '2999-01-01',
			}

			expect(rowClass(neverOpens)).toBe(
				'publication-row--error publication-row--never-live',
			)
			expect(columns[0].secondary(neverOpens)).toBe(
				'Never goes live: the depublication date is on or before the publication date',
			)
		})

		describe('table layout', () => {
			const layoutConfigs = {
				publicationPairConfig: {
					columns: [
						{ key: '@self.name', label: 'Name' },
						{ key: 'status', label: 'Status' },
						{ key: '@self.files', label: 'Files' },
						{ key: '@self.updated', label: 'Updated' },
					],
					actions: [
						'builtin:view',
						{ id: 'file-list', label: 'File list' },
					],
				},
				otherPairConfig: {
					columns: [
						{ key: '@self.name', label: 'Name' },
						{ key: '@self.summary', label: 'Summary' },
						{ key: '@self.updated', label: 'Updated' },
					],
					actions: ['builtin:view'],
				},
			}
			const publicationColumns = [
				'@self.name',
				'status',
				'@self.files',
				'@self.updated',
			]
			const simpleColumns = ['@self.name', '@self.summary', '@self.updated']

			/**
			 * The column keys and actions the page hands CnIndexPage.
			 *
			 * @return {Promise<{columns: Array<string>, actions: Array}>} What the page shows.
			 */
			async function shown() {
				const { wrapper } = mountPage(layoutConfigs)
				await flushPromises()
				const { columns, actions } = indexPage(wrapper).vm.$attrs
				return { columns: columns.map((column) => column.key), actions }
			}

			it('lists a dated catalog without a layout with the publication columns and keeps its own actions', async () => {
				const { columns, actions } = await shown()

				expect(columns).toEqual(publicationColumns)
				expect(actions).toEqual(['builtin:view'])
			})

			it('follows a dated catalog set to the simple layout', async () => {
				objectStore.menuCatalogs = [
					{ ...catalog('woo', [2], [20, 21]), tableLayout: 'simple' },
				]

				expect((await shown()).columns).toEqual(simpleColumns)
			})

			it('follows a catalog without publication dates set to the publications layout', async () => {
				objectStore.menuCatalogs = [
					{ ...catalog('woo', [2], [21]), tableLayout: 'publications' },
				]

				expect((await shown()).columns).toEqual(publicationColumns)
			})

			it('lists a catalog without publication dates and without a layout simply', async () => {
				objectStore.menuCatalogs = [catalog('woo', [2], [21])]

				expect((await shown()).columns).toEqual(simpleColumns)
			})
		})
	})

	it('uses the first pair, with the other-pair config, for a catalog without the publication pair', async () => {
		objectStore.menuCatalogs = [catalog('code', [19], [184])]
		const otherPairConfig = { columns: ['@self.name', '@self.summary'] }
		const { wrapper } = mountPage({
			slug: 'code',
			publicationPairConfig: { columns: ['title'] },
			otherPairConfig,
		})
		await flushPromises()

		const page = indexPage(wrapper)
		expect(page.props('schema')).toBe('184')
		expect(page.vm.$attrs.columns).toEqual(otherPairConfig.columns)
		expect(page.vm.$attrs.otherPairConfig).toBeUndefined()
	})

	it('keeps the other-pair config off a page whose pair is the publication pair', async () => {
		objectStore.menuCatalogs = [catalog('woo', [19], [173, 184])]
		const { wrapper } = mountPage({
			otherPairConfig: { columns: ['@self.summary'] },
		})
		await flushPromises()

		expect(indexPage(wrapper).vm.$attrs.columns).toBeUndefined()
	})

	it('passes the sidebar config through to the index page, with the Columns tab named Fields', async () => {
		objectStore.menuCatalogs = [catalog('code', [19], [184])]
		const sidebar = { enabled: true, showMetadata: true, search: { x: 1 } }
		const { wrapper } = mountPage({ slug: 'code', sidebar })
		await flushPromises()

		expect(indexPage(wrapper).vm.$attrs.sidebar).toEqual({
			...sidebar,
			search: { x: 1, columnsTabLabel: 'Fields' },
		})
	})

	describe('the Columns tab of a catalog of several schemas', () => {
		const sidebar = { enabled: true, showMetadata: true }
		const wooKeys = ['publicatiedatum', 'samenvatting', 'titel']

		/**
		 * The sidebar config the page hands CnIndexPage for a catalog over these schemas.
		 *
		 * @param {Array<number>} schemas The catalog's schema ids.
		 * @return {Promise<object>} The sidebar config.
		 */
		async function shownSidebar(schemas) {
			objectStore.menuCatalogs = [catalog('mixed', [19], schemas)]
			const { wrapper } = mountPage({ slug: 'mixed', sidebar })
			await flushPromises()
			return indexPage(wrapper).vm.$attrs.sidebar
		}

		/**
		 * A sidebar group as the keys it lists, under its id.
		 *
		 * @param {object} group The group.
		 * @return {Array} `[id, keys]`.
		 */
		const keysOf = (group) => [
			group.id,
			group.columns.map((column) => column.key),
		]

		beforeEach(() => {
			const woo = { titel: {}, publicatiedatum: {}, samenvatting: {} }
			objectStore.settings = {
				availableRegisters: [
					{
						id: 19,
						schemas: [
							{
								id: 173,
								title: 'Besluit',
								properties: { title: {}, publicationDate: {} },
							},
							{ id: 186, title: 'Woo-verzoeken', properties: woo },
							{ id: 188, title: 'Convenanten', properties: woo },
							{
								id: 190,
								title: 'Adviezen',
								properties: { ...woo, bedrag: {} },
							},
							{
								id: 192,
								title: 'Subsidieverplichtingen',
								properties: {
									...woo,
									bedrag: {},
									Categorie: {},
									bijlagen: { type: 'object' },
									intern: { visible: false },
								},
							},
						],
					},
				],
			}
		})

		afterEach(() => {
			objectStore.settings = null
		})

		it('lists the properties every schema has first, and no more when the schemas match', async () => {
			const shown = await shownSidebar([186, 188])

			expect(shown.columnGroups).toEqual([])
			expect(shown.search.propertiesGroupLabel).toBe('Shared by all schemas')
			expect(shown.search.schema.title).toBe('Woo-verzoeken')
			expect(Object.keys(shown.search.schema.properties).sort()).toEqual(
				wooKeys,
			)
		})

		it('lists what most schemas share before each schema of its own, wherever the page schema sits', async () => {
			const shown = await shownSidebar([186, 188, 190, 192, 173])

			// Publication shares nothing with the Woo schemas, so no property is in all five.
			expect(shown.search.schema.title).toBe('Besluit')
			expect(shown.search.schema.properties).toEqual({})
			expect(shown.columnGroups.map(keysOf)).toEqual([
				['shared-by-most', wooKeys],
				['schema-190', ['bedrag']],
				['schema-192', ['bedrag', 'Categorie']],
				['schema-173', ['publicationDate', 'title']],
			])
			expect(shown.columnGroups[0].label).toBe('Shared by most schemas')
			expect(shown.columnGroups[3].label).toBe('Besluit')
		})

		it('lists a property fewer schemas share under each schema that has it', async () => {
			const shown = await shownSidebar([186, 188, 190, 192])

			expect(Object.keys(shown.search.schema.properties).sort()).toEqual(
				wooKeys,
			)
			expect(shown.columnGroups.map(keysOf)).toEqual([
				['schema-190', ['bedrag']],
				['schema-192', ['bedrag', 'Categorie']],
			])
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
							&& /^mass(De)?publishObjects$/i.test(
								action.props?.dialog,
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

		it('binds only openSelectionDialog to a dialog on its row, and shows the other actions of the config on every row with a status', async () => {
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
			// A row of a dated schema has a status and the config's actions; a row of a schema without a publication date has neither.
			expect(other.visible(woo())).toBe(true)
			expect(
				other.visible({ id: 'p1', '@self': { register: 19, schema: 186 } }),
			).toBe(false)
		})

		it('follows the selected rows as the list reloads them, without a new selection', async () => {
			objectStore.menuCatalogs = [catalog('woo', [19], [184])]
			const { wrapper } = mountPage({
				otherPairConfig: { bulkActions: actions.slice(1) },
				handlers: { openSelectionDialog: jest.fn() },
			})
			await flushPromises()

			const page = indexPage(wrapper)
			const ids = () => page.vm.$attrs.bulkActions.map((action) => action.id)
			const live = woo({ publicatiedatum: '2020-01-01' })
			page.vm.selectedObjects = [live]
			page.vm.$emit('select', [live.id])
			await flushPromises()
			expect(ids()).toEqual(['depublish'])

			page.vm.selectedObjects = [{ ...live, depublicatiedatum: '2020-02-01' }]
			await flushPromises()
			expect(ids()).toEqual(['publish'])

			page.vm.selectedObjects = []
			await flushPromises()
			expect(ids()).toEqual([])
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
})
