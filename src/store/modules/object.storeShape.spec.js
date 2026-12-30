/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * What the outer object store is built on: the inner store the library
 * creates, its plugin set, and the public methods the views call.
 *
 * @spec openspec/specs/opencatalogi-store-migration/spec.md
 */
import { createPinia, setActivePinia } from 'pinia'

jest.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'tok' }))

// Jest maps the library to a stub. Keep it, but name each plugin and wrap the
// factory so the call that builds the inner store can be read back.
jest.mock('@conduction/nextcloud-vue', () => {
	const stub = jest.requireActual('../../../tests/mocks/conduction-nextcloud-vue.js')
	const named = (name) => jest.fn(() => ({ name }))
	return {
		...stub,
		createObjectStore: jest.fn(stub.createObjectStore),
		filesPlugin: named('files'),
		auditTrailsPlugin: named('auditTrails'),
		relationsPlugin: named('relations'),
		lifecyclePlugin: named('lifecycle'),
		selectionPlugin: named('selection'),
		liveUpdatesPlugin: named('liveUpdates'),
	}
})

const lib = require('@conduction/nextcloud-vue')
const { useObjectStore } = require('./object.js')

/** The methods the views call that must still exist on the outer store. */
const PUBLIC_METHODS = [
	'setActiveObject', 'getActiveObject', 'clearActiveObject', 'fetchRelatedData', 'fetchSettings',
	'getSchemaConfig', 'createObject', 'updateObject', 'saveObject', 'deleteObject', 'validateObject',
	'lockObject', 'unlockObject', 'setSearchTerm', 'clearSearchTerm', 'loadMore', 'loadPrevious',
	'preloadCollections', 'copyObject', 'setSelectedObjects', 'setSelectedAttachments', 'setObjectError',
	'clearObjectError', 'clearAllObjectErrors', 'getObjectError', 'toggleSelectAllObjects',
	'updateColumnFilter', 'initializeProperties', 'initializeColumnFilters', 'massDeleteObjects',
	'massValidateObjects', 'massLockObjects', 'massUnlockObjects', 'refreshActivePublicationFiles',
	'publishAttachment', 'depublishAttachment', 'massPublishAttachments', 'massDepublishAttachments',
	'registerObjectType', 'unregisterObjectType', 'fetchSchema', 'fetchObject', 'fetchCollection',
	'setCollection', 'setLoading', 'setError', 'setPagination', 'setState',
]

describe('Outer object store', () => {
	let store

	beforeEach(() => {
		setActivePinia(createPinia())
		store = useObjectStore()
	})

	it('wraps an inner store with its own Pinia id, so both can share one Pinia', () => {
		expect(store.$id).toBe('object')
		expect(store._inner().$id).toBe('opencatalogi-objects-inner')
		expect(lib.createObjectStore).toHaveBeenCalledWith('opencatalogi-objects-inner', expect.any(Object))
	})

	it('builds the inner store with the six library plugins, in order', () => {
		const options = lib.createObjectStore.mock.calls.find(([id]) => id === 'opencatalogi-objects-inner')[1]

		expect(options.plugins.map((plugin) => plugin.name)).toEqual(
			['files', 'auditTrails', 'relations', 'lifecycle', 'selection', 'liveUpdates'],
		)
	})

	it('keeps every public method the views call', () => {
		const missing = PUBLIC_METHODS.filter((name) => typeof store[name] !== 'function')

		expect(missing).toEqual([])
	})

	it('no longer has the publish and depublish actions the dialogs replaced', () => {
		for (const name of ['publishObject', 'depublishObject', 'massPublishObjects', 'massDepublishObjects']) {
			expect(store[name]).toBeUndefined()
		}
	})

	it('answers an unfetched collection as an object with a results array, not a bare array', () => {
		const collection = store.getCollection('publication')

		expect(Array.isArray(collection)).toBe(false)
		expect(collection.results).toEqual([])
	})

	it('answers pagination with the six keys the views read', () => {
		store.setPagination('publication', { total: 45, page: 2, pages: 5, limit: 10, next: 'n', prev: 'p' })

		expect(Object.keys(store.getPagination('publication')).sort()).toEqual(['limit', 'next', 'page', 'pages', 'prev', 'total'])
	})
})
