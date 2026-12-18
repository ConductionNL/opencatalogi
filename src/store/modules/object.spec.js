/**
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
import { createPinia, setActivePinia } from 'pinia'
import { useObjectStore } from './object.js'

// @nextcloud/auth ships ESM that Jest does not transform; the store only
// reads the request token from it, so stub that boundary.
jest.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'tok' }))

/**
 * Mock settings response
 */
const mockSettings = {
	objectTypes: ['character', 'item', 'skill'],
	configuration: {
		character_source: 'openregister',
		character_schema: '105',
		character_register: '20',
		item_source: 'openregister',
		item_schema: '109',
		item_register: '20',
		skill_source: 'openregister',
		skill_schema: '110',
		skill_register: '20',
	},
}

/**
 * Mock collection response
 */
const mockCollection = {
	total: 2,
	page: 1,
	perPage: 10,
	results: [
		{ id: '1', name: 'Test 1' },
		{ id: '2', name: 'Test 2' },
	],
}

/**
 * Mock single object response
 */
const mockObject = {
	id: '1',
	name: 'Test Object',
	description: 'Test Description',
}

/**
 * Mock related data responses
 */
const mockRelatedData = {
	logs: {
		total: 1,
		page: 1,
		perPage: 10,
		results: [{ id: '1', action: 'create', timestamp: '2024-04-13T00:00:00Z' }],
	},
	uses: {
		total: 1,
		page: 1,
		perPage: 10,
		results: [
			{ id: '1', usedBy: 'character-1', timestamp: '2024-04-13T00:00:00Z' },
		],
	},
	used: {
		total: 1,
		page: 1,
		perPage: 10,
		results: [{ id: '1', usedIn: 'event-1', timestamp: '2024-04-13T00:00:00Z' }],
	},
	files: {
		total: 1,
		page: 1,
		perPage: 10,
		results: [{ id: '1', filename: 'test.pdf', size: 1024 }],
	},
}

// Mock fetch globally
global.fetch = jest.fn()

describe('ObjectStore', () => {
	let store

	beforeEach(() => {
		setActivePinia(createPinia())
		store = useObjectStore()
		// Reset fetch mock
		fetch.mockReset()
	})

	describe('Settings', () => {
		it('fetches settings successfully', async () => {
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockSettings),
			})

			await store.fetchSettings()

			expect(store.settings).toEqual(mockSettings)
			expect(store.objectTypes).toEqual(['character', 'item', 'skill'])
			expect(fetch).toHaveBeenCalledWith(
				'/index.php/apps/opencatalogi/api/settings?schemas=summary',
			)
		})

		it('reads the full schemas once on ensureFullSchemas and keeps reading them in full', async () => {
			const full = {
				...mockSettings,
				availableRegisters: [
					{
						id: 1,
						title: 'R',
						schemas: [
							{
								id: 7,
								title: 'Doc',
								properties: { title: { type: 'string' } },
							},
						],
					},
				],
			}
			fetch.mockResolvedValue({ ok: true, json: () => Promise.resolve(full) })

			await Promise.all([store.ensureFullSchemas(), store.ensureFullSchemas()])
			await store.ensureFullSchemas()

			expect(fetch).toHaveBeenCalledTimes(1)
			expect(fetch).toHaveBeenCalledWith(
				'/index.php/apps/opencatalogi/api/settings',
			)
			expect(store.fullSchemasLoaded).toBe(true)
			expect(store.availableSchemas[0].properties).toEqual({
				title: { type: 'string' },
			})

			await store.fetchSettings()
			expect(fetch).toHaveBeenLastCalledWith(
				'/index.php/apps/opencatalogi/api/settings',
			)
		})

		it('keeps the summaries when the full schema read fails', async () => {
			fetch.mockResolvedValueOnce({ ok: false })

			await expect(store.ensureFullSchemas()).resolves.toBeUndefined()
			expect(store.fullSchemasLoaded).toBe(false)
		})

		it('handles settings fetch error', async () => {
			fetch.mockResolvedValueOnce({
				ok: false,
			})

			await expect(store.fetchSettings()).rejects.toThrow(
				'Failed to fetch settings',
			)
		})
	})

	describe('Schema Configuration', () => {
		beforeEach(async () => {
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockSettings),
			})
			await store.fetchSettings()
		})

		it('gets schema configuration for valid object type', () => {
			const config = store.getSchemaConfig('character')
			expect(config).toEqual({
				source: 'openregister',
				schema: '105',
				register: '20',
			})
		})

		it('throws error for invalid object type', () => {
			expect(() => store.getSchemaConfig('invalid')).toThrow(
				'Invalid configuration for object type: invalid',
			)
		})
	})

	describe('Collection Operations', () => {
		beforeEach(async () => {
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockSettings),
			})
			await store.fetchSettings()
		})

		it('fetches collection successfully', async () => {
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockCollection),
			})

			await store.fetchCollection('character')

			// `collections[type]` holds the ENVELOPE, not a bare array — the store
			// defaults it to `{ results: [] }`, appends via `...collections[type].results`,
			// and SelectedObjectsList.vue reads `collection?.results`. This assertion
			// compared against the bare array, which the store has never stored.
			expect(store.collections.character).toEqual({
				results: mockCollection.results,
			})
			expect(store.objects.character).toEqual({
				1: { id: '1', name: 'Test 1' },
				2: { id: '2', name: 'Test 2' },
			})
			expect(store.isLoading('character')).toBe(false)
			expect(store.getError('character')).toBeNull()
		})

		it('handles collection fetch error', async () => {
			fetch.mockResolvedValueOnce({
				ok: false,
			})

			await expect(store.fetchCollection('character')).rejects.toThrow(
				'Failed to fetch character collection',
			)
			expect(store.isLoading('character')).toBe(false)
			expect(store.getError('character')).toBe(
				'Failed to fetch character collection',
			)
		})

		it('adds the default _extend and keeps a caller extend', async () => {
			fetch.mockResolvedValue({
				ok: true,
				json: () => Promise.resolve(mockCollection),
			})

			await store.fetchCollection('character')
			await store.fetchCollection('character', { extend: 'owner' })
			await store.fetchCollection('character', { _extend: 'files' })

			const urls = fetch.mock.calls
				.slice(-3)
				.map(([url]) => decodeURIComponent(url))
			expect(urls[0]).toContain('_extend=@self.schema')
			expect(urls[1]).toContain('_extend=owner')
			expect(urls[2]).toContain('_extend=files')
			expect(urls.some((url) => url.includes('_source='))).toBe(false)
		})

		it('reads non-indexed types from the database unless a source is given', async () => {
			store.settings = {
				...mockSettings,
				configuration: {
					...mockSettings.configuration,
					glossary_source: 'openregister',
					glossary_schema: '111',
					glossary_register: '20',
				},
			}
			fetch.mockResolvedValue({
				ok: true,
				json: () => Promise.resolve(mockCollection),
			})

			await store.fetchCollection('glossary')
			await store.fetchCollection('glossary', { _source: 'index' })
			await store.fetchCollection('glossary', { source: 'index' })

			const urls = fetch.mock.calls.slice(-3).map(([url]) => url)
			expect(urls[0]).toContain('_source=database')
			expect(urls[1]).not.toContain('_source=database')
			expect(urls[2]).not.toContain('_source=database')
		})

		it('derives pagination with legacy defaults', async () => {
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () =>
					Promise.resolve({
						results: [],
						total: 45,
						next: 'n',
						limit: 10,
					}),
			})
			await store.fetchCollection('character')
			expect(store.pagination.character).toEqual({
				total: 45,
				page: 1,
				pages: 5,
				limit: 10,
				next: 'n',
				prev: null,
			})

			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve({ results: [] }),
			})
			await store.fetchCollection('item')
			expect(store.pagination.item).toEqual({
				total: 0,
				page: 1,
				pages: 1,
				limit: 20,
				next: null,
				prev: null,
			})
		})

		it('mirrors results, pagination and facets into the inner store', async () => {
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () =>
					Promise.resolve({
						...mockCollection,
						pages: 1,
						facets: {
							status: {
								buckets: [
									{ key: 'open', count: 2 },
									{ value: 'shut' },
								],
							},
							kind: { data: { buckets: [{ key: 'a', count: 1 }] } },
							flat: { values: ['ignored'] },
						},
					}),
			})

			await store.fetchCollection('character')

			const expectedFacets = {
				status: {
					values: [
						{ value: 'open', count: 2 },
						{ value: 'shut', count: 0 },
					],
				},
				kind: { values: [{ value: 'a', count: 1 }] },
			}
			const inner = store._inner()
			expect(inner.collections.character).toEqual(mockCollection.results)
			expect(inner.pagination.character).toEqual({
				total: 2,
				page: 1,
				pages: 1,
				limit: 20,
			})
			expect(inner.facets.character).toEqual(expectedFacets)
			expect(store.facets.character).toEqual(expectedFacets)
		})
	})

	describe('Single Object Operations', () => {
		beforeEach(async () => {
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockSettings),
			})
			await store.fetchSettings()
			// A write does not stop at the write: it refreshes the collection and
			// then calls setActiveObject(), which fans out to four related-data
			// fetches. Chaining a mockResolvedValueOnce per internal call makes the
			// spec a mirror of the store's call graph and it broke the moment that
			// graph changed — an unmocked fetch() resolved to `undefined` and the
			// worker died on `response.ok`. Give every UNSPECIFIED call a benign
			// default; the `Once` mocks above still take precedence for the calls
			// each test actually asserts on.
			fetch.mockResolvedValue({
				ok: true,
				json: () => Promise.resolve(mockCollection),
			})
		})

		it('fetches single object successfully', async () => {
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockObject),
			})

			await store.fetchObject('character', '1')

			expect(store.objects.character['1']).toEqual(mockObject)
			expect(store.isLoading('character_1')).toBe(false)
			expect(store.getError('character_1')).toBeNull()
		})

		// Every write refreshes the collection afterwards ("Refresh the collection
		// to ensure it's up to date" in object.js), so each of these needs a
		// SECOND mocked response. Without it the follow-up fetch() resolved to
		// undefined and the store died on `response.ok`.
		it('creates object successfully', async () => {
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockObject),
			})
			// The refresh repopulates objects[type] FROM the collection, so the
			// collection has to contain the newly created row — otherwise the store
			// legitimately ends up holding whatever the collection returned.
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () =>
					Promise.resolve({ ...mockCollection, results: [mockObject] }),
			})

			const newObject = await store.createObject('character', {
				name: 'New Character',
			})

			expect(newObject).toEqual(mockObject)
			expect(store.objects.character['1']).toEqual(mockObject)
			expect(store.isLoading('character_create')).toBe(false)
			expect(store.getError('character_create')).toBeNull()
		})

		it('updates object successfully', async () => {
			const updatedObject = { ...mockObject, name: 'Updated Name' }
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(updatedObject),
			})
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () =>
					Promise.resolve({ ...mockCollection, results: [updatedObject] }),
			})

			const result = await store.updateObject('character', '1', {
				name: 'Updated Name',
			})

			expect(result).toEqual(updatedObject)
			expect(store.objects.character['1']).toEqual(updatedObject)
			expect(store.isLoading('character_1')).toBe(false)
			expect(store.getError('character_1')).toBeNull()
		})

		// `deleteObject` takes the OBJECT, not (type, id): it derives register and
		// schema from `@self` and DELETEs straight against OpenRegister's
		// /api/objects/{register}/{schema}/{id}. The old spec called
		// `deleteObject('character', '1')` — a signature the store no longer has —
		// and asserted on `collections[type]`, which delete does not touch.
		it('deletes object successfully', async () => {
			fetch.mockResolvedValueOnce({ ok: true })

			const objectItem = {
				...mockObject,
				'@self': { id: '1', register: '20', schema: '105' },
			}
			store.setSelectedObjects([objectItem])

			await expect(store.deleteObject(objectItem)).resolves.toBe(true)

			expect(fetch).toHaveBeenCalledWith(
				'/index.php/apps/openregister/api/objects/20/105/1',
				{ method: 'DELETE', headers: { requesttoken: 'tok' } },
			)
			// Deleting an object drops it from the selection.
			expect(store.selectedObjects).toEqual([])
			expect(store.isLoading('delete_1')).toBe(false)
			expect(store.getError('delete_1')).toBeNull()
		})

		it('refuses to delete an object without register/schema information', async () => {
			await expect(store.deleteObject({ id: '1' })).rejects.toThrow(
				'Object must have id, register, and schema information',
			)
			expect(fetch).not.toHaveBeenCalledWith(
				expect.stringContaining('/api/objects/'),
				expect.objectContaining({ method: 'DELETE' }),
			)
		})
	})

	describe('Active Object Operations', () => {
		beforeEach(async () => {
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockSettings),
			})
			await store.fetchSettings()

			// Mock related data fetches
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockRelatedData.logs),
			})
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockRelatedData.uses),
			})
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockRelatedData.used),
			})
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockRelatedData.files),
			})
		})

		it('sets active object and fetches related data', async () => {
			await store.setActiveObject('character', mockObject)

			expect(store.activeObjects.character).toEqual(mockObject)
			expect(store.relatedData.character).toEqual({
				// `logs` alone is stored UNWRAPPED — the store keeps `data.results`
				// so `getAuditTrails()` can return an array directly. The other three
				// keep the full envelope (they carry pagination the UI reads).
				logs: mockRelatedData.logs.results,
				uses: mockRelatedData.uses,
				used: mockRelatedData.used,
				files: mockRelatedData.files,
			})
		})

		// Clearing NULLS the keys, it does not delete them: `delete obj[key]` is not
		// reactive in Vue 2, so the store keeps the key and empties it. The spec
		// asserted `toBeUndefined()`, which the store has never produced.
		it('clears active object and related data', async () => {
			await store.setActiveObject('character', mockObject)
			store.clearActiveObject('character')

			expect(store.activeObjects.character).toBeNull()
			expect(store.relatedData.character).toEqual({
				logs: null,
				uses: null,
				used: null,
				files: null,
			})
		})

		it('updates active object when fetching same object', async () => {
			await store.setActiveObject('character', mockObject)

			const updatedObject = { ...mockObject, name: 'Updated Name' }
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(updatedObject),
			})

			// Mock related data fetches again
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockRelatedData.logs),
			})
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockRelatedData.uses),
			})
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockRelatedData.used),
			})
			fetch.mockResolvedValueOnce({
				ok: true,
				json: () => Promise.resolve(mockRelatedData.files),
			})

			await store.fetchObject('character', '1')

			expect(store.activeObjects.character).toEqual(updatedObject)
		})

		// Four production call sites still delete via the legacy (type, id) pair —
		// DirectorySideBar, DeleteMultipleCategoriesDialog, ViewMenuModal and
		// ViewPageModal. After the signature moved to an object, every one of them
		// threw before issuing a request. The store now resolves the pair from
		// `objects[type][id]`, so these buttons work again.
		it('deletes via the legacy (type, id) pair used by the modals', async () => {
			const objectItem = {
				...mockObject,
				'@self': { id: '1', register: '20', schema: '105' },
			}
			store.objects.character = { 1: objectItem }
			fetch.mockResolvedValueOnce({ ok: true })

			await expect(store.deleteObject('character', '1')).resolves.toBe(true)

			expect(fetch).toHaveBeenCalledWith(
				'/index.php/apps/openregister/api/objects/20/105/1',
				{ method: 'DELETE', headers: { requesttoken: 'tok' } },
			)
		})

		it('reports a clear error when the legacy pair names an object it has not loaded', async () => {
			await expect(store.deleteObject('character', 'nope')).rejects.toThrow(
				'Cannot delete character nope: object not loaded in the store',
			)
		})

		it('handles related data fetch error', async () => {
			fetch.mockReset()
			fetch.mockRejectedValueOnce(new Error('Network error'))

			await expect(
				store.fetchRelatedData({
					type: 'character',
					id: '1',
					dataType: 'logs',
				}),
			).rejects.toThrow()
			// The failure is recorded against the TYPE, not a per-request composite
			// key: the catch does `setState(type, { error })`. Asserting on
			// 'character_1_logs' read an error slot the store never writes, so it
			// was always null and the assertion could only pass by accident.
			expect(store.getError('character')).toBe('Network error')
			expect(store.isLoading('character_1_logs')).toBe(false)
		})
	})

	describe('Menu catalogs', () => {
		const catalogSettings = {
			objectTypes: ['catalog', 'character'],
			configuration: {
				...mockSettings.configuration,
				catalog_source: 'openregister',
				catalog_schema: '54',
				catalog_register: '14',
			},
		}

		const respond = (body) => ({ ok: true, json: () => Promise.resolve(body) })
		const flush = () => new Promise((resolve) => setTimeout(resolve, 0))
		const pageOf = (url) =>
			Number(new URL(url, 'http://test').searchParams.get('_page'))
		const isCatalogUrl = (url) =>
			url.startsWith('/index.php/apps/openregister/api/objects/14/54?')

		/**
		 * A menu entry as the store keeps it.
		 *
		 * @param {string} id The catalog id.
		 * @param {string} slug The catalog slug.
		 * @param {string} title The catalog title.
		 * @param {Array<number>} [registers] The numeric register ids.
		 * @param {Array<number>} [schemas] The numeric schema ids.
		 * @return {object} The entry.
		 */
		const entry = (id, slug, title, registers = [], schemas = []) => ({
			id,
			slug,
			title,
			registers,
			schemas,
		})

		beforeEach(async () => {
			fetch.mockResolvedValueOnce(respond(catalogSettings))
			await store.fetchSettings()
			fetch.mockClear()
		})

		it('walks every page and keeps only catalogs with a slug', async () => {
			const pages = {
				1: [
					{
						id: '1',
						slug: 'woo',
						title: 'Woo',
						registers: ['19', 19, 'publication'],
						schemas: [173, '184'],
					},
					{ id: '2', title: 'No slug' },
				],
				2: [{ id: '3', slug: 'data', title: 'Open data', registers: '[7]' }],
				3: [{ '@self': { id: '4' }, slug: 'archive', title: 'Archive' }],
			}
			fetch.mockImplementation((url) =>
				Promise.resolve(
					respond({
						results: pages[pageOf(url)] ?? [],
						total: 4,
						page: pageOf(url),
						pages: 3,
					}),
				),
			)

			await store.fetchMenuCatalogs()

			expect(fetch.mock.calls.map(([url]) => pageOf(url))).toEqual([1, 2, 3])
			expect(
				fetch.mock.calls.every(
					([url]) => isCatalogUrl(url) && url.includes('_limit=100'),
				),
			).toBe(true)
			expect(store.menuCatalogs).toEqual([
				entry('1', 'woo', 'Woo', [19], [173, 184]),
				entry('3', 'data', 'Open data', [7], []),
				entry('4', 'archive', 'Archive'),
			])
		})

		it('stops when a page comes back empty', async () => {
			fetch.mockImplementation((url) =>
				Promise.resolve(
					respond({
						results:
							pageOf(url) === 1
								? [{ id: '1', slug: 'woo', title: 'Woo' }]
								: [],
						pages: 5,
					}),
				),
			)

			await store.fetchMenuCatalogs()

			expect(fetch).toHaveBeenCalledTimes(2)
			expect(store.menuCatalogs.map((catalog) => catalog.slug)).toEqual([
				'woo',
			])
		})

		it('is refreshed by a catalog collection fetch', async () => {
			fetch.mockImplementation(() =>
				Promise.resolve(
					respond({
						results: [{ id: '1', slug: 'woo', title: 'Woo' }],
						total: 30,
						pages: 1,
					}),
				),
			)

			await store.fetchCollection('catalog')
			await flush()

			// One call for the collection, then the menu walk: the collection
			// holds 1 of 30 catalogs, so it is not the menu's source.
			expect(fetch.mock.calls[1][0]).toContain('_limit=100')
			expect(store.menuCatalogs).toEqual([entry('1', 'woo', 'Woo')])
		})

		it('takes its entries from a catalog collection fetch that holds every catalog, without a walk', async () => {
			fetch.mockImplementation(() =>
				Promise.resolve(
					respond({
						results: [
							{ id: '1', slug: 'woo', title: 'Woo', registers: [19] },
							{ id: '2', title: 'No slug' },
						],
						total: 2,
						pages: 1,
					}),
				),
			)

			await store.fetchCollection('catalog')
			await flush()

			expect(fetch).toHaveBeenCalledTimes(1)
			expect(
				fetch.mock.calls.some(([url]) => url.includes('_limit=100')),
			).toBe(false)
			expect(store.menuCatalogs).toEqual([entry('1', 'woo', 'Woo', [19], [])])
		})

		it('joins the boot catalog read in flight instead of walking beside it', async () => {
			let answer
			fetch.mockImplementation(
				() =>
					new Promise((resolve) => {
						answer = () =>
							resolve(
								respond({
									results: [
										{
											id: '1',
											slug: 'woo',
											title: 'Woo',
											registers: [19],
										},
									],
									total: 1,
									pages: 1,
								}),
							)
					}),
			)

			const read = store.fetchCollection('catalog')
			await flush()
			let joinedDone = false
			const joined = store.fetchMenuCatalogs(0).then(() => {
				joinedDone = true
			})
			await flush()
			expect(joinedDone).toBe(false)
			answer()
			await Promise.all([read, joined])

			expect(fetch).toHaveBeenCalledTimes(1)
			expect(
				fetch.mock.calls.some(([url]) => url.includes('_limit=100')),
			).toBe(false)
			expect(store.menuCatalogs).toEqual([entry('1', 'woo', 'Woo', [19], [])])
		})

		it('a joined menu load waits for the one walk the boot read starts when it lacks catalogs', async () => {
			fetch.mockImplementation((url) =>
				Promise.resolve(
					respond(
						url.includes('_limit=100')
							? {
									results: [
										{ id: '1', slug: 'woo', title: 'Woo' },
										{ id: '2', slug: 'data', title: 'Data' },
									],
									pages: 1,
								}
							: {
									results: [
										{ id: '1', slug: 'woo', title: 'Woo' },
									],
									total: 2,
									pages: 1,
								},
					),
				),
			)

			const read = store.fetchCollection('catalog')
			const joined = store.fetchMenuCatalogs(0)
			await Promise.all([read, joined])

			expect(
				fetch.mock.calls.filter(([url]) => url.includes('_limit=100')),
			).toHaveLength(1)
			expect(store.menuCatalogs).toEqual([
				entry('1', 'woo', 'Woo'),
				entry('2', 'data', 'Data'),
			])
		})

		it('a joined menu load walks the list itself when the boot read fails', async () => {
			fetch.mockImplementation((url) =>
				Promise.resolve(
					url.includes('_limit=100')
						? respond({
								results: [{ id: '1', slug: 'woo', title: 'Woo' }],
								pages: 1,
							})
						: { ok: false, status: 500, json: async () => ({}) },
				),
			)
			jest.spyOn(console, 'error').mockImplementation(() => {})

			const read = store.fetchCollection('catalog').catch(() => 'failed')
			const joined = store.fetchMenuCatalogs(0)
			expect(await read).toBe('failed')
			await joined

			expect(
				fetch.mock.calls.filter(([url]) => url.includes('_limit=100')),
			).toHaveLength(1)
			expect(store.menuCatalogs).toEqual([entry('1', 'woo', 'Woo')])
			console.error.mockRestore()
		})

		it('walks when the catalog collection fetch does not say how many catalogs exist', async () => {
			fetch.mockImplementation(() =>
				Promise.resolve(
					respond({
						results: [{ id: '1', slug: 'woo', title: 'Woo' }],
					}),
				),
			)

			await store.fetchCollection('catalog')
			await flush()

			expect(
				fetch.mock.calls.filter(([url]) => url.includes('_limit=100')),
			).toHaveLength(1)
			expect(store.menuCatalogs).toEqual([entry('1', 'woo', 'Woo')])
		})

		it('empties the entries when a complete catalog fetch holds no catalogs', async () => {
			store.menuCatalogs = [entry('9', 'gone', 'Gone')]
			fetch.mockImplementation(() =>
				Promise.resolve(respond({ results: [], total: 0, pages: 1 })),
			)

			await store.fetchCollection('catalog')
			await flush()

			expect(fetch).toHaveBeenCalledTimes(1)
			expect(store.menuCatalogs).toEqual([])
		})

		it('a complete catalog fetch overtakes a walk that started before it', async () => {
			let releaseWalk
			fetch.mockImplementationOnce(
				() =>
					new Promise((resolve) => {
						releaseWalk = () =>
							resolve(
								respond({
									results: [
										{ id: '1', slug: 'old', title: 'Old' },
									],
									pages: 1,
								}),
							)
					}),
			)
			fetch.mockImplementation(() =>
				Promise.resolve(
					respond({
						results: [{ id: '2', slug: 'new', title: 'New' }],
						total: 1,
						pages: 1,
					}),
				),
			)

			const walk = store.fetchMenuCatalogs()
			await store.fetchCollection('catalog')
			await flush()
			releaseWalk()
			await walk

			expect(store.menuCatalogs).toEqual([entry('2', 'new', 'New')])
		})

		it('derives the page count from total when the response has no pages', async () => {
			fetch.mockImplementation((url) =>
				Promise.resolve(
					respond({
						results: [
							{
								id: String(pageOf(url)),
								slug: `c${pageOf(url)}`,
								title: 'C',
							},
						],
						total: 250,
					}),
				),
			)

			await store.fetchMenuCatalogs()

			expect(fetch.mock.calls.map(([url]) => pageOf(url))).toEqual([1, 2, 3])
			expect(store.menuCatalogs).toHaveLength(3)
		})

		it('stops at the page cap', async () => {
			fetch.mockImplementation((url) =>
				Promise.resolve(
					respond({
						results: [
							{
								id: String(pageOf(url)),
								slug: `c${pageOf(url)}`,
								title: 'C',
							},
						],
						pages: 1000,
					}),
				),
			)

			await store.fetchMenuCatalogs()

			expect(fetch).toHaveBeenCalledTimes(50)
			expect(store.menuCatalogs).toHaveLength(50)
		})

		it('is not refreshed by a paged, searched or appended catalog fetch', async () => {
			fetch.mockImplementation(() =>
				Promise.resolve(
					respond({
						results: [{ id: '1', slug: 'woo', title: 'Woo' }],
						total: 1,
						pages: 1,
					}),
				),
			)

			await store.fetchCollection('catalog', { _limit: 20, _page: 2 })
			await store.fetchCollection('catalog', {
				_limit: 20,
				_page: 1,
				_search: 'woo',
			})
			await store.fetchCollection('catalog', {}, true)
			await flush()

			expect(fetch).toHaveBeenCalledTimes(3)
			expect(
				fetch.mock.calls.some(([url]) => url.includes('_limit=100')),
			).toBe(false)
			expect(store.menuCatalogs).toEqual([])
		})

		it('starts one walk for concurrent bare reloads', async () => {
			let releaseWalk
			fetch.mockImplementation((url) => {
				if (url.includes('_limit=100')) {
					return new Promise((resolve) => {
						releaseWalk = () =>
							resolve(
								respond({
									results: [
										{ id: '1', slug: 'woo', title: 'Woo' },
									],
									pages: 1,
								}),
							)
					})
				}
				return Promise.resolve(respond({ results: [], total: 5, pages: 1 }))
			})

			await Promise.all([
				store.fetchCollection('catalog'),
				store.fetchCollection('catalog'),
				store.fetchCollection('catalog'),
			])
			releaseWalk()
			await flush()

			expect(
				fetch.mock.calls.filter(([url]) => url.includes('_limit=100')),
			).toHaveLength(1)
			expect(store.menuCatalogs).toEqual([entry('1', 'woo', 'Woo')])
		})

		it('starts a new walk for a reload that began after the running walk', async () => {
			let releaseFirst
			fetch.mockImplementationOnce(
				() =>
					new Promise((resolve) => {
						releaseFirst = () =>
							resolve(
								respond({
									results: [
										{ id: '1', slug: 'old', title: 'Old' },
									],
									pages: 1,
								}),
							)
					}),
			)
			fetch.mockImplementation(() =>
				Promise.resolve(
					respond({
						results: [{ id: '2', slug: 'new', title: 'New' }],
						pages: 1,
					}),
				),
			)

			const first = store.fetchMenuCatalogs()
			await store.fetchCollection('catalog')
			await flush()
			releaseFirst()
			await first

			expect(
				fetch.mock.calls.filter(([url]) => url.includes('_limit=100')),
			).toHaveLength(2)
			expect(store.menuCatalogs).toEqual([entry('2', 'new', 'New')])
		})

		it("is not refreshed by another type's collection fetch", async () => {
			fetch.mockImplementation(() => Promise.resolve(respond(mockCollection)))

			await store.fetchCollection('character')
			await flush()

			expect(fetch).toHaveBeenCalledTimes(1)
			expect(store.menuCatalogs).toEqual([])
		})

		it('does not fail the collection fetch when the menu walk fails', async () => {
			fetch.mockResolvedValueOnce(respond({ results: [], total: 5, pages: 1 }))
			fetch.mockResolvedValueOnce({ ok: false })
			const warn = jest.spyOn(console, 'warn').mockImplementation(() => {})

			await expect(store.fetchCollection('catalog')).resolves.toBeUndefined()
			await flush()

			expect(warn).toHaveBeenCalledWith(
				'Failed to refresh the catalog menu entries:',
				expect.any(Error),
			)
			expect(store.menuCatalogs).toEqual([])
			warn.mockRestore()
		})

		it('drops a response that a newer call has overtaken', async () => {
			let releaseFirst
			fetch.mockImplementationOnce(
				() =>
					new Promise((resolve) => {
						releaseFirst = () =>
							resolve(
								respond({
									results: [
										{ id: '1', slug: 'old', title: 'Old' },
									],
									pages: 1,
								}),
							)
					}),
			)
			fetch.mockImplementationOnce(() =>
				Promise.resolve(
					respond({
						results: [{ id: '2', slug: 'new', title: 'New' }],
						pages: 1,
					}),
				),
			)

			const first = store.fetchMenuCatalogs()
			await store.fetchMenuCatalogs()
			releaseFirst()
			await first

			expect(store.menuCatalogs).toEqual([entry('2', 'new', 'New')])
		})

		it('joins a walk in flight when asked for any walk', async () => {
			let releaseWalk
			fetch.mockImplementationOnce(
				() =>
					new Promise((resolve) => {
						releaseWalk = () =>
							resolve(
								respond({
									results: [
										{ id: '1', slug: 'woo', title: 'Woo' },
									],
									pages: 1,
								}),
							)
					}),
			)

			const first = store.fetchMenuCatalogs()
			const joined = store.fetchMenuCatalogs(0)
			releaseWalk()
			await Promise.all([first, joined])

			expect(fetch).toHaveBeenCalledTimes(1)
			expect(store.menuCatalogs).toEqual([entry('1', 'woo', 'Woo')])
		})

		it('looks up one catalog by slug without touching the menu list', async () => {
			fetch.mockResolvedValueOnce(
				respond({
					results: [
						{
							id: '9',
							slug: 'woo',
							title: 'Woo',
							registers: ['19'],
							schemas: ['173', 'publication'],
						},
					],
				}),
			)

			const catalog = await store.fetchMenuCatalogBySlug('woo')

			expect(fetch).toHaveBeenCalledTimes(1)
			const url = new URL(fetch.mock.calls[0][0], 'http://test')
			expect(isCatalogUrl(fetch.mock.calls[0][0])).toBe(true)
			expect(url.searchParams.get('slug')).toBe('woo')
			expect(catalog).toEqual(entry('9', 'woo', 'Woo', [19], [173]))
			expect(store.menuCatalogs).toEqual([])
		})

		it('answers null for a slug no catalog has', async () => {
			fetch.mockResolvedValueOnce(
				respond({ results: [{ id: '9', slug: 'other', title: 'Other' }] }),
			)

			await expect(store.fetchMenuCatalogBySlug('woo')).resolves.toBeNull()
		})

		it('rejects when the catalog lookup fails', async () => {
			fetch.mockResolvedValueOnce({ ok: false })

			await expect(store.fetchMenuCatalogBySlug('woo')).rejects.toThrow(
				'Failed to fetch the catalog',
			)
		})
	})
})
