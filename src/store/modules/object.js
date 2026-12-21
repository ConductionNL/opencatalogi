import {
	auditTrailsPlugin,
	createObjectStore,
	filesPlugin,
	lifecyclePlugin,
	liveUpdatesPlugin,
	relationsPlugin,
	selectionPlugin,
} from '@conduction/nextcloud-vue'
import { defineStore } from 'pinia'
import { normaliseIdList } from '../../services/catalogScope.js'
import { runSingleFileAction } from '../../services/fileBatchAction.js'
import { withEmptyDatesAsNull } from '../../services/publicationStatus.js'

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
 * The pagination of a related-data answer. The limit is the API's, else the
 * requested one, else 500 for files and 20 for anything else.
 *
 * @param {object} data - The API answer
 * @param {object} params - The caller's params
 * @param {string} dataType - The kind of related data
 * @return {object} The pagination info
 */
function relatedPagination(data, params, dataType) {
	const apiLimit = data.limit ? parseInt(data.limit, 10) : null
	const limit =
		apiLimit
		|| params._limit
		|| params.limit
		|| (dataType === 'files' ? 500 : 20)
	const total = data.total || 0

	return {
		total,
		page: data.page || 1,
		pages: data.pages || Math.ceil(total / limit),
		limit,
		next: data.next || null,
		prev: data.prev || null,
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
		...(typeof catalog.tableLayout === 'string'
			? { tableLayout: catalog.tableLayout }
			: {}),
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
 * What the files table shows of a file, to tell whether a re-read changed it. A download count is left out.
 *
 * @param {object} file A file of an object.
 * @return {string} The shown fields, as one comparable string.
 */
function shownFile(file) {
	return JSON.stringify([
		String(file?.id),
		file?.name ?? file?.title ?? null,
		file?.size ?? null,
		file?.type ?? null,
		file?.labels ?? [],
		Boolean(file?.accessUrl),
		Boolean(file?.downloadUrl),
	])
}

/**
 * Whether a re-read of the files changed anything besides the given files: a file added, removed or moved on the
 * page, or another file's shown fields changed.
 *
 * @param {Array<object>} rows The files on screen.
 * @param {Array<object>} fresh The files read again.
 * @param {Array<string|number>} ownIds The files the user changed.
 * @return {boolean} True when more changed than the user's own files.
 */
function otherFilesChanged(rows, fresh, ownIds) {
	if (rows.length !== fresh.length) {
		return true
	}
	const own = new Set(ownIds.map(String))
	return rows.some((row, index) => {
		const next = fresh[index]
		if (String(row.id) !== String(next.id)) {
			return true
		}
		return !own.has(String(row.id)) && shownFile(row) !== shownFile(next)
	})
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
async function applyToEach(
	store,
	objects,
	{ verb, act, idOf = objectIdOf, onProgress = null },
) {
	store.clearAllObjectErrors()

	const results = await Promise.allSettled(
		objects.map(async (obj) => {
			try {
				const objectId = idOf(obj)

				await act(obj)

				store.clearObjectError(objectId)

				if (onProgress) onProgress(obj, true)

				return { success: true, id: objectId, object: obj }
			} catch (error) {
				const objectId = objectIdOf(obj)
				const errorMessage = error.message || 'Unknown error'

				console.error(`Failed to ${verb} object ${objectId}:`, error)

				store.setObjectError(objectId, errorMessage)

				if (onProgress) onProgress(obj, false, errorMessage)

				return {
					success: false,
					id: objectId,
					object: obj,
					error: errorMessage,
				}
			}
		}),
	)

	const { successful, failed } = splitSettled(results)

	if (successful.length > 0) {
		const successfulIds = successful.map((r) => r.id)
		store.setSelectedObjects(
			store.selectedObjects.filter((id) => !successfulIds.includes(id)),
		)
	}

	return { successful, failed }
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
	state: () => ({
		/** @type {{objectTypes: Array<string>, configuration: {[key: string]: any}}|null} */
		settings: null,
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
		/** @type {{[key: string]: {schema: string, register: string}}} */
		objectTypeRegistry: {},
		/** @type {{[key: string]: object}} */
		schemas: {},
		/** @type {{[key: string]: object}} */
		facets: {},
		/** @type {Array<string>} */
		selectedObjects: [],
		/** @type {Array<string>} */
		selectedAttachments: [],
		/** @type {{[key: string]: string}} */
		objectErrors: {},
		/** @type {{[key: string]: {label: string, key: string, description: string, enabled: boolean}}} */
		metadata: {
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
		},
		/** @type {{[key: string]: {label: string, key: string, description: string, enabled: boolean}}} */
		properties: {},
		/** @type {{[key: string]: boolean}} */
		columnFilters: {},
		/** @type {Array<{id: string|null, slug: string, title: string}>} */
		menuCatalogs: [],
	}),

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

			// Resolve register/schema from outer registry first; fall back to
			// `getSchemaConfig` so apps that drive type configuration purely
			// through `settings.configuration` (without `availableRegisters`)
			// still wire the inner store correctly.
			let config = this.objectTypeRegistry[type]
			if (!config?.schema || !config?.register) {
				try {
					config = this.getSchemaConfig(type)
				} catch {
					// settings not loaded yet, or no config — caller will
					// retry once settings are fetched
					return
				}
			}
			if (!config?.schema || !config?.register) return
			inner.registerObjectType(
				type,
				String(config.schema),
				String(config.register),
			)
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
			if (!this.objects[type]) {
				this.objects[type] = {}
			}
			for (const item of newResults || []) {
				const itemId = item?.id ?? item?.['@self']?.id
				if (itemId) {
					this.objects[type][itemId] = { ...item }
				}
			}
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
				// For publications, extract schema and register info from the object itself
				let publicationData = null
				if (type === 'publication' && object['@self']) {
					publicationData = {
						source: 'openregister',
						schema: object['@self'].schema,
						register: object['@self'].register,
					}
				}

				const fetchPromises = []
				const dataTypes = ['logs', 'uses', 'used', 'files']
				for (const dataType of dataTypes) {
					if (!this.relatedData[type][dataType]) {
						const defaultLimit = dataType === 'files' ? 500 : 20
						fetchPromises.push(
							this.fetchRelatedData(
								type,
								object.id,
								dataType,
								{ _limit: defaultLimit, _page: 1 },
								publicationData,
							),
						)
					}
				}
				await Promise.all(fetchPromises)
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
				this.collections = {
					...this.collections,
					[slug]: { results: [] },
				}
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
			// Ensure settings (and type registration) are loaded
			if (!this.settings) {
				await this.fetchSettings()
			}
			const config = this.objectTypeRegistry[type]
			if (!config?.schema) {
				return null
			}
			this._ensureInnerType(type)
			const schema = await this._inner().fetchSchema(type)
			if (schema) {
				this.schemas = { ...this.schemas, [type]: schema }
			}
			return schema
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
			const { [slug]: _, ...remainingTypes } = this.objectTypeRegistry
			this.objectTypeRegistry = remainingTypes

			// Clear associated data
			if (this.collections[slug]) {
				const { [slug]: _c, ...remainingCollections } = this.collections
				this.collections = remainingCollections
			}

			if (this.activeObjects[slug]) {
				const { [slug]: _a, ...remainingActiveObjects } = this.activeObjects
				this.activeObjects = remainingActiveObjects
			}

			if (this.relatedData[slug]) {
				const { [slug]: _r, ...remainingRelatedData } = this.relatedData
				this.relatedData = remainingRelatedData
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
				return {
					source: 'openregister',
					schema: objectTypeConfig.schema,
					register: objectTypeConfig.register,
				}
			}

			// If settings are loaded but types aren't registered yet, register now
			if (this.settings && Object.keys(this.objectTypeRegistry).length === 0) {
				this._registerTypesFromSettings()
				objectTypeConfig = this.objectTypeRegistry[objectType]
				if (objectTypeConfig) {
					return {
						source: 'openregister',
						schema: objectTypeConfig.schema,
						register: objectTypeConfig.register,
					}
				}
			}

			// Fall back to settings configuration
			if (!this.settings) {
				throw new Error('Settings not loaded')
			}

			const config = this.settings.configuration
			const source = config[`${objectType}_source`]
			const schema = config[`${objectType}_schema`]
			const register = config[`${objectType}_register`]

			if (!source || !schema || !register) {
				throw new Error(
					`Invalid configuration for object type: ${objectType}`,
				)
			}

			return { source, schema, register }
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
			let config = null
			if (publicationData) {
				config = publicationData
			} else {
				config = this.getSchemaConfig(type)
			}
			const baseUrl = '/index.php/apps/openregister/api/objects'

			// Ensure register and schema are strings (extract id if they're objects)
			const registerId =
				typeof config.register === 'object'
					? config.register?.id || config.register?.uuid
					: config.register
			const schemaId =
				typeof config.schema === 'object'
					? config.schema?.id || config.schema?.uuid
					: config.schema

			// Construct the path with register and schema
			let url = `${baseUrl}/${registerId}/${schemaId}`

			// Add ID and action if provided
			if (id) {
				url += `/${id}`
				if (action) {
					if (action === 'logs') {
						url += '/audit-trails'
					} else {
						url += `/${action}`
					}
				}
			}

			const queryParams = new URLSearchParams({
				_limit: params._limit || 20,
				_page: params._page || 1,
				_extend: params._extend || params.extend || '@self.schema',
				...params,
			})

			queryParams.delete('_schema')
			queryParams.delete('_register')
			queryParams.delete('extend')

			return `${url}?${queryParams}`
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
		 * @param {boolean} append - Whether to append results to existing collection
		 * @return {Promise<void>}
		 */
		/**
		 * @param type
		 * @param params
		 * @param append
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async fetchCollection(type, params = {}, append = false) {
			const fetchStarted = ++menuCatalogsSequence
			this.setLoading(type, true)
			this.setState(type, { success: null, error: null })

			try {
				// Ensure settings are loaded first
				if (!this.settings) {
					await this.fetchSettings()
				}

				const queryParams = {
					...params,
					_extend: params?._extend || params?.extend || '@self.schema',
				}

				// Add _source=database for types that aren't indexed in Solr
				const nonIndexedTypes = [
					'menu',
					'page',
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
				if (
					nonIndexedTypes.includes(type)
					&& !params?._source
					&& !params?.source
				) {
					queryParams._source = 'database'
				}

				const response = await fetch(
					this._constructApiUrl(type, null, null, queryParams),
				)
				if (!response.ok)
					throw new Error(`Failed to fetch ${type} collection`)

				const data = await response.json()

				// Update pagination info — keep the legacy 7-field shape
				const paginationInfo = {
					total: data.total || 0,
					page: data.page || 1,
					pages:
						data.pages
						|| (data.next
							? Math.ceil((data.total || 0) / (data.limit || 20))
							: 1),
					limit: data.limit || 20,
					next: data.next || null,
					prev: data.prev || null,
				}
				this.setPagination(type, paginationInfo)

				// Set the collection using the existing mutator (preserves shape)
				this.setCollection(type, data.results, append)

				// Mirror the same data into the inner store so any lib-aware
				// component that reads inner.collections sees the latest set.
				try {
					this._ensureInnerType(type)
					const inner = this._inner()
					inner.collections = {
						...inner.collections,
						[type]: data.results || [],
					}
					inner.pagination = {
						...inner.pagination,
						[type]: {
							total: paginationInfo.total,
							page: paginationInfo.page,
							pages: paginationInfo.pages,
							limit: paginationInfo.limit,
						},
					}
					if (data.facets) {
						const transformed = {}
						for (const [key, facet] of Object.entries(data.facets)) {
							if (facet.buckets || facet.data?.buckets) {
								const buckets = facet.buckets || facet.data.buckets
								transformed[key] = {
									values: buckets.map((b) => ({
										value: b.key ?? b.value,
										count: b.count || 0,
									})),
								}
							}
						}
						inner.facets = { ...inner.facets, [type]: transformed }
						this.facets = { ...this.facets, [type]: transformed }
					}
				} catch (mirrorErr) {
					// Mirror errors are non-blocking — the outer store is the
					// source of truth for opencatalogi's Vue files.
					console.warn(
						`Inner-store mirror skipped for ${type}:`,
						mirrorErr.message,
					)
				}

				// Update outer per-id objects cache with extended data
				if (!this.objects[type]) {
					this.objects[type] = {}
				}
				data.results.forEach((item) => {
					this.objects[type][item.id] = { ...item }
				})

				// Boot and every catalog write reload this collection without
				// params, so a bare reload refreshes the navigation's catalog
				// entries. Paged and searched list fetches leave them alone.
				if (type === 'catalog' && !append && isBareFetch(params)) {
					this.fetchMenuCatalogs(fetchStarted).catch((error) => {
						// eslint-disable-next-line no-console
						console.warn(
							'Failed to refresh the catalog menu entries:',
							error,
						)
					})
				}
			} catch (error) {
				console.error(`Error fetching ${type} collection:`, error)
				this.setState(type, { success: false, error: error.message })
				throw error
			} finally {
				this.setLoading(type, false)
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
		 * @param {number} [freshAfter] Sequence number the joined walk must have started after; by default the call always starts a new walk.
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/retrofit-2026-05-26-app-shell-settings/spec.md#requirement-catalog-driven-main-menu-req-shell-004
		 */
		fetchMenuCatalogs(freshAfter = ++menuCatalogsSequence) {
			if (menuCatalogsWalk && menuCatalogsWalk.started > freshAfter) {
				return menuCatalogsWalk.promise
			}

			const started = ++menuCatalogsSequence
			const isCurrent = () => menuCatalogsWalk?.started === started
			const promise = this._walkMenuCatalogs()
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
		 * Fetch every page of the catalog list, as menu entries' source data.
		 *
		 * @return {Promise<Array<{id: string|null, slug: string, title: string, registers: Array<number>, schemas: Array<number>}>>}
		 * @private
		 *
		 * @spec openspec/specs/retrofit-2026-05-26-app-shell-settings/spec.md#requirement-catalog-driven-main-menu-req-shell-004
		 */
		async _walkMenuCatalogs() {
			if (!this.settings) {
				await this.fetchSettings()
			}

			const results = []
			let page = 1
			let pages
			do {
				const response = await fetch(
					this._constructApiUrl('catalog', null, null, {
						_limit: MENU_CATALOGS_PAGE_SIZE,
						_page: page,
						_source: 'database',
					}),
				)
				if (!response.ok) throw new Error('Failed to fetch menu catalogs')

				const data = await response.json()
				const pageResults = Array.isArray(data.results) ? data.results : []
				results.push(...pageResults)
				pages =
					data.pages
					|| Math.ceil((data.total || 0) / MENU_CATALOGS_PAGE_SIZE)
					|| 1
				if (pageResults.length === 0) break
				page++
			} while (page <= pages && page <= MENU_CATALOGS_MAX_PAGES)

			return results
				.filter((catalog) => catalog && catalog.slug)
				.map(toMenuCatalog)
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
			if (!this.settings) {
				await this.fetchSettings()
			}

			const response = await fetch(
				this._constructApiUrl('catalog', null, null, {
					slug,
					_limit: 2,
					_source: 'database',
				}),
			)
			if (!response.ok) throw new Error('Failed to fetch the catalog')

			const data = await response.json()
			const results = Array.isArray(data.results) ? data.results : []
			const catalog = results.find(
				(candidate) => candidate && String(candidate.slug) === String(slug),
			)
			return catalog ? toMenuCatalog(catalog) : null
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
				if (!this.settings) {
					await this.fetchSettings()
				}

				this._ensureInnerType(type)
				const data = await this._inner().fetchObject(type, id)

				if (data) {
					if (!this.objects[type]) this.objects[type] = {}
					this.objects[type][id] = data

					if (this.activeObjects[type]?.id === id) {
						await this.setActiveObject(type, data)
					}
				} else {
					// fetchObject returns null on error and stores error on inner
					const innerErr = this._inner().getError(type)
					throw new Error(
						innerErr?.message || `Failed to fetch ${type} object`,
					)
				}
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
		 * @param id
		 * @param dataType
		 * @param params
		 * @param publicationData
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async fetchRelatedData(
			type,
			id,
			dataType,
			params = {},
			publicationData = null,
		) {
			this.setLoading(`${type}_${id}_${dataType}`, true)
			this.setState(type, { success: null, error: null })

			try {
				if (!this.settings) {
					await this.fetchSettings()
				}

				const queryParams = relatedQueryParams(dataType, params)

				const response = await fetch(
					this._constructApiUrl(
						type,
						id,
						dataType,
						queryParams,
						publicationData,
					),
				)
				if (!response.ok)
					throw new Error(`Failed to fetch ${dataType} for ${type}`)

				const data = await response.json()
				if (!this.relatedData[type]) {
					this.relatedData[type] = {}
				}

				// Update pagination info for related data
				if (data.total !== undefined || data.page !== undefined) {
					this.setPagination(
						`${type}_${dataType}`,
						relatedPagination(data, params, dataType),
					)
				}

				// For audit trails, store the results array
				if (dataType === 'logs') {
					this.relatedData[type][dataType] = data.results || []
				} else {
					this.relatedData[type][dataType] = data
				}
			} catch (error) {
				console.error(`Error fetching ${dataType} for ${type}:`, error)
				this.setState(type, { success: false, error: error.message })
				throw error
			} finally {
				this.setLoading(`${type}_${id}_${dataType}`, false)
			}
		},

		/**
		 * Fetch and update settings
		 *
		 * @return {Promise<void>}
		 */
		/** @spec openspec/specs/generic-object-modals/spec.md */
		async fetchSettings() {
			try {
				const response = await fetch(
					'/index.php/apps/opencatalogi/api/settings',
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
			this.setLoading(`${type}_create`, true)
			this.setError(`${type}_create`, null)
			this.setState(type, { success: null, error: null })

			try {
				if (!this.settings) {
					await this.fetchSettings()
				}

				const response = await fetch(
					this._constructApiUrl(type, null, null, {}, publicationData),
					{
						method: 'POST',
						headers: { 'Content-Type': 'application/json' },
						body: JSON.stringify(withEmptyDatesAsNull(data)),
					},
				)
				if (!response.ok) throw new Error(`Failed to create ${type} object`)

				const newObject = await response.json()
				if (!this.objects[type]) this.objects[type] = {}
				this.objects[type][newObject.id] = newObject

				// Refresh the collection to ensure it's up to date.
				// Publications are not loaded via fetchCollection — they use the
				// catalog-aware /api/{catalogSlug} endpoint via catalogStore.fetchPublications().
				if (type !== 'publication') {
					await this.fetchCollection(type)
				}

				this.setActiveObject(type, newObject)
				this.setState(type, { success: true, error: null })

				return newObject
			} catch (error) {
				console.error(`Error creating ${type} object:`, error)
				this.setError(`${type}_create`, error.message)
				this.setState(type, { success: false, error: error.message })
				throw error
			} finally {
				this.setLoading(`${type}_create`, false)
			}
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

			const registerId = this.extractId(register)
			const schemaId = this.extractId(schema)

			if (!registerId || !schemaId) {
				throw new Error('Could not extract register or schema ID')
			}

			const isNewObject = !objectItem['@self']?.id
			const objectId = objectItem['@self']?.id

			let endpoint = `/index.php/apps/openregister/api/objects/${registerId}/${schemaId}`
			if (!isNewObject && objectId) {
				endpoint += `/${objectId}`
			}

			if (!objectItem['@self']) {
				objectItem['@self'] = {}
			}
			objectItem['@self'].updated = new Date().toISOString()

			try {
				const response = await fetch(endpoint, {
					method: isNewObject ? 'POST' : 'PUT',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify(withEmptyDatesAsNull(objectItem)),
				})

				if (!response.ok) {
					throw new Error(
						`Failed to save object: ${response.status} ${response.statusText}`,
					)
				}

				const data = await response.json()
				return { response, data }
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
			this.setLoading(`${type}_${id}`, true)
			this.setError(`${type}_${id}`, null)
			this.setState(type, { success: null, error: null })

			try {
				if (!this.settings) {
					await this.fetchSettings()
				}

				const response = await fetch(this._constructApiUrl(type, id), {
					method: 'PUT',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify(withEmptyDatesAsNull(data)),
				})
				if (!response.ok) throw new Error(`Failed to update ${type} object`)

				const updatedObject = await response.json()
				if (!this.objects[type]) this.objects[type] = {}
				this.objects[type][id] = updatedObject

				await this.fetchCollection(type)

				if (this.activeObjects[type]?.id === id) {
					this.activeObjects[type] = updatedObject
				}

				this.setState(type, { success: true, error: null })

				return updatedObject
			} catch (error) {
				console.error(`Error updating ${type} object:`, error)
				this.setError(`${type}_${id}`, error.message)
				this.setState(type, { success: false, error: error.message })
				throw error
			} finally {
				this.setLoading(`${type}_${id}`, false)
			}
		},

		/**
		 * Change some properties of an existing object and leave the rest as stored. A property sent as null is cleared. Unlike updateObject it leaves the type's success state alone, so a dialog that sets one property stays open on its form. It resolves once the change is stored: the list is reloaded after it, and a reload that fails is logged and leaves the success state as it was, since the change itself went through.
		 *
		 * @param {string} type Object type
		 * @param {string} id Object ID
		 * @param {object} data The properties to change
		 * @return {Promise<object>} The object as stored after the change
		 * @spec openspec/changes/catalog-modal-publish-and-saving/specs/catalogs/spec.md#requirement-the-catalog-dialog-publishes-and-depublishes-the-catalog-cmp-001
		 */
		async patchObject(type, id, data) {
			const response = await fetch(this._constructApiUrl(type, id), {
				method: 'PATCH',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify(withEmptyDatesAsNull(data)),
			})
			if (!response.ok) throw new Error(`Failed to patch ${type} object`)

			const patchedObject = await response.json()
			if (!this.objects[type]) this.objects[type] = {}
			this.objects[type][id] = patchedObject
			if (this.activeObjects[type]?.id === id) {
				this.activeObjects = { ...this.activeObjects, [type]: patchedObject }
			}

			// fetchCollection resets the success state when it starts and sets it on a failure, which it logs; keep the
			// state as it was, and resolve, since the change itself is stored.
			const state = {
				success: this.success[type] ?? null,
				error: this.errors[type] ?? null,
			}
			await this.fetchCollection(type)
				.catch(() => {})
				.finally(() => this.setState(type, state))

			return patchedObject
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
			if (typeof objectItem === 'string') {
				const resolved = this.objects[objectItem]?.[legacyId]
				if (!resolved) {
					throw new Error(
						`Cannot delete ${objectItem} ${legacyId}: object not loaded in the store`,
					)
				}
				objectItem = resolved
			}

			const objectId = objectItem?.id || objectItem?.['@self']?.id
			const register = objectItem?.['@self']?.register || objectItem?.register
			const schema = objectItem?.['@self']?.schema || objectItem?.schema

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

			this.setLoading(`delete_${objectId}`, true)
			this.setError(`delete_${objectId}`, null)

			try {
				const endpoint = `/index.php/apps/openregister/api/objects/${registerId}/${schemaId}/${objectId}`

				const response = await fetch(endpoint, { method: 'DELETE' })

				if (!response.ok) {
					throw new Error(
						`Failed to delete object: ${response.status} ${response.statusText}`,
					)
				}

				const isSelected = this.selectedObjects.some(
					(obj) => (obj.id || obj['@self']?.id) === objectId,
				)
				if (isSelected) {
					const remainingSelected = this.selectedObjects.filter(
						(obj) => (obj.id || obj['@self']?.id) !== objectId,
					)
					this.setSelectedObjects(remainingSelected)
				}

				return true
			} catch (error) {
				console.error('Error deleting object:', error)
				this.setError(`delete_${objectId}`, error.message)
				throw error
			} finally {
				this.setLoading(`delete_${objectId}`, false)
			}
		},

		/**
		 * Publish object
		 *
		 * @param {object} objectItem - Object to publish
		 * @return {Promise<object>} The updated object
		 *
		 * @spec openspec/specs/publications/spec.md
		 */
		async publishObject(objectItem) {
			const objectId = objectItem.id || objectItem['@self']?.id
			const register = objectItem['@self']?.register || objectItem.register
			const schema = objectItem['@self']?.schema || objectItem.schema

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

			this.setLoading(`publish_${objectId}`, true)
			this.setError(`publish_${objectId}`, null)

			try {
				const endpoint = `/index.php/apps/openregister/api/objects/${registerId}/${schemaId}/${objectId}/publish`

				const response = await fetch(endpoint, { method: 'POST' })

				if (!response.ok) {
					throw new Error(
						`Failed to publish object: ${response.status} ${response.statusText}`,
					)
				}

				const updatedObject = await response.json()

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

				const isSelected = this.selectedObjects.some(
					(obj) => (obj.id || obj['@self']?.id) === objectId,
				)
				if (isSelected) {
					const remainingSelected = this.selectedObjects.filter(
						(obj) => (obj.id || obj['@self']?.id) !== objectId,
					)
					this.setSelectedObjects(remainingSelected)
				}

				return updatedObject
			} catch (error) {
				console.error('Error publishing object:', error)
				this.setError(`publish_${objectId}`, error.message)
				throw error
			} finally {
				this.setLoading(`publish_${objectId}`, false)
			}
		},

		/**
		 * Depublish object
		 *
		 * @param {object} objectItem - Object to depublish
		 * @return {Promise<object>} The updated object
		 *
		 * @spec openspec/specs/publications/spec.md
		 */
		async depublishObject(objectItem) {
			const objectId = objectItem.id || objectItem['@self']?.id
			const register = objectItem['@self']?.register || objectItem.register
			const schema = objectItem['@self']?.schema || objectItem.schema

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

			this.setLoading(`depublish_${objectId}`, true)
			this.setError(`depublish_${objectId}`, null)

			try {
				const endpoint = `/index.php/apps/openregister/api/objects/${registerId}/${schemaId}/${objectId}/depublish`

				const response = await fetch(endpoint, { method: 'POST' })

				if (!response.ok) {
					throw new Error(
						`Failed to depublish object: ${response.status} ${response.statusText}`,
					)
				}

				const updatedObject = await response.json()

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

				const isSelected = this.selectedObjects.some(
					(obj) => (obj.id || obj['@self']?.id) === objectId,
				)
				if (isSelected) {
					const remainingSelected = this.selectedObjects.filter(
						(obj) => (obj.id || obj['@self']?.id) !== objectId,
					)
					this.setSelectedObjects(remainingSelected)
				}

				return updatedObject
			} catch (error) {
				console.error('Error depublishing object:', error)
				this.setError(`depublish_${objectId}`, error.message)
				throw error
			} finally {
				this.setLoading(`depublish_${objectId}`, false)
			}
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
			const objectId = objectItem.id || objectItem['@self']?.id
			const register = objectItem['@self']?.register || objectItem.register
			const schema = objectItem['@self']?.schema || objectItem.schema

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

			this.setLoading(`validate_${objectId}`, true)
			this.setError(`validate_${objectId}`, null)

			try {
				const result = await this.saveObject(objectItem, {
					register: registerId,
					schema: schemaId,
				})

				const activePublication = this.activeObjects.publication
				if (
					activePublication
					&& (activePublication.id === objectId
						|| activePublication['@self']?.id === objectId)
				) {
					this.activeObjects = {
						...this.activeObjects,
						publication: result.data,
					}
				}

				return result.data
			} catch (error) {
				console.error('Error validating object:', error)
				this.setError(`validate_${objectId}`, error.message)
				throw error
			} finally {
				this.setLoading(`validate_${objectId}`, false)
			}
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
			const objectId = objectItem.id || objectItem['@self']?.id
			const register = objectItem['@self']?.register || objectItem.register
			const schema = objectItem['@self']?.schema || objectItem.schema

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

			this.setLoading(`lock_${objectId}`, true)
			this.setError(`lock_${objectId}`, null)

			try {
				const endpoint = `/index.php/apps/openregister/api/objects/${registerId}/${schemaId}/${objectId}/lock`

				const body = {}
				if (process) body.process = process
				if (duration) body.duration = duration

				const response = await fetch(endpoint, {
					method: 'POST',
					headers:
						Object.keys(body).length > 0
							? { 'Content-Type': 'application/json' }
							: undefined,
					body:
						Object.keys(body).length > 0
							? JSON.stringify(body)
							: undefined,
				})

				if (!response.ok) {
					throw new Error(
						`Failed to lock object: ${response.status} ${response.statusText}`,
					)
				}

				const updatedObject = await response.json()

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

				return updatedObject
			} catch (error) {
				console.error('Error locking object:', error)
				this.setError(`lock_${objectId}`, error.message)
				throw error
			} finally {
				this.setLoading(`lock_${objectId}`, false)
			}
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
			const objectId = objectItem.id || objectItem['@self']?.id
			const register = objectItem['@self']?.register || objectItem.register
			const schema = objectItem['@self']?.schema || objectItem.schema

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

			this.setLoading(`unlock_${objectId}`, true)
			this.setError(`unlock_${objectId}`, null)

			try {
				const endpoint = `/index.php/apps/openregister/api/objects/${registerId}/${schemaId}/${objectId}/unlock`

				const response = await fetch(endpoint, { method: 'POST' })

				if (!response.ok) {
					throw new Error(
						`Failed to unlock object: ${response.status} ${response.statusText}`,
					)
				}

				const updatedObject = await response.json()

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

				return updatedObject
			} catch (error) {
				console.error('Error unlocking object:', error)
				this.setError(`unlock_${objectId}`, error.message)
				throw error
			} finally {
				this.setLoading(`unlock_${objectId}`, false)
			}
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
			const pagination = this.getPagination(type)

			if (pagination.next) {
				const url = new URL(pagination.next)
				const params = Object.fromEntries(url.searchParams)
				await this.fetchCollection(type, params, true)
			} else if (pagination.page < pagination.pages) {
				await this.fetchCollection(
					type,
					{
						_page: pagination.page + 1,
						_limit: pagination.limit,
					},
					true,
				)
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
			const pagination = this.getPagination(type)

			if (pagination.prev) {
				const url = new URL(pagination.prev)
				const params = Object.fromEntries(url.searchParams)
				await this.fetchCollection(type, params, false)
			} else if (pagination.page > 1) {
				await this.fetchCollection(
					type,
					{
						_page: pagination.page - 1,
						_limit: pagination.limit,
					},
					false,
				)
			}
		},

		/**
		 * Preload collections for all available schemas
		 *
		 * @return {Promise<void>}
		 */
		/** @spec openspec/specs/generic-object-modals/spec.md */
		async preloadCollections() {
			try {
				if (!this.settings) {
					await this.fetchSettings()
				}

				this._registerTypesFromSettings()

				const objectTypes = this.objectTypes

				await Promise.allSettled(
					objectTypes.map(async (type) => {
						try {
							await this.fetchCollection(type)
						} catch (error) {
							console.warn(
								`Failed to preload collection for type ${type}:`,
								error,
							)
						}
					}),
				)
			} catch (error) {
				console.error('Error during preload:', error)
			}
		},

		/**
		 * Register object types from settings into objectTypeRegistry.
		 *
		 * @private
		 */
		/** @spec openspec/specs/generic-object-modals/spec.md */
		_registerTypesFromSettings() {
			if (!this.settings) return

			const objectTypes = [...(this.settings.objectTypes || []), 'publication']
			const registers = this.settings.availableRegisters || []
			const configuration = this.settings.configuration || {}

			for (const type of objectTypes) {
				if (this.objectTypeRegistry[type]) continue

				// 1. Prefer the explicit per-type {type}_register / {type}_schema from
				//    IAppConfig. This is the authoritative mapping the backend uses, and
				//    it disambiguates correctly when multiple registers happen to contain
				//    a schema with the same slug (e.g. a stale duplicate register).
				const configuredRegisterId = configuration[`${type}_register`]
				const configuredSchemaId = configuration[`${type}_schema`]
				if (configuredRegisterId && configuredSchemaId) {
					this.objectTypeRegistry = {
						...this.objectTypeRegistry,
						[type]: {
							schema: String(configuredSchemaId),
							register: String(configuredRegisterId),
						},
					}
					this._ensureInnerType(type)
					continue
				}

				// 2. Fall back to slug-matching across availableRegisters for types that
				//    have no explicit config entry yet (e.g. dynamically-registered types).
				for (const register of registers) {
					const matchingSchema = (register.schemas || []).find(
						(s) => s.slug === type || s.title?.toLowerCase() === type,
					)
					if (matchingSchema) {
						this.objectTypeRegistry = {
							...this.objectTypeRegistry,
							[type]: {
								schema: String(matchingSchema.id),
								register: String(register.id),
							},
						}
						this._ensureInnerType(type)
						break
					}
				}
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
			this.setLoading(`${type}_${id}_copy`, true)
			this.setError(`${type}_${id}_copy`, null)
			this.setState(type, { success: null, error: null })

			try {
				if (!this.settings) {
					await this.fetchSettings()
				}

				const originalObject = this.objects[type]?.[id]
				if (!originalObject) {
					throw new Error(`Object ${id} of type ${type} not found`)
				}

				const { id: _, '@self': self, ...rest } = originalObject
				const objectData = { ...rest }
				if (self && (self.register || self.schema)) {
					objectData['@self'] = {
						...(self.register ? { register: self.register } : {}),
						...(self.schema ? { schema: self.schema } : {}),
					}
				}

				const useConfiguredField =
					typeof nameFieldPath === 'string'
					&& nameFieldPath.length > 0
					&& !nameFieldPath.includes('{{')
				let prefixed = false
				if (useConfiguredField) {
					const segments = nameFieldPath.split('.')
					const leaf = segments.pop()
					let cursor = objectData
					for (const seg of segments) {
						if (
							cursor[seg] === undefined
							|| cursor[seg] === null
							|| typeof cursor[seg] !== 'object'
						) {
							cursor = null
							break
						}
						cursor = cursor[seg]
					}
					if (
						cursor
						&& typeof cursor[leaf] === 'string'
						&& cursor[leaf].length > 0
					) {
						cursor[leaf] = `Kopie van ${cursor[leaf]}`
						prefixed = true
					}
				}
				if (!prefixed) {
					if (objectData.title) {
						objectData.title = `Kopie van ${objectData.title}`
					} else if (objectData.name) {
						objectData.name = `Kopie van ${objectData.name}`
					}
				}

				// The publication "type" is a generic slug whose registry config
				// points at the catalog's default schema, not the source object's
				// schema. Without this override, createObject would POST to the
				// wrong register/schema endpoint and the server would silently drop
				// any properties not defined on the default schema.
				const publicationData =
					self && (self.register || self.schema)
						? {
								source: 'openregister',
								register: self.register,
								schema: self.schema,
							}
						: null

				const newObject = await this.createObject(
					type,
					objectData,
					publicationData,
				)

				this.setState(type, { success: true, error: null })

				return newObject
			} catch (error) {
				console.error(`Error copying ${type} object:`, error)
				this.setError(`${type}_${id}_copy`, error.message)
				this.setState(type, { success: false, error: error.message })
				throw error
			} finally {
				this.setLoading(`${type}_${id}_copy`, false)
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
		 * Mass publish objects
		 *
		 * @param {Array<object>} objects - Array of objects to publish
		 * @param {Function} onProgress - Callback function called after each publication (optional)
		 * @return {Promise<{successful: Array, failed: Array}>} Results of the operation
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async massPublishObjects(objects, onProgress = null) {
			return applyToEach(this, objects, {
				verb: 'publish',
				act: (obj) => this.publishObject(obj),
				onProgress,
			})
		},

		/**
		 * Mass depublish objects
		 *
		 * @param {Array<object>} objects - Array of objects to depublish
		 * @param {Function} onProgress - Callback function called after each depublication (optional)
		 * @return {Promise<{successful: Array, failed: Array}>} Results of the operation
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async massDepublishObjects(objects, onProgress = null) {
			return applyToEach(this, objects, {
				verb: 'depublish',
				act: (obj) => this.depublishObject(obj),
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
			if (
				!activePublication?.id
				|| !activePublication['@self']?.register
				|| !activePublication['@self']?.schema
			) {
				return
			}
			const publicationData = {
				source: 'openregister',
				schema: this.extractId(activePublication['@self'].schema),
				register: this.extractId(activePublication['@self'].register),
			}
			await this.fetchRelatedData(
				'publication',
				activePublication.id,
				'files',
				{},
				publicationData,
			)
		},

		/**
		 * Re-read the active publication's files in the background and update the list on screen.
		 *
		 * No loading flag is set, so the files stay on screen. It reads the page on screen. When only the given files
		 * changed (the user's own publish or depublish), just their rows are replaced. When more changed, because
		 * someone else added, removed, published or depublished files meanwhile, `hold` is awaited first (the dialog
		 * dims the files for a moment, so the user sees that more happened) and then the whole page is replaced. With
		 * no `fileIds`, any change counts as more. A failure only logs: the next full load shows the files as they are.
		 *
		 * @param {Array<string|number>} [fileIds] The files the user changed.
		 * @param {object} [options] Options.
		 * @param {(() => Promise<void>)|null} [options.hold] Awaited before a change by someone else is shown.
		 * @return {Promise<boolean>} Whether more changed than the given files.
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async refreshFilesInPlace(fileIds = [], { hold = null } = {}) {
			const activePublication = this.activeObjects?.publication
			const rows = this.relatedData?.publication?.files?.results
			if (
				!activePublication?.id
				|| !activePublication['@self']?.register
				|| !activePublication['@self']?.schema
				|| !Array.isArray(rows)
			) {
				return false
			}
			const publicationData = {
				source: 'openregister',
				schema: this.extractId(activePublication['@self'].schema),
				register: this.extractId(activePublication['@self'].register),
			}
			const pagination = this.pagination?.publication_files || {}
			const params = {
				_page: pagination.page || 1,
				_limit: pagination.limit || rows.length,
			}

			try {
				const response = await fetch(
					this._constructApiUrl(
						'publication',
						activePublication.id,
						'files',
						relatedQueryParams('files', params),
						publicationData,
					),
				)
				if (!response.ok) {
					throw new Error(
						`Failed to re-read the files: ${response.status}`,
					)
				}
				const data = await response.json()
				const results = Array.isArray(data.results) ? data.results : []
				// Compared with the rows on screen when the answer is in; they may have changed while it was read.
				const current = this.relatedData?.publication?.files?.results
				if (!Array.isArray(current)) {
					return false
				}

				if (otherFilesChanged(current, results, fileIds)) {
					if (typeof hold === 'function') {
						await hold()
					}
					this.relatedData.publication.files = data
					this.setPagination(
						'publication_files',
						relatedPagination(data, params, 'files'),
					)
					return true
				}

				const fresh = new Map(results.map((file) => [String(file.id), file]))
				for (const fileId of fileIds) {
					const index = current.findIndex(
						(file) => String(file.id) === String(fileId),
					)
					const update = fresh.get(String(fileId))
					if (index !== -1 && update) {
						current.splice(index, 1, update)
					}
				}
			} catch (error) {
				// eslint-disable-next-line no-console
				console.warn('Could not update the files in place:', error)
			}
			return false
		},

		/**
		 * Publish a single attachment (file) for the active publication
		 *
		 * @param {string|number} fileId - Attachment ID
		 * @return {Promise<void>}
		 */
		/**
		 * @param {string|number} fileId The file to publish.
		 * @param {object} [options] Options.
		 * @param {boolean} [options.refresh] Update the file in the list afterwards; a mass action does it once at the end.
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async publishAttachment(fileId, { refresh = true } = {}) {
			const activePublication = this.activeObjects?.publication
			if (
				!activePublication?.id
				|| !activePublication['@self']?.register
				|| !activePublication['@self']?.schema
			) {
				throw new Error(
					'Active publication is not set or missing register/schema',
				)
			}

			const registerId = this.extractId(activePublication['@self'].register)
			const schemaId = this.extractId(activePublication['@self'].schema)
			const publicationId = activePublication.id

			this.setLoading(`publish_file_${fileId}`, true)
			this.setError(`publish_file_${fileId}`, null)

			try {
				await runSingleFileAction(
					{ registerId, schemaId, objectId: publicationId, fileId },
					'publish',
				)
				if (refresh) {
					await this.refreshFilesInPlace([fileId])
				}
				return true
			} catch (error) {
				console.error('Error publishing attachment:', error)
				this.setError(`publish_file_${fileId}`, error.message)
				throw error
			} finally {
				this.setLoading(`publish_file_${fileId}`, false)
			}
		},

		/**
		 * Depublish a single attachment (file) for the active publication
		 *
		 * @param {string|number} fileId - Attachment ID
		 * @return {Promise<void>}
		 */
		/**
		 * @param {string|number} fileId The file to depublish.
		 * @param {object} [options] Options.
		 * @param {boolean} [options.refresh] Update the file in the list afterwards; a mass action does it once at the end.
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async depublishAttachment(fileId, { refresh = true } = {}) {
			const activePublication = this.activeObjects?.publication
			if (
				!activePublication?.id
				|| !activePublication['@self']?.register
				|| !activePublication['@self']?.schema
			) {
				throw new Error(
					'Active publication is not set or missing register/schema',
				)
			}

			const registerId = this.extractId(activePublication['@self'].register)
			const schemaId = this.extractId(activePublication['@self'].schema)
			const publicationId = activePublication.id

			this.setLoading(`depublish_file_${fileId}`, true)
			this.setError(`depublish_file_${fileId}`, null)

			try {
				await runSingleFileAction(
					{ registerId, schemaId, objectId: publicationId, fileId },
					'depublish',
				)
				if (refresh) {
					await this.refreshFilesInPlace([fileId])
				}
				return true
			} catch (error) {
				console.error('Error depublishing attachment:', error)
				this.setError(`depublish_file_${fileId}`, error.message)
				throw error
			} finally {
				this.setLoading(`depublish_file_${fileId}`, false)
			}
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
			if (!Array.isArray(fileIds) || fileIds.length === 0) {
				return { successful: [], failed: [] }
			}

			const results = await Promise.allSettled(
				fileIds.map(async (fileId) => {
					try {
						await this.publishAttachment(fileId, { refresh: false })
						if (onProgress) onProgress(fileId, true)
						return { success: true, id: fileId }
					} catch (error) {
						if (onProgress) onProgress(fileId, false, error.message)
						return { success: false, id: fileId, error: error.message }
					}
				}),
			)

			const { successful, failed } = splitSettled(results)

			if (successful.length > 0) {
				const successfulIds = successful.map((r) => r.id)
				await this.refreshFilesInPlace(successfulIds)
				const remainingSelected = (this.selectedAttachments || []).filter(
					(id) => !successfulIds.includes(id),
				)
				this.setSelectedAttachments(remainingSelected)
			}

			return { successful, failed }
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
			if (!Array.isArray(fileIds) || fileIds.length === 0) {
				return { successful: [], failed: [] }
			}

			const results = await Promise.allSettled(
				fileIds.map(async (fileId) => {
					try {
						await this.depublishAttachment(fileId, { refresh: false })
						if (onProgress) onProgress(fileId, true)
						return { success: true, id: fileId }
					} catch (error) {
						if (onProgress) onProgress(fileId, false, error.message)
						return { success: false, id: fileId, error: error.message }
					}
				}),
			)

			const { successful, failed } = splitSettled(results)

			if (successful.length > 0) {
				const successfulIds = successful.map((r) => r.id)
				await this.refreshFilesInPlace(successfulIds)
				const remainingSelected = (this.selectedAttachments || []).filter(
					(id) => !successfulIds.includes(id),
				)
				this.setSelectedAttachments(remainingSelected)
			}

			return { successful, failed }
		},
	},
})
