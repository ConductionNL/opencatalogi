/**
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
import {
	auditTrailsPlugin,
	createObjectStore,
	filesPlugin,
	lifecyclePlugin,
	liveUpdatesPlugin,
	relationsPlugin,
	selectionPlugin,
} from '@conduction/nextcloud-vue'
import { getRequestToken } from '@nextcloud/auth'
import { loadState } from '@nextcloud/initial-state'
import { defineStore } from 'pinia'
import { normaliseIdList } from '../../services/catalogScope.js'
import { translationSaveOptions } from '../../services/publicationTranslations.js'
import { announceObjectCreated, slugOf } from '../../services/walkthroughSignals.js'

/**
 * @typedef {object} Schema
 * @property {number} id - The schema ID
 * @property {string} uuid - The schema UUID
 * @property {string} slug - The schema slug
 * @property {string} title - The schema title
 * @property {object} properties - The schema properties
 */

/**
 * @typedef {object} Settings
 * @property {Array<string>} objectTypes - Available object types
 * @property {object} configuration - Configuration settings
 */

/** @typedef {{[key: string]: any}} ObjectState */
/** @typedef {ReturnType<typeof setTimeout>} Timer */

/**
 * @typedef {object} RelatedDataTypes
 * @property {object} logs - Log entries
 * @property {object} uses - Usage records
 * @property {object} used - Where object is used
 * @property {object} files - Associated files
 */

/**
 * Inner Pinia store, configured with the canonical CRUD layer + lib plugins.
 *
 * The outer `useObjectStore` (id: 'object') keeps every public method, getter,
 * and state-shape that opencatalogi's 697 callsites already depend on — it
 * delegates a small set of CRUD operations to this inner store so the lib's
 * `fetchObject`, plugin surface, and live-update machinery become available
 * without touching any Vue file.
 *
 * The inner store id MUST differ from the outer id, otherwise Pinia raises a
 * "store id collision" error at runtime.
 */
const useInnerObjectStore = createObjectStore('opencatalogi-objects-inner', {
	plugins: [
		filesPlugin(),
		auditTrailsPlugin(),
		relationsPlugin(),
		lifecyclePlugin(),
		selectionPlugin(),
		// Live updates: as of nextcloud-vue beta.212 this plugin is default-on
		// in createObjectStore (lazy until the first subscribe(); the explicit
		// instance below wins the by-name dedupe). NOTE: no opencatalogi view
		// subscribes yet — views read the OUTER 'object' store, and the
		// plugin's refetch hints re-run fetchCollection/fetchObject on THIS
		// inner store only. Wiring subscribe() in a view therefore needs an
		// outer↔inner refetch bridge first; without it the subscription would
		// refresh state no view reads. Until that bridge exists the plugin
		// stays inert (zero transport activity — laziness guarantee).
		liveUpdatesPlugin(),
	],
})

const MENU_CATALOGS_PAGE_SIZE = 100
const MENU_CATALOGS_MAX_PAGES = 50
let menuCatalogsSequence = 0
/** @type {{started: number, promise: Promise<void>}|null} */
let menuCatalogsWalk = null
// The bare catalog read in flight: it refreshes the menu when it answers, so
// a menu load asked meanwhile joins it instead of walking the list beside it.
/** @type {{started: number, menu: Promise<void>, joined: boolean}|null} */
let pendingBareCatalogRead = null
// The settings read in flight, so concurrent callers at boot share one request.
let settingsRequest = null
let fullSchemasRequest = null
// Bare collection reads in flight, by type, so concurrent boot callers share one request.
const bareCollectionReads = new Map()

const SETTINGS_URL = '/index.php/apps/opencatalogi/api/settings'

/**
 * The register and schema of an object type, from settings.
 *
 * Prefers the explicit per-type {type}_register / {type}_schema from IAppConfig,
 * the mapping the backend uses, which stays right when several registers hold a
 * schema with the same slug. Falls back to slug-matching across the available
 * registers for types without a config entry (dynamically registered types).
 *
 * @param {string} type The object type.
 * @param {{configuration: object, registers: Array}} source The settings configuration and the available registers.
 * @return {{schema: string, register: string}|null} The mapping, or null.
 * @spec openspec/specs/generic-object-modals/spec.md
 */
function typeRegistration(type, { configuration, registers }) {
	const configuredRegisterId = configuration[`${type}_register`]
	const configuredSchemaId = configuration[`${type}_schema`]
	if (configuredRegisterId && configuredSchemaId) {
		return {
			schema: String(configuredSchemaId),
			register: String(configuredRegisterId),
		}
	}

	return registrationBySlug(type, registers)
}

/**
 * The mapping of the first register holding a schema whose slug or title is `type`.
 *
 * @param {string} type The object type.
 * @param {Array} registers The available registers.
 * @return {{schema: string, register: string}|null} The mapping, or null.
 */
function registrationBySlug(type, registers) {
	for (const register of registers) {
		const matchingSchema = (register.schemas || []).find(
			(s) => s.slug === type || s.title?.toLowerCase() === type,
		)
		if (matchingSchema) {
			return {
				schema: String(matchingSchema.id),
				register: String(register.id),
			}
		}
	}

	return null
}

/**
 * The results array of a list response, or an empty array.
 *
 * @param {object} data The parsed response.
 * @return {Array} The results.
 */
function resultsOf(data) {
	return Array.isArray(data.results) ? data.results : []
}

/**
 * Number of pages a menu catalog list response spans.
 *
 * @param {object} data The parsed response.
 * @return {number} The page count, at least 1.
 */
function menuCatalogPageCount(data) {
	return data.pages || Math.ceil((data.total || 0) / MENU_CATALOGS_PAGE_SIZE) || 1
}

/**
 * Fetch one page of the catalog list, straight from the database.
 *
 * @param {object} store The object store.
 * @param {number} page The page number.
 * @return {Promise<object>} The parsed response.
 */
async function fetchMenuCatalogPage(store, page) {
	const response = await fetch(
		store._constructApiUrl('catalog', null, null, {
			_limit: MENU_CATALOGS_PAGE_SIZE,
			_page: page,
			_source: 'database',
		}),
	)
	if (!response.ok) throw new Error('Failed to fetch menu catalogs')
	return response.json()
}

/**
 * Id of a register or schema reference that may be an id or an object.
 *
 * @param {string|number|object} ref The reference.
 * @return {string|number} The id.
 */
function referenceId(ref) {
	return typeof ref === 'object' ? ref?.id || ref?.uuid : ref
}

/**
 * Path of the objects API for a type, with optional object id and action.
 *
 * @param {object} config Holds the register and schema.
 * @param {{id: string|null, action: string|null}} target Object id and action segment ('logs' maps to audit-trails).
 * @return {string} The path without a query string.
 */
function objectApiPath(config, { id, action }) {
	const base = `/index.php/apps/openregister/api/objects/${referenceId(config.register)}/${referenceId(config.schema)}`
	if (!id) return base
	if (!action) return `${base}/${id}`
	return `${base}/${id}/${action === 'logs' ? 'audit-trails' : action}`
}

/**
 * Query string of an objects API call, with the defaults filled in.
 *
 * @param {object} params The caller's parameters.
 * @return {URLSearchParams} The query.
 */
function objectApiQuery(params) {
	const query = new URLSearchParams({
		_limit: params._limit || 20,
		_page: params._page || 1,
		_extend: params._extend || params.extend || '@self.schema',
		...params,
	})
	query.delete('_schema')
	query.delete('_register')
	query.delete('extend')
	return query
}

/**
 * The query for a related-data request: the caller's params, and for `uses`
 * and `used` an `_extend` that defaults to the schema.
 *
 * @param {string} dataType - The kind of related data
 * @param {object} params - The caller's params
 * @return {object} The query params
 */
function relatedQueryParams(dataType, params) {
	if (dataType !== 'uses' && dataType !== 'used') {
		return { ...params }
	}

	return {
		...params,
		_extend: params._extend || params.extend || '@self.schema',
	}
}

/**
 * The page size an API answer states, when it states one.
 *
 * @param {object} data - The API answer
 * @return {number|null} The stated limit
 */
function statedRelatedLimit(data) {
	return data.limit ? parseInt(data.limit, 10) : null
}

/**
 * The page size used when neither the API nor the caller gives one: 500 for
 * files and 20 for anything else.
 *
 * @param {string} dataType - The kind of related data
 * @return {number} The default limit
 */
function defaultRelatedLimit(dataType) {
	return dataType === 'files' ? 500 : 20
}

/**
 * The page size of a related-data answer: the API's, else the requested one,
 * else the default for the kind of data.
 *
 * @param {object} data - The API answer
 * @param {{params: object, dataType: string}} request - The caller's params and the kind of related data
 * @return {number} The limit
 */
function relatedLimit(data, { params, dataType }) {
	return (
		statedRelatedLimit(data)
		|| params._limit
		|| params.limit
		|| defaultRelatedLimit(dataType)
	)
}

/**
 * The next and previous page links of a related-data answer.
 *
 * @param {object} data - The API answer
 * @return {{next: string|null, prev: string|null}} The links
 */
function relatedLinks(data) {
	return { next: data.next || null, prev: data.prev || null }
}

/**
 * The pagination of a related-data answer. The limit is the API's, else the
 * requested one, else 500 for files and 20 for anything else.
 *
 * @param {object} data - The API answer
 * @param {{params: object, dataType: string}} request - The caller's params and the kind of related data
 * @return {object} The pagination info
 */
function relatedPagination(data, request) {
	const limit = relatedLimit(data, request)
	const total = data.total || 0
	const links = relatedLinks(data)

	return {
		total,
		page: data.page || 1,
		pages: data.pages || Math.ceil(total / limit),
		limit,
		next: links.next,
		prev: links.prev,
	}
}

/**
 * GET one kind of related data, throwing when the response is not ok.
 *
 * @param {string} url - The related-data URL
 * @param {{type: string, dataType: string}} request - The object type and the kind of related data
 * @return {Promise<object>} The parsed answer
 * @spec openspec/specs/generic-object-modals/spec.md
 */
async function fetchRelatedJson(url, request) {
	const response = await fetch(url)
	if (!response.ok) {
		throw new Error(`Failed to fetch ${request.dataType} for ${request.type}`)
	}
	return await response.json()
}

/**
 * What is stored for an answer: the results array of an audit trail, the
 * whole answer for anything else.
 *
 * @param {string} dataType - The kind of related data
 * @param {object} data - The API answer
 * @return {object|Array} The value to store
 * @spec openspec/specs/generic-object-modals/spec.md
 */
function relatedValue(dataType, data) {
	return dataType === 'logs' ? data.results || [] : data
}

/**
 * Store a related-data answer, and its pagination when the answer has any.
 *
 * @param {object} store - The object store
 * @param {{type: string, dataType: string, params: object, data: object}} related - The request and its answer
 * @return {void}
 * @spec openspec/specs/generic-object-modals/spec.md
 */
function storeRelatedData(store, { type, dataType, params, data }) {
	if (!store.relatedData[type]) {
		store.relatedData[type] = {}
	}
	if (data.total !== undefined || data.page !== undefined) {
		store.setPagination(
			`${type}_${dataType}`,
			relatedPagination(data, { params, dataType }),
		)
	}
	store.relatedData[type][dataType] = relatedValue(dataType, data)
}

/**
 * Fetch one kind of related data of an object and store it, loading the
 * settings first when they are not there yet.
 *
 * @param {object} store - The object store
 * @param {{type: string, id: string, dataType: string, params: object, publicationData: object|null}} request - What to fetch
 * @return {Promise<void>}
 * @spec openspec/specs/generic-object-modals/spec.md
 */
async function loadRelatedData(store, request) {
	const { type, id, dataType, params, publicationData } = request
	if (!store.settings) {
		await store.fetchSettings()
	}
	const query = relatedQueryParams(dataType, params)
	const url = store._constructApiUrl(type, id, dataType, query, publicationData)
	const data = await fetchRelatedJson(url, request)
	storeRelatedData(store, { type, dataType, params, data })
}

/**
 * Register the menu load a bare catalog read may be joined by, and return the
 * function that settles it once: with the refresh this read starts, or with
 * nothing when it has none to give.
 *
 * @param {number} started - The sequence number of the read
 * @return {Function} handOverMenu(refresh) - settles the joined menu load
 * @spec openspec/specs/generic-object-modals/spec.md
 */
function startMenuRefresh(started) {
	let settleMenu = null
	const menu = new Promise((resolve) => {
		settleMenu = resolve
	})
	pendingBareCatalogRead = { started, menu, joined: false }
	return (refresh) => {
		if (settleMenu === null) return
		const settle = settleMenu
		settleMenu = null
		if (pendingBareCatalogRead?.started === started)
			pendingBareCatalogRead = null
		settle(refresh ? refresh() : undefined)
	}
}

/**
 * Run loadRelatedData with its loading flag and success/error state, and
 * rethrow a failure after recording it.
 *
 * @param {object} store - The object store
 * @param {{type: string, id: string, dataType: string, params: object, publicationData: object|null}} request - What to fetch
 * @return {Promise<void>}
 * @spec openspec/specs/generic-object-modals/spec.md
 */
async function trackRelatedData(store, request) {
	const { type, id, dataType } = request
	const loadingKey = `${type}_${id}_${dataType}`
	store.setLoading(loadingKey, true)
	store.setState(type, { success: null, error: null })
	try {
		await loadRelatedData(store, request)
	} catch (error) {
		console.error(`Error fetching ${dataType} for ${type}:`, error)
		store.setState(type, { success: false, error: error.message })
		throw error
	} finally {
		store.setLoading(loadingKey, false)
	}
}

/**
 * Read the source object and create its copy.
 *
 * @param {object} store - The object store.
 * @param {{type: string, id: string, nameFieldPath: string|null}} source - What to copy.
 * @return {Promise<object>} The newly created copy.
 */
async function createCopy(store, { type, id, nameFieldPath }) {
	const { objectData, publicationData } = await copySource(store, {
		type,
		id,
		nameFieldPath,
	})
	return store.createObject(type, objectData, publicationData)
}

/**
 * Mark a copy as running and clear the previous outcome.
 *
 * @param {object} store - The object store.
 * @param {{type: string, copyKey: string}} copy - The copied type and its loading key.
 * @return {void}
 */
function startCopy(store, { type, copyKey }) {
	store.setLoading(copyKey, true)
	store.setError(copyKey, null)
	store.setState(type, { success: null, error: null })
}

/**
 * Record a failed copy on the store.
 *
 * @param {object} store - The object store.
 * @param {{type: string, copyKey: string, error: Error}} failure - What failed.
 * @return {void}
 */
function failCopy(store, { type, copyKey, error }) {
	console.error(`Error copying ${type} object:`, error)
	store.setError(copyKey, error.message)
	store.setState(type, { success: false, error: error.message })
}

/**
 * Read one collection page and put it in the store: pagination, the
 * collection, its inner mirror and the per-id objects cache.
 *
 * @param {object} store - The object store
 * @param {{type: string, params: object, append: boolean}} read - What to read
 * @return {Promise<object>} The response body
 * @spec openspec/specs/generic-object-modals/spec.md
 */
async function readCollection(store, { type, params, append }) {
	// Ensure settings are loaded first, unless the page already
	// carries this type's register and schema: then the read goes
	// out beside the settings read instead of after it.
	if (!store.settings) await store._settingsBefore(type)

	const data = await fetchCollectionPage(store, { type, params })
	const pagination = collectionPagination(data)
	store.setPagination(type, pagination)

	// Set the collection using the existing mutator (preserves shape)
	store.setCollection(type, data.results, append)
	mirrorCollectionIntoInner(store, { type, data, pagination })
	cacheResults(store, { type, results: data.results })
	return data
}

/**
 * Fetch one page of a type's collection.
 *
 * @param {object} store - The object store
 * @param {{type: string, params: object}} read - The object type and the query parameters
 * @return {Promise<object>} The response body
 */
async function fetchCollectionPage(store, { type, params }) {
	const response = await fetch(
		store._constructApiUrl(
			type,
			null,
			null,
			collectionQueryParams(type, params),
		),
	)
	if (!response.ok) throw new Error(`Failed to fetch ${type} collection`)

	return response.json()
}

/**
 * Update the outer per-id objects cache with the extended data of a page.
 *
 * @param {object} store - The object store
 * @param {{type: string, results: Array<object>}} page - The object type and the page's objects
 */
function cacheResults(store, { type, results }) {
	if (!store.objects[type]) {
		store.objects[type] = {}
	}
	results.forEach((item) => {
		store.objects[type][item.id] = { ...item }
	})
}

/**
 * Boot and every catalog write reload the catalog collection without
 * params, so a bare reload refreshes the navigation's catalog entries.
 * When that read already holds every catalog, it is the menu's source too,
 * so the menu walk is not sent (PERF-HANDOFF lever e).
 *
 * @param {object} store - The object store
 * @param {{fetchStarted: number, data: object, handOverMenu: Function}} read - The finished read
 * @return {void}
 * @spec openspec/specs/generic-object-modals/spec.md
 */
function refreshMenuFromRead(store, { fetchStarted, data, handOverMenu }) {
	const known = holdsEveryCatalog(data) ? data.results : null
	handOverMenu(() =>
		store.fetchMenuCatalogs(fetchStarted, known).catch((error) => {
			// eslint-disable-next-line no-console
			console.warn('Failed to refresh the catalog menu entries:', error)
		}),
	)
}

/**
 * After a read that may have failed before the menu was refreshed: a menu
 * load that joined this read walks the list itself, as it would have.
 *
 * @param {object} store - The object store
 * @param {{fetchStarted: number, handOverMenu: Function}} read - The read
 * @return {void}
 * @spec openspec/specs/generic-object-modals/spec.md
 */
function handOverFailedRead(store, { fetchStarted, handOverMenu }) {
	const joined =
		pendingBareCatalogRead?.started === fetchStarted
		&& pendingBareCatalogRead.joined
	handOverMenu(
		joined ? () => store.fetchMenuCatalogs(fetchStarted).catch(() => {}) : null,
	)
}

/**
 * Build the payload for a copy: the source properties plus a trimmed @self
 * that keeps only register and schema.
 *
 * @param {object} rest - Source object without id and @self
 * @param {object|undefined} self - Source @self block
 * @return {object} Copy payload
 */
function copyPayload(rest, self) {
	const objectData = { ...rest }
	if (self && (self.register || self.schema)) {
		objectData['@self'] = {
			...(self.register ? { register: self.register } : {}),
			...(self.schema ? { schema: self.schema } : {}),
		}
	}
	return objectData
}

/**
 * Resolve the object at a dot-notation path, or null when a segment is not an object.
 *
 * @param {object} root - Object to walk
 * @param {Array<string>} segments - Path segments before the leaf
 * @return {object|null} The parent of the leaf
 */
function parentAtPath(root, segments) {
	let cursor = root
	for (const seg of segments) {
		if (
			cursor[seg] === undefined
			|| cursor[seg] === null
			|| typeof cursor[seg] !== 'object'
		) {
			return null
		}
		cursor = cursor[seg]
	}
	return cursor
}

/**
 * Prefix the copy's display name with "Kopie van", on the schema's configured
 * name field when it resolves to a string, else on title, else on name.
 * Twig templates in nameFieldPath are not supported.
 *
 * @param {object} objectData - Copy payload, changed in place
 * @param {string|null} nameFieldPath - Dot-notation path of the name field
 * @return {void}
 */
function prefixCopyName(objectData, nameFieldPath) {
	if (prefixConfiguredName(objectData, nameFieldPath)) {
		return
	}
	if (objectData.title) {
		objectData.title = `Kopie van ${objectData.title}`
	} else if (objectData.name) {
		objectData.name = `Kopie van ${objectData.name}`
	}
}

/**
 * Whether a name field path is a plain dot-notation path (not empty, no Twig template).
 *
 * @param {string|null} nameFieldPath - The configured path
 * @return {boolean} True for a usable path
 */
function isPlainNamePath(nameFieldPath) {
	return (
		typeof nameFieldPath === 'string'
		&& nameFieldPath.length > 0
		&& !nameFieldPath.includes('{{')
	)
}

/**
 * Prefix the schema's configured name field, when it resolves to a string.
 *
 * @param {object} objectData - Copy payload, changed in place
 * @param {string|null} nameFieldPath - Dot-notation path of the name field
 * @return {boolean} Whether a configured name field was prefixed
 */
function prefixConfiguredName(objectData, nameFieldPath) {
	if (!isPlainNamePath(nameFieldPath)) {
		return false
	}
	const segments = nameFieldPath.split('.')
	const leaf = segments.pop()
	const cursor = parentAtPath(objectData, segments)
	if (!cursor || typeof cursor[leaf] !== 'string' || cursor[leaf].length === 0) {
		return false
	}
	cursor[leaf] = `Kopie van ${cursor[leaf]}`
	return true
}

/**
 * Publication data that points createObject at the source object's own
 * register and schema, or null when the source names neither.
 *
 * @param {object|undefined} self - Source @self block
 * @return {object|null} Publication data
 */
function copyPublicationData(self) {
	if (!(self && (self.register || self.schema))) {
		return null
	}
	return { source: 'openregister', register: self.register, schema: self.schema }
}

/**
 * The payload and publication override for copying one stored object, after
 * loading the settings when they are not there yet.
 *
 * @param {object} store - The object store
 * @param {{type: string, id: string, nameFieldPath: string|null}} source - The object to copy
 * @return {Promise<{objectData: object, publicationData: object|null}>} What createObject needs
 * @spec openspec/specs/generic-object-modals/spec.md
 */
async function copySource(store, { type, id, nameFieldPath }) {
	if (!store.settings) {
		await store.fetchSettings()
	}

	const originalObject = store.objects[type]?.[id]
	if (!originalObject) {
		throw new Error(`Object ${id} of type ${type} not found`)
	}

	const { id: _, '@self': self, ...rest } = originalObject
	const objectData = copyPayload(rest, self)
	prefixCopyName(objectData, nameFieldPath)

	// The publication "type" is a generic slug whose registry config
	// points at the catalog's default schema, not the source object's
	// schema. Without this override, createObject would POST to the
	// wrong register/schema endpoint and the server would silently drop
	// any properties not defined on the default schema.
	return { objectData, publicationData: copyPublicationData(self) }
}

/**
 * The error for an object the inner store did not return: the inner store's
 * own error message, else a generic one.
 *
 * @param {object} store - The object store
 * @param {string} type - The object type
 * @return {Error} The error
 */
function missingObjectError(store, type) {
	// fetchObject returns null on error and stores error on inner
	const innerErr = store._inner().getError(type)
	return new Error(innerErr?.message || `Failed to fetch ${type} object`)
}

/**
 * Fetch one object through the inner store, loading the settings first when
 * they are not there yet; cache it and refresh the active object when it is
 * the same one.
 *
 * @param {object} store - The object store
 * @param {{type: string, id: string}} ref - The object type and id
 * @return {Promise<void>}
 * @throws {Error} When the inner store returns no object
 */
async function loadObjectThroughInner(store, { type, id }) {
	await ensureSettings(store)

	store._ensureInnerType(type)
	const data = await store._inner().fetchObject(type, id)
	if (!data) {
		throw missingObjectError(store, type)
	}

	if (!store.objects[type]) store.objects[type] = {}
	store.objects[type][id] = data

	if (store.activeObjects[type]?.id === id) {
		await store.setActiveObject(type, data)
	}
}

/**
 * Load the settings when they are not there yet.
 *
 * @param {object} store - The object store
 * @return {Promise<void>}
 */
async function ensureSettings(store) {
	if (!store.settings) {
		await store.fetchSettings()
	}
}

/**
 * Send an object as JSON.
 *
 * @param {string} url - The endpoint
 * @param {{method: string, data: object}} request - The HTTP method and the object to send
 * @return {Promise<Response>} The response
 */
function sendObjectJson(url, { method, data }) {
	return fetch(url, {
		method,
		headers: {
			requesttoken: getRequestToken(),
			'Content-Type': 'application/json',
		},
		body: JSON.stringify(data),
	})
}

/**
 * Keep a written object in the store's object cache under its id.
 *
 * @param {object} store - The object store
 * @param {{type: string, id: string, object: object}} written - The object type, id and object
 * @return {void}
 */
function cacheWrittenObject(store, { type, id, object }) {
	if (!store.objects[type]) store.objects[type] = {}
	store.objects[type][id] = object
}

/**
 * Run an object write with its loading, error and state bookkeeping: both
 * cleared before, the error recorded and rethrown on failure, the loading
 * flag dropped afterwards.
 *
 * @param {object} store - The object store
 * @param {{type: string, key: string, verb: string, perform: Function}} write - The object type, the loading/error key, the verb for the log line and the write itself
 * @return {Promise<object>} What the write returns
 */
async function runObjectWrite(store, write) {
	store.setLoading(write.key, true)
	store.setError(write.key, null)
	store.setState(write.type, { success: null, error: null })

	try {
		return await write.perform()
	} catch (error) {
		console.error(`Error ${write.verb} ${write.type} object:`, error)
		store.setError(write.key, error.message)
		store.setState(write.type, { success: false, error: error.message })
		throw error
	} finally {
		store.setLoading(write.key, false)
	}
}

/**
 * Tell the walkthrough an object was created, so a step that waits on
 * `object-created` for this register and schema moves on.
 *
 * @param {object} store - The object store
 * @param {{type: string, publicationData: object|null, object: object}} created - The object type, the optional register/schema override and the created object
 * @return {void}
 * @spec openspec/specs/first-time-onboarding/spec.md#requirement-walkthrough-auto-starts-on-a-users-first-visit-and-teaches-the-publishing-journey-onb-003
 */
function announceCreated(store, { type, publicationData, object }) {
	let config = publicationData
	if (!config) {
		try {
			config = store.getSchemaConfig(type)
		} catch {
			config = null
		}
	}
	announceObjectCreated({
		register: slugOf(config?.register, store.availableRegisters),
		schema: slugOf(config?.schema, store.availableSchemas) || type,
		object,
	})
}

/**
 * POST a new object, cache it, refresh its collection and make it active.
 *
 * @param {object} store - The object store
 * @param {{type: string, data: object, publicationData: object|null}} creation - The object type, the object and the optional register/schema override
 * @return {Promise<object>} The created object
 */
async function postNewObject(store, { type, data, publicationData }) {
	await ensureSettings(store)

	const url = store._constructApiUrl(type, null, null, {}, publicationData)
	const response = await sendObjectJson(url, { method: 'POST', data })
	if (!response.ok) throw new Error(`Failed to create ${type} object`)

	const newObject = await response.json()
	cacheWrittenObject(store, { type, id: newObject.id, object: newObject })

	// Refresh the collection to ensure it's up to date.
	// Publications are not loaded via fetchCollection — they use the
	// catalog-aware /api/{catalogSlug} endpoint via catalogStore.fetchPublications().
	if (type !== 'publication') {
		await store.fetchCollection(type)
	}

	store.setActiveObject(type, newObject)
	store.setState(type, { success: true, error: null })
	announceCreated(store, { type, publicationData, object: newObject })

	return newObject
}

/**
 * PUT an existing object, cache it, refresh its collection and replace the
 * active object when it is the same one.
 *
 * @param {object} store - The object store
 * @param {{type: string, id: string, data: object}} update - The object type, id and data
 * @return {Promise<object>} The updated object
 */
async function putExistingObject(store, { type, id, data }) {
	await ensureSettings(store)

	const url = store._constructApiUrl(type, id)
	const response = await sendObjectJson(url, { method: 'PUT', data })
	if (!response.ok) throw new Error(`Failed to update ${type} object`)

	const updatedObject = await response.json()
	cacheWrittenObject(store, { type, id, object: updatedObject })

	await store.fetchCollection(type)

	if (store.activeObjects[type]?.id === id) {
		store.activeObjects[type] = updatedObject
	}

	store.setState(type, { success: true, error: null })

	return updatedObject
}

/**
 * The register and schema ids an object is saved under.
 *
 * @param {object} store - The object store
 * @param {{register: string|object, schema: string|object}} options - Register/schema config
 * @return {{registerId: string, schemaId: string}} The ids
 * @throws {Error} When either id cannot be extracted
 */
function objectSaveIds(store, { register, schema }) {
	const registerId = store.extractId(register)
	const schemaId = store.extractId(schema)

	if (!registerId || !schemaId) {
		throw new Error('Could not extract register or schema ID')
	}

	return { registerId, schemaId }
}

/**
 * The endpoint an object is saved to: the schema's collection for a new
 * object, the object's own URL for an existing one.
 *
 * @param {object} objectItem - The object to save
 * @param {{registerId: string, schemaId: string}} ids - The register and schema ids
 * @return {string} The endpoint
 */
function objectSaveEndpoint(objectItem, { registerId, schemaId }) {
	const objectId = objectItem['@self']?.id

	let endpoint = `/index.php/apps/openregister/api/objects/${registerId}/${schemaId}`
	if (objectId) {
		endpoint += `/${objectId}`
	}
	return endpoint
}

/**
 * Stamp the object's `@self.updated` with the current time.
 *
 * @param {object} objectItem - The object to save
 * @return {void}
 */
function stampObjectUpdated(objectItem) {
	if (!objectItem['@self']) {
		objectItem['@self'] = {}
	}
	objectItem['@self'].updated = new Date().toISOString()
}

/**
 * Send an object save: POST for a new object, PUT for an existing one.
 *
 * @param {string} endpoint - The endpoint
 * @param {{objectItem: object, isNewObject: boolean}} save - The object and whether it is new
 * @return {Promise<{response: Response, data: object}>} The response and its parsed body
 * @throws {Error} When the answer is not ok
 */
async function sendObjectSave(endpoint, { objectItem, isNewObject }) {
	const method = isNewObject ? 'POST' : 'PUT'
	const response = await sendObjectJson(endpoint, { method, data: objectItem })

	if (!response.ok) {
		throw new Error(
			`Failed to save object: ${response.status} ${response.statusText}`,
		)
	}

	const data = await response.json()
	return { response, data }
}

/**
 * The schema config of a type found in the object type registry.
 *
 * @param {{schema: string, register: string}} config - The registry entry
 * @return {{source: string, schema: string, register: string}} The schema config
 */
function registeredSchemaConfig(config) {
	return {
		source: 'openregister',
		schema: config.schema,
		register: config.register,
	}
}

/**
 * Whether a publication has an id and a register and schema on `@self`.
 *
 * @param {object|undefined} publication - The publication
 * @return {boolean} True when it is complete
 */
function isCompletePublication(publication) {
	return Boolean(
		publication?.id
		&& publication['@self']?.register
		&& publication['@self']?.schema,
	)
}

/**
 * The register, schema and id of the active publication.
 *
 * @param {object} store - The object store
 * @return {{registerId: string, schemaId: string, publicationId: string}} The ids
 * @throws {Error} When there is no complete active publication
 */
function activePublicationTarget(store) {
	const activePublication = store.activeObjects?.publication
	if (!isCompletePublication(activePublication)) {
		throw new Error('Active publication is not set or missing register/schema')
	}

	return {
		registerId: store.extractId(activePublication['@self'].register),
		schemaId: store.extractId(activePublication['@self'].schema),
		publicationId: activePublication.id,
	}
}

/**
 * POST a publish or depublish action for one attachment of the active
 * publication, then refresh its files.
 *
 * @param {object} store - The object store
 * @param {{target: object, fileId: string|number, action: string}} change - The publication ids, the attachment and the action
 * @return {Promise<boolean>} True when done
 * @throws {Error} When the answer is not ok
 */
async function sendAttachmentAction(store, { target, fileId, action }) {
	const { registerId, schemaId, publicationId } = target
	const endpoint = `/index.php/apps/openregister/api/objects/${registerId}/${schemaId}/${publicationId}/files/${fileId}/${action}`
	const response = await fetch(endpoint, {
		method: 'POST',
		headers: { requesttoken: getRequestToken() },
	})
	if (!response.ok) {
		throw new Error(
			`Failed to ${action} file ${fileId}: ${response.status} ${response.statusText}`,
		)
	}
	await store.refreshActivePublicationFiles()
	return true
}

/**
 * Publish or depublish one attachment of the active publication, with its
 * loading and error bookkeeping.
 *
 * @param {object} store - The object store
 * @param {{fileId: string|number, action: string, verb: string}} change - The attachment, the action and the verb for the log line
 * @return {Promise<boolean>} True when done
 */
async function changeAttachmentPublication(store, { fileId, action, verb }) {
	const target = activePublicationTarget(store)
	const key = `${action}_file_${fileId}`

	store.setLoading(key, true)
	store.setError(key, null)

	try {
		return await sendAttachmentAction(store, { target, fileId, action })
	} catch (error) {
		console.error(`Error ${verb} attachment:`, error)
		store.setError(key, error.message)
		throw error
	} finally {
		store.setLoading(key, false)
	}
}

/**
 * Run one attachment action and settle it into a result, telling the
 * progress callback either way.
 *
 * @param {string|number} fileId - The attachment
 * @param {{act: Function, onProgress: Function|null}} run - The action and the progress callback
 * @return {Promise<object>} The result
 */
async function settleAttachment(fileId, { act, onProgress }) {
	try {
		await act(fileId)
		if (onProgress) onProgress(fileId, true)
		return { success: true, id: fileId }
	} catch (error) {
		if (onProgress) onProgress(fileId, false, error.message)
		return { success: false, id: fileId, error: error.message }
	}
}

/**
 * Drop the attachments that succeeded from the attachment selection.
 *
 * @param {object} store - The object store
 * @param {Array<object>} successful - The successful results
 * @return {void}
 */
function dropFromAttachmentSelection(store, successful) {
	if (successful.length > 0) {
		const successfulIds = successful.map((r) => r.id)
		const remainingSelected = (store.selectedAttachments || []).filter(
			(id) => !successfulIds.includes(id),
		)
		store.setSelectedAttachments(remainingSelected)
	}
}

/**
 * Run one action on every attachment at once; the ones that succeeded leave
 * the attachment selection.
 *
 * @param {object} store - The object store
 * @param {{fileIds: Array<string|number>, act: Function, onProgress: Function|null}} run - The attachments, the action and the progress callback
 * @return {Promise<{successful: Array, failed: Array}>} Results of the operation
 */
async function applyToAttachments(store, { fileIds, act, onProgress }) {
	if (!Array.isArray(fileIds) || fileIds.length === 0) {
		return { successful: [], failed: [] }
	}

	const results = await Promise.allSettled(
		fileIds.map((fileId) => settleAttachment(fileId, { act, onProgress })),
	)

	const { successful, failed } = splitSettled(results)
	dropFromAttachmentSelection(store, successful)

	return { successful, failed }
}

/**
 * A type's register and schema as the page's initial state carries them
 * (ProvideManifestConfigStateListener), so a read can go out before the
 * settings read answers. Null when either is missing.
 *
 * @param {string} type The object type.
 * @return {{source: string, register: string, schema: string}|null} The pair, or null.
 *
 * @spec openspec/specs/generic-object-modals/spec.md
 */
export function initialStateSchemaConfig(type) {
	try {
		const register = loadState('opencatalogi', `${type}_register`, '')
		const schema = loadState('opencatalogi', `${type}_schema`, '')
		if (!register || !schema) return null
		return {
			source: 'openregister',
			register: String(register),
			schema: String(schema),
		}
	} catch {
		return null
	}
}

/**
 * Whether a collection fetch reloads the whole collection rather than one
 * paged, sorted or searched slice of it.
 *
 * @param {object|string|null|undefined} params The fetch params.
 * @return {boolean} True when no params were given.
 */
function isBareFetch(params) {
	return (
		params === null
		|| params === undefined
		|| (typeof params === 'object' && Object.keys(params).length === 0)
	)
}

/**
 * Whether a catalog list answer holds every catalog: its total is known and
 * no larger than the rows it carries.
 *
 * @param {object} data The collection response.
 * @return {boolean} True when no other page exists.
 *
 * @spec openspec/specs/retrofit-2026-05-26-app-shell-settings/spec.md#requirement-catalog-driven-main-menu-req-shell-004
 */
function holdsEveryCatalog(data) {
	const total = Number(data?.total)
	return (
		Array.isArray(data?.results)
		&& Number.isFinite(total)
		&& data.results.length >= total
	)
}

/**
 * The navigation's catalog entries from catalog objects: only catalogs with
 * a slug (the publications route needs one), in menu-entry shape.
 *
 * @param {Array<object>} catalogs The catalog objects.
 * @return {Array<{id: string|null, slug: string, title: string, registers: Array<number>, schemas: Array<number>}>} The menu entries.
 *
 * @spec openspec/specs/retrofit-2026-05-26-app-shell-settings/spec.md#requirement-catalog-driven-main-menu-req-shell-004
 */
function toMenuCatalogs(catalogs) {
	return catalogs.filter((catalog) => catalog && catalog.slug).map(toMenuCatalog)
}

/**
 * Object types that are not indexed in Solr and are read from the database.
 */
const NON_INDEXED_TYPES = [
	'glossary',
	'theme',
	'organization',
	'listing',
	'catalog',
	'audit-trails',
	'uses',
	'used',
	'files',
]

/**
 * Query params for a collection fetch: the caller's params plus the default
 * `_extend`, and `_source=database` for non-indexed types without a source.
 *
 * @param {string} type The object type.
 * @param {object} params The caller's params.
 * @return {object} The query params.
 */
function collectionQueryParams(type, params) {
	const queryParams = {
		...params,
		_extend: params?._extend || params?.extend || '@self.schema',
	}
	if (NON_INDEXED_TYPES.includes(type) && !params?._source && !params?.source) {
		queryParams._source = 'database'
	}
	return queryParams
}

/**
 * Pagination of a collection response, in the legacy 7-field shape.
 *
 * @param {object} data The collection response.
 * @return {{total: number, page: number, pages: number, limit: number, next: string|null, prev: string|null}} The pagination.
 */
function collectionPagination(data) {
	return {
		total: data.total || 0,
		page: data.page || 1,
		pages:
			data.pages
			|| (data.next ? Math.ceil((data.total || 0) / (data.limit || 20)) : 1),
		limit: data.limit || 20,
		next: data.next || null,
		prev: data.prev || null,
	}
}

/**
 * Facets of a collection response as `{ key: { values: [{value, count}] } }`.
 * Facets without buckets are dropped.
 *
 * @param {object} facets The response facets.
 * @return {object} The transformed facets.
 */
function transformFacets(facets) {
	const transformed = {}
	for (const [key, facet] of Object.entries(facets)) {
		const buckets = facet.buckets || facet.data?.buckets
		if (buckets) {
			transformed[key] = {
				values: buckets.map((b) => ({
					value: b.key ?? b.value,
					count: b.count || 0,
				})),
			}
		}
	}
	return transformed
}

/**
 * The query of the page next to the current one: the server's own link when
 * it gave one, else the page number and limit.
 *
 * @param {{next?: string, prev?: string, page: number, pages: number, limit: number}} pagination The type's pagination.
 * @param {1|-1} step 1 for the next page, -1 for the previous one.
 * @return {object|null} The parameters, or null when there is no such page.
 */
function adjacentPageParams(pagination, step) {
	const link = step > 0 ? pagination.next : pagination.prev
	if (link) {
		return Object.fromEntries(new URL(link).searchParams)
	}
	const { page, pages, limit } = pagination
	if (step > 0 ? page < pages : page > 1) {
		return { _page: page + step, _limit: limit }
	}

	return null
}

/**
 * Mirror a fetched collection into the inner store so any lib-aware
 * component that reads inner.collections sees the latest set. Mirror errors
 * are non-blocking: the outer store is the source of truth for
 * opencatalogi's Vue files.
 *
 * @param {object} store The object store.
 * @param {{type: string, data: object, pagination: object}} fetched The type, response and pagination.
 * @return {void}
 */
function mirrorCollectionIntoInner(store, { type, data, pagination }) {
	try {
		store._ensureInnerType(type)
		const inner = store._inner()
		setInnerCollection(inner, { type, results: data.results || [], pagination })
		if (data.facets) {
			mirrorFacets({ store, inner }, { type, facets: data.facets })
		}
	} catch (mirrorErr) {
		console.warn(`Inner-store mirror skipped for ${type}:`, mirrorErr.message)
	}
}

/**
 * The object a delete call names: the argument itself, or the loaded object a
 * type string and legacy id point at.
 *
 * @param {object} store The object store.
 * @param {{objectItem: object|string, legacyId: (string|undefined)}} target The object, or its type and the legacy id.
 * @return {object} The object to delete.
 */
function loadedForDelete(store, { objectItem, legacyId }) {
	if (typeof objectItem !== 'string') {
		return objectItem
	}
	const resolved = store.objects[objectItem]?.[legacyId]
	if (!resolved) {
		throw new Error(
			`Cannot delete ${objectItem} ${legacyId}: object not loaded in the store`,
		)
	}
	return resolved
}

/**
 * The registrations the settings add to the registry: one per object type the
 * settings name (plus publications) that is not registered yet and resolves.
 *
 * @param {object} settings The store settings.
 * @param {object} registry The registry as it stands.
 * @return {Array<[string, object]>} Pairs of type and registration.
 */
function newRegistrations(settings, registry) {
	const source = registrationSource(settings)
	const types = new Set([...(settings.objectTypes || []), 'publication'])
	return [...types]
		.filter((type) => !registry[type])
		.map((type) => [type, typeRegistration(type, source)])
		.filter(([, registration]) => registration)
}

/**
 * What a type's registration is read from: the settings configuration and the available registers.
 *
 * @param {object} settings The store settings.
 * @return {{configuration: object, registers: Array}} The source.
 */
function registrationSource(settings) {
	return {
		configuration: settings.configuration || {},
		registers: settings.availableRegisters || [],
	}
}

/**
 * Replace one type's collection and pagination on the inner store.
 *
 * @param {object} inner The inner store.
 * @param {{type: string, results: Array<object>, pagination: object}} page The object type, the fetched objects and the pagination of the response.
 * @return {void}
 */
function setInnerCollection(inner, { type, results, pagination }) {
	inner.collections = { ...inner.collections, [type]: results }
	inner.pagination = {
		...inner.pagination,
		[type]: pickPagination(pagination),
	}
}

/**
 * The menu entry of the catalog with this slug.
 *
 * @param {Array<object>} catalogs The catalogs a lookup returned.
 * @param {string} slug The slug asked for.
 * @return {object|null} The menu entry, or null when none matches.
 */
function menuCatalogWithSlug(catalogs, slug) {
	const catalog = catalogs.find(
		(candidate) => candidate && String(candidate.slug) === String(slug),
	)
	return catalog ? toMenuCatalog(catalog) : null
}

/**
 * The four pagination fields the inner store keeps.
 *
 * @param {object} pagination The pagination of a response.
 * @return {{total: number, page: number, pages: number, limit: number}} The kept fields.
 */
function pickPagination({ total, page, pages, limit }) {
	return { total, page, pages, limit }
}

/**
 * Store a type's transformed facets on the store and on its inner store.
 *
 * @param {{store: object, inner: object}} stores The object store and its inner store.
 * @param {{type: string, facets: object}} read The object type and the raw facets of a response.
 * @return {void}
 */
function mirrorFacets({ store, inner }, { type, facets }) {
	const transformed = transformFacets(facets)
	inner.facets = { ...inner.facets, [type]: transformed }
	store.facets = { ...store.facets, [type]: transformed }
}

/**
 * The schema config of an object type from the settings; before they answer,
 * from the pair the page's initial state carries.
 *
 * @param {object|null} settings - The loaded settings, if any
 * @param {string} objectType - The object type
 * @return {{source: string, schema: string, register: string}} The config
 * @throws {Error} When the settings are not loaded and the page carries no pair, or the type is not configured
 */
function settingsSchemaConfig(settings, objectType) {
	if (!settings) {
		return pageSchemaConfig(objectType)
	}

	return configuredSchemaConfig(settings.configuration, objectType)
}

/**
 * The schema config of an object type from the pair the page's initial state carries.
 *
 * @param {string} objectType - The object type
 * @return {{source: string, schema: string, register: string}} The config
 * @throws {Error} When the page carries no pair
 */
function pageSchemaConfig(objectType) {
	const fromPage = initialStateSchemaConfig(objectType)
	if (fromPage) return fromPage
	throw new Error('Settings not loaded')
}

/**
 * The schema config of an object type from the loaded settings configuration.
 *
 * @param {object} config - The settings configuration
 * @param {string} objectType - The object type
 * @return {{source: string, schema: string, register: string}} The config
 * @throws {Error} When the type is not configured
 */
function configuredSchemaConfig(config, objectType) {
	const source = config[`${objectType}_source`]
	const schema = config[`${objectType}_schema`]
	const register = config[`${objectType}_register`]

	if (!source || !schema || !register) {
		throw new Error(`Invalid configuration for object type: ${objectType}`)
	}

	return { source, schema, register }
}

/**
 * The source, schema and register a publication's related reads go to.
 *
 * @param {object} store - The object store
 * @param {{'@self': {schema: *, register: *}}} publication - A complete publication
 * @return {{source: string, schema: string, register: string}} Where the publication lives
 */
function publicationDataOf(store, publication) {
	return {
		source: 'openregister',
		schema: store.extractId(publication['@self'].schema),
		register: store.extractId(publication['@self'].register),
	}
}

/**
 * A copy of an object without one key.
 *
 * @param {object} object - The object
 * @param {string} key - The key to leave out
 * @return {object} The remaining entries
 */
function withoutKey(object, key) {
	const { [key]: _removed, ...remaining } = object

	return remaining
}

/**
 * Reads a type's schema through the inner store and keeps it in the outer one.
 *
 * @param {object} store - The object store
 * @param {string} type - The object type
 * @return {Promise<object|null>} The schema
 */
async function fetchInnerSchema(store, type) {
	store._ensureInnerType(type)
	const schema = await store._inner().fetchSchema(type)
	if (schema) {
		store.schemas = { ...store.schemas, [type]: schema }
	}

	return schema
}

/**
 * Whether a type config names both a schema and a register.
 *
 * @param {object|null|undefined} config - The type config
 * @return {boolean} True when both are named
 */
function hasSchemaAndRegister(config) {
	return Boolean(config?.schema && config?.register)
}

/**
 * Copy collection items into the per-id objects cache, by id or `@self` id.
 *
 * @param {object} store - The object store
 * @param {{type: string, items: Array<object>}} collection - The object type and its items
 * @return {void}
 */
function mirrorIntoObjects(store, { type, items }) {
	if (!store.objects[type]) {
		store.objects[type] = {}
	}
	for (const item of items || []) {
		const itemId = item?.id ?? item?.['@self']?.id
		if (itemId) {
			store.objects[type][itemId] = { ...item }
		}
	}
}

/**
 * A catalog as the navigation and the publications page use it.
 *
 * @param {object} catalog A catalog object from the API.
 * @return {{id: string|null, slug: string, title: string, registers: Array<number>, schemas: Array<number>}} The entry.
 */
function toMenuCatalog(catalog) {
	return {
		id: catalog.id ?? catalog['@self']?.id ?? null,
		slug: String(catalog.slug),
		title: typeof catalog.title === 'string' ? catalog.title : '',
		registers: normaliseIdList(catalog.registers),
		schemas: normaliseIdList(catalog.schemas),
	}
}

/**
 * The id of an object, from its top level or its `@self` metadata.
 *
 * @param {object} obj - The object
 * @return {string|undefined} The id
 */
function objectIdOf(obj) {
	return obj.id || obj['@self']?.id
}

/**
 * The id, register and schema an object names, from its top level or `@self`.
 *
 * @param {object} objectItem - The object
 * @return {{objectId: string, register: *, schema: *}} The references
 * @spec openspec/specs/generic-object-modals/spec.md
 */
function objectRefs(objectItem) {
	return {
		objectId: objectIdOf(objectItem),
		register: objectItem['@self']?.register || objectItem.register,
		schema: objectItem['@self']?.schema || objectItem.schema,
	}
}

/**
 * Send one request to an object's OpenRegister endpoint, throwing
 * `Failed to <action> object: ...` when the response is not ok.
 *
 * @param {{objectId: string, registerId: string, schemaId: string}} target - The object
 * @param {{action: string, init?: object}} request - The action (`delete` uses the object URL itself) and the fetch options, POST by default
 * @return {Promise<Response>} The response
 * @spec openspec/specs/generic-object-modals/spec.md
 */
async function objectRequest(target, request) {
	const suffix = request.action === 'delete' ? '' : `/${request.action}`
	const init = request.init || { method: 'POST' }
	const response = await fetch(
		`/index.php/apps/openregister/api/objects/${target.registerId}/${target.schemaId}/${target.objectId}${suffix}`,
		{ ...init, headers: { ...init.headers, requesttoken: getRequestToken() } },
	)
	if (!response.ok) {
		throw new Error(
			`Failed to ${request.action} object: ${response.status} ${response.statusText}`,
		)
	}
	return response
}

/**
 * The fetch options for a lock: a JSON body only when a process or duration is given.
 *
 * @param {string|null} process - The process name
 * @param {number|null} duration - The duration in seconds
 * @return {object} The fetch options
 * @spec openspec/specs/generic-object-modals/spec.md
 */
function lockRequestInit(process, duration) {
	const body = {}
	if (process) body.process = process
	if (duration) body.duration = duration
	const hasBody = Object.keys(body).length > 0
	return {
		method: 'POST',
		headers: hasBody ? { 'Content-Type': 'application/json' } : undefined,
		body: hasBody ? JSON.stringify(body) : undefined,
	}
}

/**
 * Split settled per-item outcomes into the ones that succeeded and the ones that did not.
 *
 * @param {Array<PromiseSettledResult<object>>} results - The outcomes, each `{ success, id, ... }` when fulfilled
 * @return {{successful: Array, failed: Array}} The outcomes by result
 */
function splitSettled(results) {
	const successful = results
		.filter((r) => r.status === 'fulfilled' && r.value.success)
		.map((r) => r.value)
	const failed = results
		.filter(
			(r) =>
				r.status === 'rejected'
				|| (r.status === 'fulfilled' && !r.value.success),
		)
		.map((r) => r.value || unknownFailure())

	return { successful, failed }
}

/**
 * The outcome recorded for an item whose action rejected without one.
 *
 * @return {{success: boolean, error: string}} The outcome
 */
function unknownFailure() {
	return { success: false, error: 'Unknown error' }
}

/**
 * The register and schema of a publication, read from the object itself.
 *
 * @param {string} type - Object type
 * @param {object} object - The object
 * @return {object|null} Where the publication lives, or null for other types
 */
function publicationSourceOf(type, object) {
	if (type !== 'publication' || !object['@self']) return null
	return {
		source: 'openregister',
		schema: object['@self'].schema,
		register: object['@self'].register,
	}
}

/**
 * Start the reads for every related-data kind an object does not hold yet.
 *
 * @param {object} store - The object store
 * @param {string} type - Object type
 * @param {object} object - The active object
 * @return {Array<Promise>} The started reads
 */
function relatedDataFetches(store, type, object) {
	const publicationData = publicationSourceOf(type, object)
	return ['logs', 'uses', 'used', 'files']
		.filter((dataType) => !store.relatedData[type][dataType])
		.map((dataType) =>
			store.fetchRelatedData({
				type,
				id: object.id,
				dataType,
				params: { _limit: dataType === 'files' ? 500 : 20, _page: 1 },
				publicationData,
			}),
		)
}

/**
 * Record that the action failed on one object and report it.
 *
 * @param {object} store - The object store
 * @param {object} failure - What failed
 * @param {object|string} failure.obj - The object the action failed on
 * @param {string} failure.verb - The action's name, for the console
 * @param {Function|null} failure.onProgress - Called after the object
 * @param {Error} failure.error - What went wrong
 * @return {object} The failed outcome for this object
 */
function recordFailure(store, { obj, verb, onProgress, error }) {
	const objectId = objectIdOf(obj)
	const errorMessage = error.message || 'Unknown error'

	console.error(`Failed to ${verb} object ${objectId}:`, error)

	store.setObjectError(objectId, errorMessage)

	if (onProgress) onProgress(obj, false, errorMessage)

	return { success: false, id: objectId, object: obj, error: errorMessage }
}

/**
 * Run one store action on one object and record how it went.
 *
 * @param {object} store - The object store
 * @param {object} job - What to do, as for applyToEach
 * @param {object|string} job.obj - The object to act on
 * @param {string} job.verb - The action's name, for the console
 * @param {Function} job.act - Performs the action on the object
 * @param {Function} job.idOf - Reads the id of the object
 * @param {Function|null} job.onProgress - Called after the object
 * @return {Promise<object>} The outcome for this object
 */
async function applyToOne(store, { obj, verb, act, idOf, onProgress }) {
	try {
		const objectId = idOf(obj)

		await act(obj)

		store.clearObjectError(objectId)

		if (onProgress) onProgress(obj, true)

		return { success: true, id: objectId, object: obj }
	} catch (error) {
		return recordFailure(store, { obj, verb, onProgress, error })
	}
}

/**
 * Take the objects an action succeeded on out of the selection.
 *
 * @param {object} store - The object store
 * @param {Array<{id: string}>} successful - The succeeded outcomes
 * @return {void}
 */
function deselectSucceeded(store, successful) {
	if (successful.length === 0) return
	const successfulIds = successful.map((r) => r.id)
	store.setSelectedObjects(
		store.selectedObjects.filter((id) => !successfulIds.includes(id)),
	)
}

/**
 * Run one store action on every object at once. Each failure is recorded on
 * its object, the progress callback hears about every object, and the objects
 * that succeeded leave the selection.
 *
 * @param {object} store - The object store
 * @param {Array<object|string>} objects - The objects to act on
 * @param {object} options - What to do
 * @param {string} options.verb - The action's name, for the console
 * @param {Function} options.act - Performs the action on one object
 * @param {Function} [options.idOf] - Reads the id of an object, before acting on it
 * @param {Function|null} [options.onProgress] - Called after each object
 * @return {Promise<{successful: Array, failed: Array}>} Results of the operation
 */
async function applyToEach(store, objects, options) {
	const { idOf = objectIdOf, onProgress = null } = options
	store.clearAllObjectErrors()

	const results = await Promise.allSettled(
		objects.map((obj) =>
			applyToOne(store, { obj, ...options, idOf, onProgress }),
		),
	)

	const { successful, failed } = splitSettled(results)

	deselectSucceeded(store, successful)

	return { successful, failed }
}

/**
 * The metadata columns an object list offers by default, keyed by column,
 * with whether each is shown.
 *
 * @type {{[key: string]: {label: string, key: string, description: string, enabled: boolean}}}
 */
const DEFAULT_METADATA_COLUMNS = {
	name: {
		label: 'Name',
		key: 'name',
		description: 'Display name of the object',
		enabled: true,
	},
	description: {
		label: 'Description',
		key: 'description',
		description: 'Description of the object',
		enabled: false,
	},
	objectId: {
		label: 'ID',
		key: 'id',
		description: 'Unique identifier of the object',
		enabled: false,
	},
	uri: {
		label: 'URI',
		key: 'uri',
		description: 'URI of the object',
		enabled: false,
	},
	version: {
		label: 'Version',
		key: 'version',
		description: 'Version of the object',
		enabled: false,
	},
	register: {
		label: 'Register',
		key: 'register',
		description: 'Register of the object',
		enabled: false,
	},
	schema: {
		label: 'Schema',
		key: 'schema',
		description: 'Schema of the object',
		enabled: false,
	},
	files: {
		label: 'Files',
		key: 'files',
		description: 'Attached files count',
		enabled: true,
	},
	locked: {
		label: 'Locked',
		key: 'locked',
		description: 'Whether the object is locked',
		enabled: false,
	},
	organization: {
		label: 'Organization',
		key: 'organization',
		description: 'Organization owning the object',
		enabled: false,
	},
	validation: {
		label: 'Validation',
		key: 'validation',
		description: 'Validation status of the object',
		enabled: false,
	},
	owner: {
		label: 'Owner',
		key: 'owner',
		description: 'Owner of the object',
		enabled: false,
	},
	application: {
		label: 'Application',
		key: 'application',
		description: 'Application of the object',
		enabled: false,
	},
	folder: {
		label: 'Folder',
		key: 'folder',
		description: 'Folder of the object',
		enabled: false,
	},
	geo: {
		label: 'Geo',
		key: 'geo',
		description: 'Geographic information',
		enabled: false,
	},
	retention: {
		label: 'Retention',
		key: 'retention',
		description: 'Retention policy',
		enabled: false,
	},
	size: {
		label: 'Size',
		key: 'size',
		description: 'Size of the object',
		enabled: false,
	},
	published: {
		label: 'Published',
		key: 'published',
		description: 'Publication date',
		enabled: false,
	},
	depublished: {
		label: 'Depublished',
		key: 'depublished',
		description: 'Depublication date',
		enabled: false,
	},
	deleted: {
		label: 'Deleted',
		key: 'deleted',
		description: 'Deletion date',
		enabled: false,
	},
	created: {
		label: 'Created',
		key: 'created',
		description: 'Creation date and time',
		enabled: false,
	},
	updated: {
		label: 'Updated',
		key: 'updated',
		description: 'Last update date and time',
		enabled: false,
	},
}

/**
 * A fresh copy of the default metadata columns, so each store can toggle
 * its own.
 *
 * @return {{[key: string]: {label: string, key: string, description: string, enabled: boolean}}} The columns
 */
function defaultMetadataColumns() {
	return Object.fromEntries(
		Object.entries(DEFAULT_METADATA_COLUMNS).map(([column, definition]) => [
			column,
			{ ...definition },
		]),
	)
}

/**
 * The menu catalog read already in flight that a caller newer than
 * `freshAfter` may share, or undefined when a new read must start.
 *
 * @param {number} freshAfter - Sequence number the shared read must exceed
 * @param {Array|null} known - Catalogs the caller already holds, or null
 * @return {Promise|undefined} The shared read
 */
function sharedMenuCatalogRead(freshAfter, known) {
	if (menuCatalogsWalk && menuCatalogsWalk.started > freshAfter) {
		return menuCatalogsWalk.promise
	}
	return known === null ? joinedBareCatalogRead(freshAfter) : undefined
}

/**
 * The bare catalog read already in flight that a caller newer than
 * `freshAfter` joins, or undefined when there is none.
 *
 * @param {number} freshAfter - Sequence number the shared read must exceed
 * @return {Promise|undefined} The menu read of that bare read
 */
function joinedBareCatalogRead(freshAfter) {
	if (pendingBareCatalogRead && pendingBareCatalogRead.started > freshAfter) {
		pendingBareCatalogRead.joined = true
		return pendingBareCatalogRead.menu
	}
	return undefined
}

/**
 * Start the catalog read beside the settings read when the page's initial
 * state already carries the catalog's register and schema, so the
 * navigation's source does not wait for the settings.
 *
 * @param {object} store - The object store
 * @param {object} options - preloadCollections options
 * @return {Promise|null} The read, or null when it is not started early
 */
function earlyCatalogRead(store, options) {
	const early =
		!store.settings
		&& typeof options.later === 'function'
		&& initialStateSchemaConfig('catalog')
	if (!early) {
		return null
	}
	return store.fetchCollection('catalog').catch((error) => {
		// eslint-disable-next-line no-console
		console.warn('Failed to preload collection for type catalog:', error)
	})
}

/**
 * Preload every registered type: all at once, or (with `options.later`) the
 * catalog first, then the callback, then the other types.
 *
 * @param {object} store - The object store
 * @param {{options: object, earlyCatalogs: (Promise|null)}} preload - The preloadCollections options and the catalog read started early, if any
 * @return {Promise<void>}
 */
async function preloadInOrder(store, { options, earlyCatalogs }) {
	const types = store.objectTypes
	if (typeof options.later !== 'function') {
		await preloadTypes(store, types)
		return
	}
	const isCatalog = (type) => type === 'catalog'
	await (earlyCatalogs || preloadTypes(store, types.filter(isCatalog)))
	await options.later()
	await preloadTypes(
		store,
		types.filter((type) => !isCatalog(type)),
	)
}

/**
 * Preload the collection of every type, logging (not throwing) a failure.
 *
 * @param {object} store - The object store
 * @param {Array<string>} types - Object types to read
 * @return {Promise} Settles when every read has settled
 */
function preloadTypes(store, types) {
	return Promise.allSettled(
		types.map(async (type) => {
			try {
				await store.fetchCollection(type)
			} catch (error) {
				console.warn(`Failed to preload collection for type ${type}:`, error)
			}
		}),
	)
}

/**
 * The state a fresh object store starts with.
 *
 * @return {object} The initial state.
 */
function initialObjectState() {
	return {
		/** @type {{objectTypes: Array<string>, configuration: {[key: string]: any}}|null} */
		settings: null,
		// Whether settings.availableRegisters carries full schemas (properties, required, ...)
		// rather than the {id, uuid, slug, title} summaries the page boot reads.
		fullSchemasLoaded: false,
		...initialObjectCollectionState(),
		...initialObjectSelectionState(),
	}
}

/**
 * The per-type maps (data, status and lookups) a fresh object store starts with.
 *
 * @return {object} The initial per-type state.
 */
function initialObjectCollectionState() {
	return {
		/** @type {{[key: string]: {[key: string]: any}}} */
		objects: {},
		/** @type {{[key: string]: {results: Array<any>}}} */
		collections: {},
		/** @type {{[key: string]: boolean}} */
		loading: {},
		/** @type {{[key: string]: string|null}} */
		errors: {},
		/** @type {{[key: string]: any}} */
		activeObjects: {},
		/** @type {{[key: string]: {logs: Array<any>, uses: any, used: any, files: any}}} */
		relatedData: {},
		/** @type {{[key: string]: string}} */
		searchTerms: {},
		/** @type {{[key: string]: ReturnType<typeof setTimeout>|null}} */
		searchDebounceTimers: {},
		/** @type {{[key: string]: {total: number, page: number, pages: number, limit: number, next: string|null, prev: string|null}}} */
		pagination: {},
		/** @type {{[key: string]: boolean|null}} */
		success: {},
		...initialObjectLookups(),
	}
}

/**
 * The type registry, schema and facet lookups a fresh object store starts with.
 *
 * @return {object} The initial lookup state.
 */
function initialObjectLookups() {
	return {
		/** @type {{[key: string]: {schema: string, register: string}}} */
		objectTypeRegistry: {},
		/** @type {{[key: string]: object}} */
		schemas: {},
		/** @type {{[key: string]: object}} */
		facets: {},
	}
}

/**
 * The selection, error and column state a fresh object store starts with.
 *
 * @return {object} The initial selection and column state.
 */
function initialObjectSelectionState() {
	return {
		/** @type {Array<string>} */
		selectedObjects: [],
		/** @type {Array<string>} */
		selectedAttachments: [],
		/** @type {{[key: string]: string}} */
		objectErrors: {},
		/** @type {{[key: string]: {label: string, key: string, description: string, enabled: boolean}}} */
		metadata: defaultMetadataColumns(),
		/** @type {{[key: string]: {label: string, key: string, description: string, enabled: boolean}}} */
		properties: {},
		/** @type {{[key: string]: boolean}} */
		columnFilters: {},
		/** @type {Array<{id: string|null, slug: string, title: string}>} */
		menuCatalogs: [],
	}
}

/**
 * Store for managing objects in OpenCatalogi.
 *
 * This store is a thin wrapper around `@conduction/nextcloud-vue`'s
 * `useObjectStore`. CRUD operations delegate to the inner lib store; all
 * opencatalogi-specific behaviour (active-object map, related-data fan-out,
 * settings + dynamic type registration, columnFilters, mass operations,
 * attachment publish/depublish, per-object errors, search debounce, lifecycle
 * signature shims, cross-schema createObject override) lives in the outer
 * wrapper because the lib does not cover it.
 *
 * @module Store
 * @package
 * @author Ruben Linde
 * @copyright 2024
 * @license EUPL-1.2
 * @version 2.0.0
 * @see {@link https://github.com/opencatalogi/opencatalogi}
 */
export const useObjectStore = defineStore('object', {
	state: initialObjectState,

	getters: {
		/**
		 * Get object types from settings
		 *
		 * @param {ObjectState} state - Store state
		 * @return {Array<string>}
		 */
		objectTypes: (state) => state.settings?.objectTypes || [],

		/**
		 * Get available registers from settings
		 *
		 * @param {ObjectState} state - Store state
		 * @return {Array<{id: string, title: string, schemas: Array<{id: string, title: string}>}>}
		 */
		availableRegisters: (state) => state.settings?.availableRegisters || [],

		/**
		 * Get available schemas from settings
		 *
		 * @param {ObjectState} state - Store state
		 * @return {Array<{id: string, title: string, registerId: string, registerTitle: string}>}
		 */
		availableSchemas: (state) => {
			if (!state.settings?.availableRegisters) return []
			return state.settings.availableRegisters.flatMap((register) =>
				register.schemas.map((schema) => ({
					...schema,
					registerId: register.id,
					registerTitle: register.title,
				})),
			)
		},

		/**
		 * Get loading state for specific type
		 *
		 * @param {ObjectState} state - Store state
		 * @return {(type: string) => boolean}
		 */
		isLoading: (state) => (type) => state.loading[type] || false,

		/**
		 * Get error for specific type
		 *
		 * @param {ObjectState} state - Store state
		 * @return {(type: string) => string|null}
		 */
		getError: (state) => (type) => state.errors[type] || null,

		/**
		 * Get collection for specific type — preserves the historical
		 * `{ results: [...] }` shape used by all opencatalogi Vue files.
		 *
		 * @param {ObjectState} state - Store state
		 * @return {(type: string) => {results: Array<any>}}
		 */
		getCollection: (state) => (type) => {
			return state.collections[type] || { results: [] }
		},

		/**
		 * Get search term for specific type
		 *
		 * @param {ObjectState} state - Store state
		 * @return {(type: string) => string}
		 */
		getSearchTerm: (state) => (type) => state.searchTerms[type] || '',

		/**
		 * Get single object
		 *
		 * @param {ObjectState} state - Store state
		 * @return {(type: string, id: string) => object | null}
		 */
		getObject: (state) => (type, id) => state.objects[type]?.[id] || null,

		/**
		 * Get active object for type
		 *
		 * @param {ObjectState} state - Store state
		 * @return {(type: string) => object | null}
		 */
		getActiveObject: (state) => (type) => state.activeObjects[type] || null,

		/**
		 * Get related data for active object
		 *
		 * @param {ObjectState} state - Store state
		 * @return {(type: string, dataType: string) => object | null}
		 */
		getRelatedData: (state) => (type, dataType) =>
			state.relatedData[type]?.[dataType] || null,

		/**
		 * Get pagination info for type
		 *
		 * @param {ObjectState} state - Store state
		 * @return {(type: string) => {total: number, page: number, pages: number, limit: number}}
		 */
		getPagination: (state) => (type) => {
			if (state.pagination[type]) {
				return state.pagination[type]
			}
			// Default limit depends on the data type
			const defaultLimit = type.includes('files') ? 500 : 20
			return { total: 0, page: 1, pages: 1, limit: defaultLimit }
		},

		/**
		 * Check if there are more pages to load for type
		 *
		 * @param {ObjectState} state - Store state
		 * @return {(type: string) => boolean}
		 */
		hasMorePages: (state) => (type) => {
			const pagination = state.pagination[type]
			return pagination
				? pagination.next !== null || pagination.page < pagination.pages
				: false
		},

		/**
		 * Check if there are previous pages available
		 *
		 * @param {ObjectState} state - Store state
		 * @return {(type: string) => boolean}
		 */
		hasPreviousPages: (state) => (type) => {
			const pagination = state.pagination[type]
			return pagination
				? pagination.prev !== null || pagination.page > 1
				: false
		},

		/**
		 * Get audit trails for type
		 *
		 * @param {ObjectState} state - Store state
		 * @return {(type: string) => Array<any>}
		 */
		getAuditTrails: (state) => (type) => state.relatedData[type]?.logs || [],

		/**
		 * Get state for specific type
		 *
		 * @param {ObjectState} state - Store state
		 * @return {(type: string) => {success: boolean|null, error: string|null}}
		 */
		getState: (state) => (type) => ({
			success: state.success[type] || null,
			error: state.errors[type] || null,
		}),

		/**
		 * Get object type configuration for a schema slug
		 *
		 * @param {ObjectState} state - Store state
		 * @return {(slug: string) => {schema: string, register: string}|null}
		 */
		getObjectType: (state) => (slug) => state.objectTypeRegistry[slug] || null,

		/**
		 * Check if an object type exists
		 *
		 * @param {ObjectState} state - Store state
		 * @return {(slug: string) => boolean}
		 */
		hasObjectType: (state) => (slug) => !!state.objectTypeRegistry[slug],

		/**
		 * Get enabled metadata columns
		 *
		 * @param {ObjectState} state - Store state
		 * @return {Array<{id: string, label: string, key: string, description: string}>}
		 */
		enabledMetadata: (state) => {
			return Object.entries(state.metadata)
				.filter(([_, meta]) => meta.enabled)
				.map(([id, meta]) => ({ id: `meta_${id}`, ...meta }))
		},

		/**
		 * Get enabled property columns
		 *
		 * @param {ObjectState} state - Store state
		 * @return {Array<{id: string, label: string, key: string, description: string}>}
		 */
		enabledProperties: (state) => {
			return Object.entries(state.properties)
				.filter(([_, prop]) => prop.enabled)
				.map(([key, prop]) => ({ id: `prop_${key}`, key, ...prop }))
		},

		/**
		 * Get all enabled columns (metadata + properties)
		 *
		 * @param {ObjectState} state - Store state
		 * @return {Array<{id: string, label: string, key: string, description: string}>}
		 */
		enabledColumns: (state) => {
			const metadata = Object.entries(state.metadata)
				.filter(([_, meta]) => meta.enabled)
				.map(([id, meta]) => ({ id: `meta_${id}`, ...meta }))

			const properties = Object.entries(state.properties)
				.filter(([_, prop]) => prop.enabled)
				.map(([key, prop]) => ({ id: `prop_${key}`, key, ...prop }))

			return [...metadata, ...properties]
		},

		/**
		 * Check if all objects are selected
		 *
		 * @param {ObjectState} state - Store state
		 * @return {boolean}
		 */
		isAllSelected: (state) => {
			const publicationCollection = state.collections.publication
			if (!publicationCollection?.results?.length) return false
			return publicationCollection.results.every((pub) =>
				state.selectedObjects.includes(pub['@self']?.id || pub.id),
			)
		},
	},

	actions: {
		/**
		 * Lazily resolve the inner lib store. The inner store is a Pinia
		 * composable; calling it without an explicit Pinia instance picks up
		 * the active one (which is the same one the outer store uses).
		 *
		 * @return {object} The inner store instance
		 * @private
		 */
		/** @spec openspec/specs/generic-object-modals/spec.md */
		_inner() {
			return useInnerObjectStore()
		},

		/**
		 * Mirror an object type registration into the inner store so its
		 * CRUD calls know which register/schema to target. Idempotent.
		 *
		 * @param {string} type - The type slug
		 * @private
		 */
		/**
		 * @param type
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		_ensureInnerType(type) {
			const inner = this._inner()
			if (inner.objectTypeRegistry?.[type]) return

			const config = this._innerTypeConfig(type)
			if (!hasSchemaAndRegister(config)) return
			inner.registerObjectType(
				type,
				String(config.schema),
				String(config.register),
			)
		},

		/**
		 * The register and schema to wire a type into the inner store with.
		 * Resolve register/schema from outer registry first; fall back to
		 * `getSchemaConfig` so apps that drive type configuration purely
		 * through `settings.configuration` (without `availableRegisters`)
		 * still wire the inner store correctly.
		 *
		 * @param {string} type - The object type
		 * @return {object|null} The config, null when there is none yet
		 */
		_innerTypeConfig(type) {
			const config = this.objectTypeRegistry[type]
			if (hasSchemaAndRegister(config)) return config
			try {
				return this.getSchemaConfig(type)
			} catch {
				// settings not loaded yet, or no config — caller will
				// retry once settings are fetched
				return null
			}
		},

		/**
		 * Set collection for type
		 *
		 * @param {string} type - Object type
		 * @param {Array} results - Collection results
		 * @param {boolean} append - Whether to append results to existing collection
		 */
		/**
		 * @param type
		 * @param results
		 * @param append
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		setCollection(type, results, append = false) {
			// Initialize if needed
			if (!this.collections[type] || !append) {
				this.collections[type] = { results: [] }
			}

			// Update the collection using reactive assignment
			const newResults = append
				? [...(this.collections[type].results || []), ...results]
				: results

			this.collections = {
				...this.collections,
				[type]: { results: newResults },
			}

			// Mirror results into the per-id objects cache so lookups like
			// copyObject's this.objects[type][id] work for callers (e.g. catalog.js
			// fetchPublications) that bypass fetchCollection.
			mirrorIntoObjects(this, { type, items: newResults })
		},

		/**
		 * Set loading state for type
		 *
		 * @param {string} type - Object type
		 * @param {boolean} isLoading - Loading state
		 */
		setLoading(type, isLoading) {
			this.loading = { ...this.loading, [type]: isLoading }
		},

		/**
		 * Set error for type
		 *
		 * @param {string} type - Object type
		 * @param {string|null} error - Error message
		 */
		/**
		 * @param type
		 * @param error
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		setError(type, error) {
			this.errors = { ...this.errors, [type]: error }
			if (error) {
				console.error('Error set for type:', type, error)
			}
		},

		/**
		 * Set active object for type and fetch related data
		 *
		 * @param {string} type - Object type
		 * @param {object} object - Object to set as active
		 * @return {Promise<void>}
		 */
		/**
		 * @param type
		 * @param object
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async setActiveObject(type, object) {
			// Update using reactive assignment
			this.activeObjects = { ...this.activeObjects, [type]: object }

			// Initialize related data structure if not exists
			this.relatedData = {
				...this.relatedData,
				[type]: { logs: null, uses: null, used: null, files: null },
			}

			// Fetch related data in parallel
			if (object?.id) {
				await Promise.all(relatedDataFetches(this, type, object))
			}
		},

		/**
		 * Clear active object for type
		 *
		 * @param {string} type - Object type
		 */
		/**
		 * @param type
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		clearActiveObject(type) {
			this.activeObjects = { ...this.activeObjects, [type]: null }
			this.relatedData = {
				...this.relatedData,
				[type]: { logs: null, uses: null, used: null, files: null },
			}
		},

		/**
		 * Register a new object type
		 *
		 * @param {string} slug - The schema slug to use as type identifier
		 * @param {string} schema - The schema ID
		 * @param {string} register - The register ID
		 * @return {Promise<void>}
		 */
		/**
		 * @param slug
		 * @param schema
		 * @param register
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async registerObjectType(slug, schema, register) {
			if (this.objectTypeRegistry[slug]) {
				return
			}

			// Add the object type configuration
			this.objectTypeRegistry = {
				...this.objectTypeRegistry,
				[slug]: { schema, register },
			}

			// Initialize the collection for this type
			if (!this.collections[slug]) {
				this.collections = { ...this.collections, [slug]: { results: [] } }
			}

			// Mirror into inner store
			this._ensureInnerType(slug)

			// Fetch the initial collection
			await this.fetchCollection(slug)
		},

		/**
		 * Fetch and cache the JSON Schema for a registered object type.
		 * Required by useListView composable for CnIndexSidebar integration.
		 *
		 * @param {string} type - The object type slug
		 * @return {Promise<object|null>} The schema object or null on failure
		 */
		/**
		 * @param type
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async fetchSchema(type) {
			if (this.schemas[type]) {
				return this.schemas[type]
			}
			// Ensure settings (and type registration) are loaded, unless the
			// page carries this type's register and schema: then the schema
			// read goes out beside the settings read instead of after it.
			if (!this.settings) await this._settingsBefore(type)
			const config =
				this.objectTypeRegistry[type]
				|| (this.settings ? null : initialStateSchemaConfig(type))
			if (!config?.schema) {
				return null
			}
			return fetchInnerSchema(this, type)
		},

		/**
		 * Unregister an object type
		 *
		 * @param {string} slug - The schema slug to unregister
		 */
		/**
		 * @param slug
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		unregisterObjectType(slug) {
			if (!this.objectTypeRegistry[slug]) {
				return
			}

			// Remove the object type configuration
			this.objectTypeRegistry = withoutKey(this.objectTypeRegistry, slug)

			// Clear associated data
			for (const field of ['collections', 'activeObjects', 'relatedData']) {
				if (this[field][slug]) {
					this[field] = withoutKey(this[field], slug)
				}
			}

			// Mirror unregister into inner store
			const inner = this._inner()
			if (inner.objectTypeRegistry?.[slug]) {
				inner.unregisterObjectType(slug)
			}
		},

		/**
		 * Get schema configuration for object type
		 *
		 * @param {string} objectType - Type of object
		 * @return {{source: string, schema: string, register: string}}
		 * @throws {Error} If settings not found or invalid configuration
		 */
		/**
		 * @param objectType
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		getSchemaConfig(objectType) {
			// First check if this is a registered object type
			let objectTypeConfig = this.objectTypeRegistry[objectType]
			if (objectTypeConfig) {
				return registeredSchemaConfig(objectTypeConfig)
			}

			// If settings are loaded but types aren't registered yet, register now
			if (this.settings && Object.keys(this.objectTypeRegistry).length === 0) {
				this._registerTypesFromSettings()
				objectTypeConfig = this.objectTypeRegistry[objectType]
				if (objectTypeConfig) {
					return registeredSchemaConfig(objectTypeConfig)
				}
			}

			return settingsSchemaConfig(this.settings, objectType)
		},

		/**
		 * Constructs the API endpoint URL for objects.
		 *
		 * Kept local because opencatalogi exposes related-data endpoints
		 * (logs/audit-trails, uses, used, files) under the same base URL,
		 * and supports a `publicationData` override + `_source=database`
		 * for non-Solr-indexed types. The lib's URL builder doesn't model
		 * this surface.
		 *
		 * @param {string} type - Object type
		 * @param {string|null} id - Object ID (optional)
		 * @param {string|null} action - Additional action (e.g., 'logs', 'uses') (optional)
		 * @param {object} params - Query parameters
		 * @param {object|null} publicationData - Publication data if used should be provided as object with schema and register keys (optional)
		 * @return {string} The constructed URL
		 * @private
		 */
		/**
		 * @param type
		 * @param id
		 * @param action
		 * @param params
		 * @param publicationData
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		_constructApiUrl(
			type,
			id = null,
			action = null,
			params = {},
			publicationData = null,
		) {
			const config = publicationData || this.getSchemaConfig(type)
			const path = objectApiPath(config, { id, action })
			return `${path}?${objectApiQuery(params)}`
		},

		/**
		 * Fetch collection of objects.
		 *
		 * Delegates to the inner lib store via `_inner().fetchCollection`,
		 * then mirrors results back into the outer store's
		 * `{ results: [...] }` shape and full pagination object.
		 *
		 * @param {string} type - Object type
		 * @param {object} params - Query parameters
		 * @param {boolean|{append?: boolean}} options - Append to the existing collection: `true`, or the library's `{ append: true }`
		 * @return {Promise<void>}
		 */
		/**
		 * @param type
		 * @param params
		 * @param options
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		fetchCollection(type, params = {}, options = false) {
			// nextcloud-vue's useListView passes an options object ({ outcome }, or
			// { append: true } for load-more); read as a boolean it made every list
			// read append to the collection already held (Catalogs showed 7 rows twice).
			const append = options === true || options?.append === true
			if (append || !isBareFetch(params)) {
				return this._fetchCollection(type, params, append)
			}
			const shared = bareCollectionReads.get(type)
			if (shared) return shared
			const read = this._fetchCollection(type, params, append).finally(() => {
				if (bareCollectionReads.get(type) === read)
					bareCollectionReads.delete(type)
			})
			bareCollectionReads.set(type, read)
			return read
		},

		/**
		 * One collection read; callers go through fetchCollection.
		 *
		 * @param {string} type - Object type
		 * @param {object} params - Query parameters
		 * @param {boolean} append - Whether to append results to existing collection
		 * @return {Promise<void>}
		 * @private
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async _fetchCollection(type, params = {}, append = false) {
			const fetchStarted = ++menuCatalogsSequence
			const refreshesMenu =
				type === 'catalog' && !append && isBareFetch(params)
			const handOverMenu = refreshesMenu
				? startMenuRefresh(fetchStarted)
				: () => {}
			this.setLoading(type, true)
			this.setState(type, { success: null, error: null })

			try {
				const data = await readCollection(this, { type, params, append })
				if (refreshesMenu) {
					refreshMenuFromRead(this, { fetchStarted, data, handOverMenu })
				}
			} catch (error) {
				console.error(`Error fetching ${type} collection:`, error)
				this.setState(type, { success: false, error: error.message })
				throw error
			} finally {
				this.setLoading(type, false)
				if (refreshesMenu) {
					handOverFailedRead(this, { fetchStarted, handOverMenu })
				}
			}
		},

		/**
		 * Load every catalog the user can access into `menuCatalogs`, which the
		 * navigation renders one entry per catalog from.
		 *
		 * Kept apart from `collections.catalog` because the Catalogs page
		 * overwrites that collection with one searched, paged slice. This walks
		 * every page and keeps only catalogs with a slug (the publications route
		 * needs one).
		 *
		 * A call joins a walk already in flight when that walk started after
		 * `freshAfter`, so concurrent reloads share one walk. Otherwise it starts
		 * a new walk, and a walk that a newer one has overtaken is discarded.
		 *
		 * With `known`, the catalogs a read already holds in full, no request is
		 * sent: those catalogs are the entries, taking the same turn as a walk.
		 *
		 * @param {number} [freshAfter] Sequence number the joined walk must have started after; by default the call always starts a new walk.
		 * @param {Array<object>|null} [known] Every catalog, as a complete catalog read answered them; null walks the list.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/retrofit-2026-05-26-app-shell-settings/spec.md#requirement-catalog-driven-main-menu-req-shell-004
		 */
		fetchMenuCatalogs(freshAfter = ++menuCatalogsSequence, known = null) {
			const shared = sharedMenuCatalogRead(freshAfter, known)
			if (shared) {
				return shared
			}

			const started = ++menuCatalogsSequence
			const isCurrent = () => menuCatalogsWalk?.started === started
			const source = this._menuCatalogSource(known)
			const promise = source
				.then((catalogs) => {
					if (isCurrent()) {
						this.menuCatalogs = catalogs
					}
				})
				.finally(() => {
					if (isCurrent()) {
						menuCatalogsWalk = null
					}
				})
			menuCatalogsWalk = { started, promise }
			return promise
		},

		/**
		 * The catalogs a read already holds, or a walk of the catalog list.
		 *
		 * @param {Array<object>|null} known Catalogs from a complete read, or null.
		 * @return {Promise<Array<object>>} The menu catalogs.
		 * @private
		 * @spec openspec/specs/retrofit-2026-05-26-app-shell-settings/spec.md#requirement-catalog-driven-main-menu-req-shell-004
		 */
		_menuCatalogSource(known) {
			return Array.isArray(known)
				? Promise.resolve(toMenuCatalogs(known))
				: this._walkMenuCatalogs()
		},

		/**
		 * Fetch every page of the catalog list, as menu entries' source data.
		 *
		 * @return {Promise<Array<{id: string|null, slug: string, title: string, registers: Array<number>, schemas: Array<number>}>>}
		 * @private
		 *
		 * @spec openspec/specs/retrofit-2026-05-26-app-shell-settings/spec.md#requirement-catalog-driven-main-menu-req-shell-004
		 */
		async _walkMenuCatalogs() {
			if (!this.settings) await this._settingsBefore('catalog')

			const results = []
			let page = 1
			let pages
			do {
				const data = await fetchMenuCatalogPage(this, page)
				const pageResults = resultsOf(data)
				results.push(...pageResults)
				pages = menuCatalogPageCount(data)
				if (pageResults.length === 0) break
				page++
			} while (page <= pages && page <= MENU_CATALOGS_MAX_PAGES)

			return toMenuCatalogs(results)
		},

		/**
		 * Look up one catalog by slug, in the shape of a `menuCatalogs` entry.
		 *
		 * For a catalog the menu list does not hold (yet). Leaves `menuCatalogs`
		 * alone.
		 *
		 * @param {string} slug The catalog slug.
		 * @return {Promise<{id: string|null, slug: string, title: string, registers: Array<number>, schemas: Array<number>}|null>} The catalog, or null when no catalog has this slug.
		 *
		 * @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003
		 */
		async fetchMenuCatalogBySlug(slug) {
			if (!this.settings) await this._settingsBefore('catalog')

			const response = await fetch(
				this._constructApiUrl('catalog', null, null, {
					slug,
					_limit: 2,
					_source: 'database',
				}),
			)
			if (!response.ok) throw new Error('Failed to fetch the catalog')

			return menuCatalogWithSlug(resultsOf(await response.json()), slug)
		},

		/**
		 * Fetch single object — delegates to the inner lib store
		 * (the same `fetchObject` that decidesk #162 was missing) and
		 * mirrors the result into the outer cache.
		 *
		 * @param {string} type - Object type
		 * @param {string} id - Object ID
		 * @param {object} params - Query parameters (currently unused; lib does not accept query params)
		 * @return {Promise<void>}
		 */
		/**
		 * @param type
		 * @param id
		 * @param params
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async fetchObject(type, id, params = {}) {
			this.setLoading(`${type}_${id}`, true)
			this.setState(type, { success: null, error: null })

			try {
				await loadObjectThroughInner(this, { type, id })
			} catch (error) {
				console.error(`Error fetching ${type} object:`, error)
				this.setState(type, { success: false, error: error.message })
				throw error
			} finally {
				this.setLoading(`${type}_${id}`, false)
			}
			return this.objects[type]?.[id]
		},

		/**
		 * Fetch related data for object
		 *
		 * @param {string} type - Object type
		 * @param {string} id - Object ID
		 * @param {string} dataType - Type of related data (logs, uses, used, files)
		 * @param {object} params - Query parameters
		 * @param {object|null} publicationData - Publication data with schema and register info (optional)
		 * @return {Promise<void>}
		 */
		/**
		 * @param type
		 * @param type.type
		 * @param id
		 * @param type.id
		 * @param dataType
		 * @param type.dataType
		 * @param params
		 * @param type.params
		 * @param publicationData
		 * @param type.publicationData
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async fetchRelatedData({
			type,
			id,
			dataType,
			params = {},
			publicationData = null,
		}) {
			await trackRelatedData(this, {
				type,
				id,
				dataType,
				params,
				publicationData,
			})
		},

		/**
		 * Wait for the settings before a read of `type`, unless the page's
		 * initial state (or an earlier registration) already gives its
		 * register and schema: then the settings read is only started.
		 *
		 * @param {string} type - Object type
		 * @return {Promise<void>}
		 * @private
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		_settingsBefore(type) {
			if (this.settings) return Promise.resolve()
			if (this.objectTypeRegistry[type] || initialStateSchemaConfig(type)) {
				this.fetchSettings().catch(() => {})
				return Promise.resolve()
			}
			return this.fetchSettings()
		},

		/**
		 * Fetch and update settings
		 *
		 * @return {Promise<void>}
		 */
		/** @spec openspec/specs/generic-object-modals/spec.md */
		fetchSettings() {
			if (!settingsRequest) {
				settingsRequest = this._loadSettings().finally(() => {
					settingsRequest = null
				})
			}
			return settingsRequest
		},

		/**
		 * One settings read; callers go through fetchSettings.
		 *
		 * @return {Promise<void>}
		 * @private
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async _loadSettings() {
			try {
				// Every page reads the settings; it asks for schema summaries so the
				// answer does not carry every schema of every register. A store that
				// already holds the full schemas keeps reading them in full.
				const response = await fetch(
					this.fullSchemasLoaded
						? SETTINGS_URL
						: `${SETTINGS_URL}?schemas=summary`,
				)
				if (!response.ok) throw new Error('Failed to fetch settings')
				this.settings = await response.json()
				// Register types immediately so useListView.fetchSchema works
				this._registerTypesFromSettings()
			} catch (error) {
				console.error('Error fetching settings:', error)
				throw error
			}
		},

		/**
		 * Read the settings with the full schemas (properties, required, lifecycle),
		 * once per store. Forms and checks that read a schema's properties from
		 * `availableSchemas` call this first; the page boot reads summaries only.
		 * A failed read keeps the summaries and is not thrown.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		ensureFullSchemas() {
			if (this.fullSchemasLoaded) return Promise.resolve()
			if (!fullSchemasRequest) {
				fullSchemasRequest = this._loadFullSchemas().finally(() => {
					fullSchemasRequest = null
				})
			}
			return fullSchemasRequest
		},

		/**
		 * One full-schema settings read; callers go through ensureFullSchemas.
		 *
		 * @return {Promise<void>}
		 * @private
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async _loadFullSchemas() {
			try {
				const response = await fetch(SETTINGS_URL)
				if (!response.ok) throw new Error('Failed to fetch settings')
				this.settings = await response.json()
				this.fullSchemasLoaded = true
				this._registerTypesFromSettings()
			} catch {
				// Keep the summaries: the forms then show what they show without a
				// schema's properties, and the next ensureFullSchemas() asks again.
			}
		},

		/**
		 * Create new object
		 *
		 * @param {string} type - Object type
		 * @param {object} data - Object data
		 * @param {object|null} publicationData - Optional override with explicit { register, schema } so copies/creates target the source's actual schema instead of the type's default config
		 * @return {Promise<object>}
		 */
		/**
		 * @param type
		 * @param data
		 * @param publicationData
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async createObject(type, data, publicationData = null) {
			return runObjectWrite(this, {
				type,
				key: `${type}_create`,
				verb: 'creating',
				perform: () => postNewObject(this, { type, data, publicationData }),
			})
		},

		/**
		 * Save (create or update) an arbitrary object that carries its own
		 * register/schema in `@self`. Distinct signature from the lib's
		 * `saveObject(type, data)` — kept verbatim because Vue files rely
		 * on `objectStore.saveObject(item, { register, schema })`.
		 *
		 * @param {object} objectItem - The object to save
		 * @param {{register: string|object, schema: string|object}} options - Register/schema config
		 * @return {Promise<{response: Response, data: object}>}
		 */
		/**
		 * @param objectItem
		 * @param root0
		 * @param root0.register
		 * @param root0.schema
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async saveObject(objectItem, { register, schema }) {
			if (!objectItem || !register || !schema) {
				throw new Error('Object item, register and schema are required')
			}

			const ids = objectSaveIds(this, { register, schema })
			const isNewObject = !objectItem['@self']?.id
			const endpoint = objectSaveEndpoint(objectItem, ids)
			stampObjectUpdated(objectItem)

			try {
				return await sendObjectSave(endpoint, { objectItem, isNewObject })
			} catch (error) {
				console.error('Error saving object:', error)
				throw error
			}
		},

		/**
		 * Update existing object
		 *
		 * @param {string} type - Object type
		 * @param {string} id - Object ID
		 * @param {object} data - Updated object data
		 * @return {Promise<object>}
		 */
		/**
		 * @param type
		 * @param id
		 * @param data
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async updateObject(type, id, data) {
			return runObjectWrite(this, {
				type,
				key: `${type}_${id}`,
				verb: 'updating',
				perform: () => putExistingObject(this, { type, id, data }),
			})
		},

		/**
		 * Write one language's translation of an object's translatable fields
		 * through OpenRegister's `X-Translation-Target-Language`
		 * (publication-translations REQ-PTR-003). Only the given fields change.
		 *
		 * @param {string} url - The OpenRegister object URL
		 * @param {{fields: object, language: string}} translation - The fields and their language
		 * @return {Promise<boolean>} Whether the translation was stored
		 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-an-editor-writes-a-translation-on-the-edit-page-req-ptr-003
		 */
		async saveObjectTranslation(url, { fields, language }) {
			try {
				const response = await fetch(
					url,
					translationSaveOptions(fields, language, getRequestToken()),
				)
				return response.ok
			} catch {
				return false
			}
		},

		/**
		 * Extract ID from a value that can be either a primitive or an object
		 *
		 * @param {string|number|object} value - The value to extract ID from
		 * @return {string|number} The extracted ID
		 */
		/**
		 * @param value
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		extractId(value) {
			if (value === null || value === undefined) {
				return value
			}

			if (typeof value === 'object') {
				return value.id || value.uuid || value._id
			}

			return value
		},

		/**
		 * The object's id with its register and schema resolved to ids.
		 *
		 * @param {object} objectItem - The object
		 * @return {{objectId: string, registerId: string, schemaId: string}} The target
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		objectTarget(objectItem) {
			const { objectId, register, schema } = objectRefs(objectItem)
			if (!objectId || !register || !schema) {
				throw new Error(
					'Object must have id, register, and schema information',
				)
			}
			const registerId = this.extractId(register)
			const schemaId = this.extractId(schema)
			if (!registerId || !schemaId) {
				throw new Error('Could not extract register or schema ID')
			}
			return { objectId, registerId, schemaId }
		},

		/**
		 * Run `work` with the loading and error state of `state.key`, logging
		 * `Error <verb> object:` and recording the message when it fails.
		 *
		 * @param {{key: string, verb: string}} state - The state key and the verb for the log
		 * @param {Function} work - The async work
		 * @return {Promise<*>} What the work returns
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async withObjectState(state, work) {
			this.setLoading(state.key, true)
			this.setError(state.key, null)
			try {
				return await work()
			} catch (error) {
				console.error(`Error ${state.verb} object:`, error)
				this.setError(state.key, error.message)
				throw error
			} finally {
				this.setLoading(state.key, false)
			}
		},

		/**
		 * Post one action to an object, then refresh the active publication
		 * and, unless `request.keepSelection`, drop the object from the selection.
		 *
		 * @param {object} objectItem - The object
		 * @param {{action: string, verb: string, keepSelection?: boolean, init?: object}} request - The action
		 * @return {Promise<object>} The updated object
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async runObjectAction(objectItem, request) {
			const target = this.objectTarget(objectItem)
			return this.withObjectState(
				{ key: `${request.action}_${target.objectId}`, verb: request.verb },
				async () => {
					const response = await objectRequest(target, request)
					const updatedObject = await response.json()
					this.refreshActivePublication(target.objectId, updatedObject)
					if (!request.keepSelection) {
						this.forgetSelected(target.objectId)
					}
					return updatedObject
				},
			)
		},

		/**
		 * Replace the active publication when it is the given object.
		 *
		 * @param {string} objectId - The object's id
		 * @param {object} updatedObject - The new version
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		refreshActivePublication(objectId, updatedObject) {
			const activePublication = this.activeObjects.publication
			if (
				activePublication
				&& (activePublication.id === objectId
					|| activePublication['@self']?.id === objectId)
			) {
				this.activeObjects = {
					...this.activeObjects,
					publication: updatedObject,
				}
			}
		},

		/**
		 * Drop an object from the selection when it is selected.
		 *
		 * @param {string} objectId - The object's id
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		forgetSelected(objectId) {
			const isSelected = this.selectedObjects.some(
				(obj) => objectIdOf(obj) === objectId,
			)
			if (isSelected) {
				this.setSelectedObjects(
					this.selectedObjects.filter(
						(obj) => objectIdOf(obj) !== objectId,
					),
				)
			}
		},

		/**
		 * Delete object.
		 *
		 * Accepts either the object itself, or the legacy `(type, id)` pair. Four
		 * call sites still use the legacy form — DirectorySideBar
		 * (`deleteObject('publication_type', id)`), DeleteMultipleCategoriesDialog,
		 * ViewMenuModal and ViewPageModal — and since the signature changed to take
		 * an object, every one of those delete buttons threw
		 * "Object must have id, register, and schema information" before issuing a
		 * request: a bare type STRING has no `.id` and no `@self`. It went unnoticed
		 * because this store's spec could not run at all (the suite failed to load
		 * on an unrelated jest/playwright config problem).
		 *
		 * Resolving the legacy pair here fixes all four call sites at once, and
		 * matters because some of them only ever hold an id — DirectorySideBar
		 * derives its id from a URL and never has the object to pass.
		 *
		 * @param {object|string} objectItem - Object to delete, or the legacy type.
		 * @param {string} [legacyId] - Object id, when called as (type, id).
		 * @return {Promise<boolean>} True once the object is deleted.
		 */
		/**
		 * @param objectItem
		 * @param legacyId
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async deleteObject(objectItem, legacyId = undefined) {
			objectItem = loadedForDelete(this, { objectItem, legacyId })

			const target = this.objectTarget(objectItem || {})
			return this.withObjectState(
				{ key: `delete_${target.objectId}`, verb: 'deleting' },
				async () => {
					await objectRequest(target, {
						action: 'delete',
						init: { method: 'DELETE' },
					})
					this.forgetSelected(target.objectId)
					return true
				},
			)
		},

		/**
		 * Validate object by saving it without modifications
		 *
		 * @param {object} objectItem - Object to validate
		 * @return {Promise<object>} The validated object
		 */
		/**
		 * @param objectItem
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async validateObject(objectItem) {
			const target = this.objectTarget(objectItem)
			return this.withObjectState(
				{ key: `validate_${target.objectId}`, verb: 'validating' },
				async () => {
					const result = await this.saveObject(objectItem, {
						register: target.registerId,
						schema: target.schemaId,
					})
					this.refreshActivePublication(target.objectId, result.data)
					return result.data
				},
			)
		},

		/**
		 * Lock object
		 *
		 * @param {object} objectItem - Object to lock
		 * @param {string} process - Process name (optional)
		 * @param {number} duration - Duration in seconds (optional)
		 * @return {Promise<object>} The updated object
		 */
		/**
		 * @param objectItem
		 * @param process
		 * @param duration
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async lockObject(objectItem, process = null, duration = null) {
			return this.runObjectAction(objectItem, {
				action: 'lock',
				verb: 'locking',
				keepSelection: true,
				init: lockRequestInit(process, duration),
			})
		},

		/**
		 * Unlock object
		 *
		 * @param {object} objectItem - Object to unlock
		 * @return {Promise<object>} The updated object
		 */
		/**
		 * @param objectItem
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async unlockObject(objectItem) {
			return this.runObjectAction(objectItem, {
				action: 'unlock',
				verb: 'unlocking',
				keepSelection: true,
			})
		},

		/**
		 * Set search term for type — debounces 500ms then fetches.
		 *
		 * @param {string} type - Object type
		 * @param {string} term - Search term
		 */
		/**
		 * @param type
		 * @param term
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		setSearchTerm(type, term) {
			if (!this.searchTerms[type]) {
				this.searchTerms = { ...this.searchTerms, [type]: '' }
			}

			this.searchTerms = { ...this.searchTerms, [type]: term }

			if (this.searchDebounceTimers[type]) {
				clearTimeout(this.searchDebounceTimers[type])
			}

			this.searchDebounceTimers = {
				...this.searchDebounceTimers,
				[type]: setTimeout(() => {
					this.fetchCollection(type, term ? { _search: term } : {})
				}, 500),
			}
		},

		/**
		 * Clear search term for type
		 *
		 * @param {string} type - Object type
		 */
		/**
		 * @param type
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		clearSearchTerm(type) {
			this.searchTerms = { ...this.searchTerms, [type]: '' }

			if (this.searchDebounceTimers[type]) {
				clearTimeout(this.searchDebounceTimers[type])
				this.searchDebounceTimers = {
					...this.searchDebounceTimers,
					[type]: null,
				}
			}

			this.fetchCollection(type)
		},

		/**
		 * Set pagination info for type
		 *
		 * @param {string} type - Object type
		 * @param {{total: number, page: number, pages: number, limit: number}} pagination - Pagination info
		 */
		setPagination(type, pagination) {
			this.pagination = { ...this.pagination, [type]: pagination }
		},

		/**
		 * Load next page of results
		 *
		 * @param {string} type - Object type
		 * @return {Promise<void>}
		 */
		/**
		 * @param type
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async loadMore(type) {
			const params = adjacentPageParams(this.getPagination(type), 1)
			if (params !== null) {
				await this.fetchCollection(type, params, true)
			}
		},

		/**
		 * Load previous page of results
		 *
		 * @param {string} type - Object type
		 * @return {Promise<void>}
		 */
		/**
		 * @param type
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async loadPrevious(type) {
			const params = adjacentPageParams(this.getPagination(type), -1)
			if (params !== null) {
				await this.fetchCollection(type, params, false)
			}
		},

		/**
		 * Preload collections for all available schemas
		 *
		 * With `options.later`, the catalog collection (the navigation's
		 * catalog entries) loads at once and every other type only after
		 * `later()` resolves, so the page's own reads do not queue behind
		 * nine list requests it does not show.
		 *
		 * @param {object} [options] Options.
		 * @param {Function} [options.later] Resolves when the other collections may load.
		 * @return {Promise<void>}
		 */
		/**
		 * @param options
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async preloadCollections(options = {}) {
			try {
				if (typeof options.later === 'function') {
					this._registerTypeFromPage('catalog')
				}
				const earlyCatalogs = earlyCatalogRead(this, options)

				if (!this.settings) {
					await this.fetchSettings()
				}

				this._registerTypesFromSettings()

				await preloadInOrder(this, { options, earlyCatalogs })
			} catch (error) {
				console.error('Error during preload:', error)
			}
		},

		/**
		 * Register a type from the register and schema the page's initial state
		 * carries, before the settings answer. The settings name the same pair
		 * (the `{type}_register` / `{type}_schema` app config), so they keep it.
		 *
		 * @param {string} type The object type.
		 * @return {void}
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		_registerTypeFromPage(type) {
			if (this.settings || this.objectTypeRegistry[type]) return
			const config = initialStateSchemaConfig(type)
			if (!config) return
			this.objectTypeRegistry = {
				...this.objectTypeRegistry,
				[type]: { schema: config.schema, register: config.register },
			}
			this._ensureInnerType(type)
		},

		/**
		 * Register object types from settings into objectTypeRegistry.
		 *
		 * @private
		 */
		/** @spec openspec/specs/generic-object-modals/spec.md */
		_registerTypesFromSettings() {
			if (!this.settings) return

			const added = newRegistrations(this.settings, this.objectTypeRegistry)
			for (const [type, registration] of added) {
				this.objectTypeRegistry = {
					...this.objectTypeRegistry,
					[type]: registration,
				}
				this._ensureInnerType(type)
			}
		},

		/**
		 * Set state for specific type
		 *
		 * @param {string} type - Object type
		 * @param {{success: boolean|null, error: string|null}} state - State to set
		 */
		/**
		 * @param type
		 * @param root0
		 * @param root0.success
		 * @param root0.error
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		setState(type, { success, error }) {
			if (success !== undefined) {
				this.success = { ...this.success, [type]: success }
			}
			if (error !== undefined) {
				this.errors = { ...this.errors, [type]: error }
			}
		},

		/**
		 * Copy an existing object
		 *
		 * @param {string} type - Object type
		 * @param {string} id - Object ID to copy
		 * @param {string|null} nameFieldPath - Optional dot-notation path of the schema's
		 *   configured objectNameField. When set and the path resolves to a string,
		 *   the "Kopie van" prefix is applied to that field instead of title/name.
		 *   Twig templates (e.g. "{{ voornaam }} {{ achternaam }}") are not supported.
		 * @return {Promise<object>} The newly created copy
		 */
		/**
		 * @param type
		 * @param id
		 * @param nameFieldPath
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async copyObject(type, id, nameFieldPath = null) {
			const copyKey = `${type}_${id}_copy`
			startCopy(this, { type, copyKey })

			try {
				const newObject = await createCopy(this, { type, id, nameFieldPath })
				this.setState(type, { success: true, error: null })

				return newObject
			} catch (error) {
				failCopy(this, { type, copyKey, error })
				throw error
			} finally {
				this.setLoading(copyKey, false)
			}
		},

		/**
		 * Set selected objects
		 *
		 * @param {Array<string>} objects - Array of object IDs
		 */
		setSelectedObjects(objects) {
			this.selectedObjects = objects
		},

		/**
		 * Set selected attachments
		 *
		 * @param {Array<string>} attachments - Array of attachment IDs
		 */
		setSelectedAttachments(attachments) {
			this.selectedAttachments = attachments
		},

		/**
		 * Set error for a specific object
		 *
		 * @param {string} objectId - The object ID
		 * @param {string} error - The error message
		 */
		setObjectError(objectId, error) {
			this.objectErrors[objectId] = error
		},

		/**
		 * Clear error for a specific object
		 *
		 * @param {string} objectId - The object ID
		 */
		/**
		 * @param objectId
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		clearObjectError(objectId) {
			delete this.objectErrors[objectId]
		},

		/**
		 * Clear all object errors
		 */
		/** @spec openspec/specs/generic-object-modals/spec.md */
		clearAllObjectErrors() {
			this.objectErrors = {}
		},

		/**
		 * Get error for a specific object
		 *
		 * @param {string} objectId - The object ID
		 * @return {string|null} The error message or null if no error
		 */
		getObjectError(objectId) {
			return this.objectErrors[objectId] || null
		},

		/**
		 * Toggle selection of all objects
		 */
		/** @spec openspec/specs/generic-object-modals/spec.md */
		toggleSelectAllObjects() {
			const publicationCollection = this.collections.publication
			if (!publicationCollection?.results?.length) return

			if (this.isAllSelected) {
				this.selectedObjects = []
			} else {
				this.selectedObjects = publicationCollection.results.map(
					(pub) => pub['@self']?.id || pub.id,
				)
			}
		},

		/**
		 * Update column filter
		 *
		 * @param {string} id - Column ID
		 * @param {boolean} enabled - Whether the column is enabled
		 */
		/**
		 * @param id
		 * @param enabled
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		updateColumnFilter(id, enabled) {
			this.columnFilters = { ...this.columnFilters, [id]: enabled }

			if (id.startsWith('meta_')) {
				const metaKey = id.replace('meta_', '')
				if (this.metadata[metaKey]) {
					this.metadata[metaKey].enabled = enabled
				}
			} else if (id.startsWith('prop_')) {
				const propKey = id.replace('prop_', '')
				if (this.properties[propKey]) {
					this.properties[propKey].enabled = enabled
				}
			}
		},

		/**
		 * Initialize properties from schema
		 *
		 * @param {object} schema - Schema object
		 */
		/**
		 * @param schema
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		initializeProperties(schema) {
			if (!schema?.properties) {
				this.properties = {}
				return
			}

			const properties = {}
			Object.entries(schema.properties).forEach(([key, property]) => {
				properties[key] = {
					label: property.title || key,
					key,
					description: property.description || `Property: ${key}`,
					enabled: false,
				}
			})

			this.properties = properties
		},

		/**
		 * Initialize column filters
		 */
		/** @spec openspec/specs/generic-object-modals/spec.md */
		initializeColumnFilters() {
			const filters = {}

			Object.keys(this.metadata).forEach((key) => {
				filters[`meta_${key}`] = this.metadata[key].enabled
			})

			Object.keys(this.properties).forEach((key) => {
				filters[`prop_${key}`] = this.properties[key].enabled
			})

			this.columnFilters = filters
		},

		/**
		 * Mass delete objects
		 *
		 * @param {Array<object|string>} objects - Array of objects or object IDs to delete
		 * @param {Function} onProgress - Callback function called after each deletion (optional)
		 * @return {Promise<{successful: Array, failed: Array}>} Results of the operation
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async massDeleteObjects(objects, onProgress = null) {
			return applyToEach(this, objects, {
				verb: 'delete',
				act: (obj) =>
					this.deleteObject(typeof obj === 'string' ? { id: obj } : obj),
				idOf: (obj) => (typeof obj === 'string' ? obj : objectIdOf(obj)),
				onProgress,
			})
		},

		/**
		 * Mass validate objects
		 *
		 * @param {Array<object>} objects - Array of objects to validate
		 * @param {Function} onProgress - Callback function called after each validation (optional)
		 * @return {Promise<{successful: Array, failed: Array}>} Results of the operation
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async massValidateObjects(objects, onProgress = null) {
			return applyToEach(this, objects, {
				verb: 'validate',
				act: (obj) => this.validateObject(obj),
				onProgress,
			})
		},

		/**
		 * Mass lock objects
		 *
		 * @param {Array<object>} objects - Array of objects to lock
		 * @param {string} process - Process name (optional)
		 * @param {number} duration - Duration in seconds (optional)
		 * @param {Function} onProgress - Callback function called after each lock operation (optional)
		 * @return {Promise<{successful: Array, failed: Array}>} Results of the operation
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async massLockObjects(
			objects,
			process = null,
			duration = null,
			onProgress = null,
		) {
			return applyToEach(this, objects, {
				verb: 'lock',
				act: (obj) => this.lockObject(obj, process, duration),
				onProgress,
			})
		},

		/**
		 * Mass unlock objects
		 *
		 * @param {Array<object>} objects - Array of objects to unlock
		 * @param {Function} onProgress - Callback function called after each unlock operation (optional)
		 * @return {Promise<{successful: Array, failed: Array}>} Results of the operation
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async massUnlockObjects(objects, onProgress = null) {
			return applyToEach(this, objects, {
				verb: 'unlock',
				act: (obj) => this.unlockObject(obj),
				onProgress,
			})
		},

		/**
		 * Refresh files (attachments) for the active publication
		 *
		 * @return {Promise<void>}
		 */
		/** @spec openspec/specs/generic-object-modals/spec.md */
		async refreshActivePublicationFiles() {
			const activePublication = this.activeObjects?.publication
			if (!isCompletePublication(activePublication)) {
				return
			}
			await this.fetchRelatedData({
				type: 'publication',
				id: activePublication.id,
				dataType: 'files',
				params: {},
				publicationData: publicationDataOf(this, activePublication),
			})
		},

		/**
		 * Publish a single attachment (file) for the active publication
		 *
		 * @param {string|number} fileId - Attachment ID
		 * @return {Promise<void>}
		 */
		/**
		 * @param fileId
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async publishAttachment(fileId) {
			return changeAttachmentPublication(this, {
				fileId,
				action: 'publish',
				verb: 'publishing',
			})
		},

		/**
		 * Depublish a single attachment (file) for the active publication
		 *
		 * @param {string|number} fileId - Attachment ID
		 * @return {Promise<void>}
		 */
		/**
		 * @param fileId
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async depublishAttachment(fileId) {
			return changeAttachmentPublication(this, {
				fileId,
				action: 'depublish',
				verb: 'depublishing',
			})
		},

		/**
		 * Mass publish attachments for the active publication
		 *
		 * @param {Array<string|number>} fileIds - List of attachment IDs
		 * @param {(fileId: string|number, success: boolean, error?: string) => void} onProgress - Callback invoked after each attachment is processed
		 * @return {Promise<{successful: Array, failed: Array}>}
		 */
		/**
		 * @param fileIds
		 * @param onProgress
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async massPublishAttachments(fileIds, onProgress = null) {
			return applyToAttachments(this, {
				fileIds,
				act: (fileId) => this.publishAttachment(fileId),
				onProgress,
			})
		},

		/**
		 * Mass depublish attachments for the active publication
		 *
		 * @param {Array<string|number>} fileIds - List of attachment IDs
		 * @param {(fileId: string|number, success: boolean, error?: string) => void} onProgress - Callback invoked after each attachment is processed
		 * @return {Promise<{successful: Array, failed: Array}>}
		 */
		/**
		 * @param fileIds
		 * @param onProgress
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async massDepublishAttachments(fileIds, onProgress = null) {
			return applyToAttachments(this, {
				fileIds,
				act: (fileId) => this.depublishAttachment(fileId),
				onProgress,
			})
		},
	},
})
