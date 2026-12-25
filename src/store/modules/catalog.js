/**
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */
import { buildHeaders } from '@conduction/nextcloud-vue'
import { defineStore } from 'pinia'
import { Catalogi } from '../../entities/catalogi/catalogi.ts'
import { objectStore } from '../../store/store.js'

/** @typedef {import('../../entities/catalogi/catalogi.ts').Catalogi} CatalogEntity */

/**
 * The query for a page of a catalog's publications: page and limit from the
 * params or the current pagination, schema and register always extended, and
 * every other param passed on.
 *
 * @param {object} params - The caller's params; `page` and `limit` become `_page` and `_limit`
 * @param {{page: number, limit: number}} pagination - The current pagination
 * @return {object} The search params
 */
function publicationSearchParams(params, pagination) {
	const searchParams = {
		_page: params.page || pagination.page || 1,
		_limit: params.limit || pagination.limit || 20,
		_extend: '@self.schema,@self.register',
	}

	Object.keys(params).forEach((key) => {
		if (key !== 'page' && key !== 'limit') {
			searchParams[key] = params[key]
		}
	})

	return searchParams
}

/**
 * A page of publications from the API answer, with a default for every missing field.
 *
 * @param {object} data - The API answer
 * @return {{results: Array, total: number, page: number, pages: number, limit: number, offset: number}} The page
 */
function publicationsPage(data) {
	return { results: data.results || [], ...withPageFallbacks(data) }
}

/**
 * The slug-based publications endpoint (GET /api/{catalogSlug}) with the
 * page's query.
 *
 * @param {{catalogId: string, params: object}} request - The catalog and the page parameters
 * @param {object} pagination - The store's pagination
 * @return {string} The url
 */
function publicationsUrl(request, pagination) {
	const queryParams = new URLSearchParams(
		publicationSearchParams(request.params, pagination),
	)
	return `/index.php/apps/opencatalogi/api/${request.catalogId}?${queryParams}`
}

/**
 * Load a catalog's publications page into the store, with both loading flags
 * on while it runs; a failure leaves an empty page.
 *
 * @param {object} store - The catalog store
 * @param {{catalogId: string, params: object}} request - The catalog and the page parameters
 * @return {Promise<void>}
 */
async function loadPublications(store, request) {
	store.loading = true
	objectStore.setLoading('publication', true)

	const url = publicationsUrl(request, store.pagination)

	try {
		await store.loadPublicationsPage(url)
	} catch (error) {
		console.error('Error fetching publications:', error)
		store.publications = publicationsPage({})
	} finally {
		store.loading = false
		objectStore.setLoading('publication', false)
	}
}

/**
 * What a publications page falls back to, field by field, when a value is
 * missing or falsy.
 */
const PAGE_FALLBACK = { total: 0, page: 1, pages: 0, limit: 20, offset: 0 }

/**
 * The paging fields of `values`, each falling back to PAGE_FALLBACK.
 *
 * @param {object} values - The page or API answer
 * @return {{total: number, page: number, pages: number, limit: number, offset: number}} The fields
 */
function withPageFallbacks(values) {
	return Object.fromEntries(
		Object.entries(PAGE_FALLBACK).map(([key, fallback]) => [
			key,
			values[key] || fallback,
		]),
	)
}

/**
 * A schema or register reference resolved to its object: an embedded object
 * as it is, an id through the map (by string key, then by number key).
 *
 * @param {object|string|number} ref - The reference
 * @param {object} map - Resolved objects keyed by id
 * @return {object|undefined} The object, when known
 */
function resolveRef(ref, map) {
	if (typeof ref === 'object') {
		return ref
	}

	return map[String(ref)] || map[Number(ref)]
}
/**
 * The schema and register references a publication carries: on `@self`, or
 * on the publication itself in the older shape.
 *
 * @param {object} publication - The publication
 * @return {{schemaRef: any, registerRef: any}} The references
 */
function publicationRefs(publication) {
	return {
		schemaRef: publication['@self']?.schema ?? publication.schema,
		registerRef: publication['@self']?.register ?? publication.register,
	}
}

/**
 * The object type of a publication in a page: its schema slug and the schema
 * and register ids, resolved through the page's `@self.schemas` and
 * `@self.registers` maps. Null when the publication lacks either reference.
 *
 * @param {object} publication - The publication
 * @param {object} data - The publications page from the API
 * @return {{slug: string|undefined, schema: any, register: any}|null} The object type
 */
function publicationObjectType(publication, data) {
	const refs = publicationRefs(publication)
	if (!refs.schemaRef || !refs.registerRef) return null

	return resolvedObjectType(refs, data['@self'] || {})
}

/**
 * The id of a resolved schema or register, else the reference itself.
 *
 * @param {object|undefined} resolved - The resolved object
 * @param {object|string|number} ref - The reference
 * @return {object|string|number} The id
 */
function resolvedId(resolved, ref) {
	return resolved?.id ?? ref
}

/**
 * An object type from a publication's schema and register references,
 * resolved through the page's schema and register maps.
 *
 * @param {{schemaRef: any, registerRef: any}} refs - The references
 * @param {{schemas?: object, registers?: object}} maps - The page's `@self` maps
 * @return {{slug: string|undefined, schema: any, register: any}} The object type
 */
function resolvedObjectType({ schemaRef, registerRef }, maps) {
	const schemaObj = resolveRef(schemaRef, maps.schemas || {})
	const registerObj = resolveRef(registerRef, maps.registers || {})
	return {
		slug: schemaObj?.slug,
		schema: resolvedId(schemaObj, schemaRef),
		register: resolvedId(registerObj, registerRef),
	}
}

/** @typedef {{id: string, title: string, [key: string]: any}} ObjectEntity */

/**
 * The state a fresh catalog store starts with.
 *
 * @return {object} The initial state.
 */
function initialCatalogState() {
	return {
		/** @type {import('../../entities/catalogi/catalogi.ts').Catalogi|null} */
		activeCatalog: null,

		/** @type {{id: string, title: string, [key: string]: any}|null} */
		activePublication: null,

		/** @type {Set<string>} */
		registeredTypes: new Set(),

		/** @type {boolean} */
		loading: false,

		/** @type {string} */
		viewMode: 'cards',

		/** @type {object} */
		pagination: {
			page: 1,
			limit: 20,
		},

		...initialCatalogPaging(),
		...initialCatalogLookups(),
	}
}

/**
 * The publication list a fresh catalog store starts with.
 *
 * @return {object} The initial publication list state.
 */
function initialCatalogPaging() {
	return {
		/** @type {{results: Array<any>, total: number, page: number, pages: number, limit: number, offset: number}} */
		publications: {
			results: [],
			total: 0,
			page: 1,
			pages: 0,
			limit: 20,
			offset: 0,
		},
	}
}

/**
 * The last-opened catalog and the schema and register lookups a fresh store starts with.
 *
 * @return {object} The initial lookup state.
 */
function initialCatalogLookups() {
	return {
		/** @type {string|null} */
		lastCatalogId: null,

		/** @type {{[key: string]: {id: number, slug: string, title: string}}} */
		schemas: {},

		/** @type {{[key: string]: {id: number, slug: string, title: string}}} */
		registers: {},
	}
}

/**
 * Store for managing catalogs and their publications in OpenCatalogi.
 *
 * @module Store
 * @package
 * @author Ruben Linde
 * @copyright 2024
 * @license EUPL-1.2
 * @version 1.0.0
 * @see {@link https://github.com/opencatalogi/opencatalogi}
 */
export const useCatalogStore = defineStore('catalog', {
	state: initialCatalogState,

	actions: {
		/**
		 * Set the view mode.
		 *
		 * @param {string} mode - The view mode to set ('cards' or 'table')
		 */
		/**
		 * @param mode
		 * @spec openspec/specs/catalogs/spec.md
		 */
		setViewMode(mode) {
			this.viewMode = mode
			console.info('Catalog view mode set to:', mode)
		},

		/**
		 * Set pagination details.
		 *
		 * @param {number} page - The current page number for pagination
		 * @param {number} limit - The number of items to display per page
		 */
		/**
		 * @param page
		 * @param limit
		 * @spec openspec/specs/catalogs/spec.md
		 */
		setPagination(page, limit = 20) {
			this.pagination = { page, limit }
			console.info('Catalog pagination set to', { page, limit })
		},

		/**
		 * Set the active catalog and fetch its publications
		 *
		 * @param {CatalogEntity} catalog The catalog to set as active
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/catalogs/spec.md
		 */
		async setActiveCatalog(catalog) {
			this.activeCatalog = new Catalogi(catalog)
			await this.fetchPublications()
		},

		/** @spec openspec/specs/catalogs/spec.md */
		async refreshPublications() {
			await this.fetchPublications()
		},

		/**
		 * Set the active publication
		 *
		 * @param {ObjectEntity} publication The publication to set as active
		 * @return {void}
		 */
		setActivePublication(publication) {
			this.activePublication = publication
		},

		/**
		 * Clear the active publication
		 *
		 * @return {void}
		 */
		/** @spec openspec/specs/catalogs/spec.md */
		clearActivePublication() {
			this.activePublication = null
		},

		/**
		 * Fetch publications for a catalog
		 *
		 * @param {object} params - Optional parameters for pagination and filtering
		 * @param {number} params.page - Page number (default: 1)
		 * @param {number} params.limit - Items per page (default: 20)
		 * @param {string|null} catalogId - The ID of the catalog to fetch publications for, if null the active catalog is used
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/catalogs/spec.md
		 */
		async fetchPublications(params = {}, catalogId = null) {
			const resolvedCatalogId = this.resolvePublicationsCatalog(catalogId)
			if (!resolvedCatalogId) {
				console.error(
					'[CatalogStore#fetchPublications] No catalog ID provided and no active catalog exists',
				)
				return
			}

			this.lastCatalogId = resolvedCatalogId

			await loadPublications(this, { catalogId: resolvedCatalogId, params })
		},

		/**
		 * The catalog to list publications for: the given one, else the active
		 * catalog's slug or id, else the last one listed.
		 *
		 * @param {string|null} catalogId - The requested catalog
		 * @return {string|number|null} The catalog slug or id
		 * @spec openspec/specs/catalogs/spec.md
		 */
		resolvePublicationsCatalog(catalogId) {
			return (
				catalogId
				|| this.activeCatalog?.slug
				|| this.activeCatalog?.id
				|| this.lastCatalogId
			)
		},

		/**
		 * GET one publications page and store it: the page, its pagination, the
		 * object types it uses and the publication collection.
		 *
		 * @param {string} url - The page URL
		 * @return {Promise<void>}
		 * @spec openspec/specs/catalogs/spec.md
		 */
		async loadPublicationsPage(url) {
			const response = await fetch(url, {
				method: 'GET',
				headers: buildHeaders(),
			})
			const data = await response.json()

			this.publications = publicationsPage(data)
			this.pagination = {
				page: this.publications.page,
				limit: this.publications.limit,
			}

			await this.registerPublicationTypes(data)

			objectStore.setCollection('publication', data.results)
		},

		/**
		 * Register the object type of each publication in a page with the object store, once per schema slug.
		 *
		 * The backend returns per-publication @self.schema / @self.register as IDs,
		 * with the resolved schema/register objects on data['@self'].schemas / .registers
		 * (keyed by id). Older shapes embedded the full object on the publication itself.
		 *
		 * @param {object} data - The publications page from the API
		 * @return {Promise<void>}
		 * @spec openspec/specs/catalogs/spec.md
		 */
		async registerPublicationTypes(data) {
			for (const publication of data.results || []) {
				const type = publicationObjectType(publication, data)
				if (type?.slug && !this.registeredTypes.has(type.slug)) {
					await objectStore.registerObjectType(
						type.slug,
						type.schema,
						type.register,
					)
					this.registeredTypes.add(type.slug)
				}
			}
		},

		/** @spec openspec/specs/catalogs/spec.md */
		async getPublicationAttachments() {
			const publication = objectStore.getActiveObject('publication')
			const register = publication['@self'].register
			const schema = publication['@self'].schema
			const id = publication.id

			const response = await fetch(
				`/index.php/apps/openregister/api/objects/${register}/${schema}/${id}/files`,
			)
			const data = await response.json()
			objectStore.setCollection('publicationAttachments', data.results || [])
		},

		/**
		 * Clear the active catalog and its publications
		 *
		 * @return {void}
		 */
		/** @spec openspec/specs/catalogs/spec.md */
		clearActiveCatalog() {
			// Unregister all object types
			for (const slug of this.registeredTypes) {
				objectStore.unregisterObjectType(slug)
			}
			this.registeredTypes.clear()

			this.activeCatalog = null
			this.activePublication = null
			this.publications = publicationsPage({})
		},
	},

	getters: {
		/**
		 * Get the list of available registers from the active catalog
		 *
		 * @return {Array<string>} List of register IDs
		 */
		/** @spec openspec/specs/catalogs/spec.md */
		availableRegisters() {
			return this.activeCatalog?.registers || []
		},

		/**
		 * Get the list of available schemas from the active catalog
		 *
		 * @return {Array<string>} List of schema IDs
		 */
		/** @spec openspec/specs/catalogs/spec.md */
		availableSchemas() {
			return this.activeCatalog?.schemas || []
		},

		/**
		 * Check if a catalog is currently active
		 *
		 * @return {boolean} True if a catalog is active
		 */
		hasActiveCatalog() {
			return this.activeCatalog !== null
		},

		/**
		 * Check if a publication is currently active
		 *
		 * @return {boolean} True if a publication is active
		 */
		hasActivePublication() {
			return this.activePublication !== null
		},

		/**
		 * Get the active publication
		 *
		 * @param {object} state - Store state
		 * @return {object|null} The active publication
		 */
		getActivePublication: (state) => state.activePublication,

		/**
		 * Get loading state for specific type
		 *
		 * @param {object} state - Store state
		 * @return {boolean}
		 */
		isLoading: (state) => state.loading || false,

		/**
		 * Get the publications collection
		 *
		 * @param {object} state - The store state
		 * @return {object} The publications collection
		 */
		getPublications: (state) => {
			return state.publications || null
		},

		/**
		 * Get pagination info for publications
		 *
		 * @param {object} state - The store state
		 * @return {object} The pagination info
		 */
		publicationPagination: (state) => {
			const { page, pages, total, limit, offset } = withPageFallbacks(
				state.publications,
			)
			return { page, pages, total, limit, offset }
		},
	},
})
