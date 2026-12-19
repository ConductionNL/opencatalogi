/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Boot reads: the catalog read goes out beside the settings read when the
 * page's initial state carries the catalog's register and schema, and
 * concurrent bare reads of one type share one request.
 *
 * @spec openspec/specs/generic-object-modals/spec.md
 * @spec openspec/specs/retrofit-2026-05-26-app-shell-settings/spec.md#requirement-catalog-driven-main-menu-req-shell-004
 */
import { createPinia, setActivePinia } from 'pinia'
import { initialStateSchemaConfig, useObjectStore } from './object.js'

jest.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'tok' }))

const mockPageState = {}
jest.mock('@nextcloud/initial-state', () => ({
	loadState: (app, key, fallback) =>
		key in mockPageState ? mockPageState[key] : fallback,
}))

const settings = {
	objectTypes: ['catalog'],
	configuration: {
		catalog_source: 'openregister',
		catalog_register: '27',
		catalog_schema: '43',
	},
}
const respond = (body) => ({ ok: true, json: () => Promise.resolve(body) })
const flush = () => new Promise((resolve) => setTimeout(resolve, 0))
/**
 * Whether a read is the settings read.
 *
 * @param {string} url The URL read.
 * @return {boolean} True for the settings read.
 */
function isSettings(url) {
	return url.startsWith('/index.php/apps/opencatalogi/api/settings')
}

/**
 * Whether a read is the catalog list read.
 *
 * @param {string} url The URL read.
 * @return {boolean} True for the catalog list read.
 */
function isCatalogList(url) {
	return url.startsWith('/index.php/apps/openregister/api/objects/27/43?')
}

global.fetch = jest.fn()

/**
 * Answer the settings read only when released; every other read at once.
 *
 * @return {function(): void} Releases the settings answer.
 */
function holdSettings() {
	let release
	const held = new Promise((resolve) => {
		release = () => resolve(respond(settings))
	})
	fetch.mockImplementation((url) =>
		isSettings(url)
			? held
			: Promise.resolve(
					respond({
						results: [{ id: '1', slug: 'woo', title: 'Woo' }],
						total: 1,
						pages: 1,
					}),
				),
	)
	return release
}

describe('object store boot reads', () => {
	let store

	beforeEach(() => {
		setActivePinia(createPinia())
		store = useObjectStore()
		fetch.mockReset()
		for (const key of Object.keys(mockPageState)) delete mockPageState[key]
		jest.spyOn(console, 'warn').mockImplementation(() => {})
	})

	afterEach(() => {
		console.warn.mockRestore()
	})

	it("reads a type's register and schema from the page initial state", () => {
		mockPageState.catalog_register = '27'
		mockPageState.catalog_schema = '43'

		expect(initialStateSchemaConfig('catalog')).toEqual({
			source: 'openregister',
			register: '27',
			schema: '43',
		})
		expect(initialStateSchemaConfig('listing')).toBeNull()
	})

	it('sends the catalog read beside the settings read when the page carries the pair', async () => {
		mockPageState.catalog_register = '27'
		mockPageState.catalog_schema = '43'
		const release = holdSettings()

		const read = store.fetchCollection('catalog')
		await flush()

		expect(
			fetch.mock.calls.map(([url]) => url).filter(isCatalogList),
		).toHaveLength(1)
		expect(fetch.mock.calls.map(([url]) => url).filter(isSettings)).toHaveLength(
			1,
		)
		release()
		await read
		expect(store.getCollection('catalog').results).toHaveLength(1)
	})

	it('waits for the settings when the page does not carry the pair', async () => {
		const release = holdSettings()

		const read = store.fetchCollection('catalog')
		await flush()
		expect(
			fetch.mock.calls.map(([url]) => url).filter(isCatalogList),
		).toHaveLength(0)

		release()
		await read
		expect(
			fetch.mock.calls.map(([url]) => url).filter(isCatalogList),
		).toHaveLength(1)
	})

	it('shares one request between concurrent bare reads of a type', async () => {
		store.settings = settings
		holdSettings()

		await Promise.all([
			store.fetchCollection('catalog'),
			store.fetchCollection('catalog'),
		])

		expect(
			fetch.mock.calls.map(([url]) => url).filter(isCatalogList),
		).toHaveLength(1)
	})

	it('does not share paged or appended reads', async () => {
		store.settings = settings
		holdSettings()

		await Promise.all([
			store.fetchCollection('catalog', { _page: 2 }),
			store.fetchCollection('catalog', { _page: 2 }),
		])

		expect(
			fetch.mock.calls.map(([url]) => url).filter(isCatalogList),
		).toHaveLength(2)
	})

	it('reads again once the shared read has settled', async () => {
		store.settings = settings
		holdSettings()

		await store.fetchCollection('catalog')
		await store.fetchCollection('catalog')

		expect(
			fetch.mock.calls.map(([url]) => url).filter(isCatalogList),
		).toHaveLength(2)
	})

	it('preloads the catalogs beside the settings read and the rest after the page settles', async () => {
		mockPageState.catalog_register = '27'
		mockPageState.catalog_schema = '43'
		const release = holdSettings()
		let settle
		const later = () =>
			new Promise((resolve) => {
				settle = resolve
			})

		const preload = store.preloadCollections({ later })
		await flush()
		expect(
			fetch.mock.calls.map(([url]) => url).filter(isCatalogList),
		).toHaveLength(1)

		release()
		await flush()
		settle()
		await preload
		expect(
			fetch.mock.calls.map(([url]) => url).filter(isCatalogList),
		).toHaveLength(1)
	})
	it('registers the catalog type from the page before the settings answer, so a list page mounting early knows its register and schema', async () => {
		mockPageState.catalog_register = '27'
		mockPageState.catalog_schema = '43'
		const release = holdSettings()
		const later = () => Promise.resolve()

		const preload = store.preloadCollections({ later })
		expect(store.objectTypeRegistry.catalog).toEqual({
			schema: '43',
			register: '27',
		})
		expect(store._inner().objectTypeRegistry.catalog).toEqual(
			expect.objectContaining({ schema: '43', register: '27' }),
		)

		release()
		await preload
		expect(store.objectTypeRegistry.catalog).toEqual({
			schema: '43',
			register: '27',
		})
	})
})
