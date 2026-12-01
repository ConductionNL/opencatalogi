<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<div v-if="status === 'loading'" class="catalog-publications__loading">
		<NcLoadingIcon :size="64" />
	</div>
	<NcEmptyContent
		v-else-if="status === 'error'"
		:name="t('opencatalogi', 'Could not load the catalog')"
		:description="t('opencatalogi', 'Reload the page to try again.')">
		<template #icon>
			<DatabaseAlertOutline :size="64" />
		</template>
	</NcEmptyContent>
	<NcEmptyContent
		v-else-if="status === 'not-found'"
		:name="t('opencatalogi', 'Catalog not found')"
		:description="
			t('opencatalogi', 'No catalog has the slug {slug}.', {
				slug: catalogSlug,
			})
		">
		<template #icon>
			<DatabaseOffOutline :size="64" />
		</template>
	</NcEmptyContent>
	<NcEmptyContent
		v-else-if="pairs.length === 0"
		:name="
			t('opencatalogi', 'This catalog has no registers or schemas configured')
		"
		:description="
			t(
				'opencatalogi',
				'Add a register and a schema to the catalog to list its publications here.',
			)
		">
		<template #icon>
			<DatabaseCogOutline :size="64" />
		</template>
		<template v-if="catalogRoute" #action>
			<NcButton :to="catalogRoute">
				{{ t('opencatalogi', 'Open catalog') }}
			</NcButton>
		</template>
	</NcEmptyContent>
	<CnIndexPage
		v-else
		ref="index"
		:key="indexKey"
		v-bind="indexProps"
		:title="t('opencatalogi', 'Publications')"
		:description="t('opencatalogi', 'Manage your publications and their status')"
		:addLabel="t('opencatalogi', 'New Publication')"
		:showTitle="true"
		:register="String(primaryPair.register)"
		:schema="String(primaryPair.schema)"
		:collectionUrl="collectionUrl"
		:rowClickToView="true"
		:viewTo="rowTarget"
		:cardAccent="cardAccent"
		:rowIcon="isPublicationPagePair ? rowStatusIcon : null"
		:rowClass="rowClass"
		:editOpensDetail="true"
		@rowClick="onRowOpen"
		@rowAuxClick="onRowOpen"
		@view="onView"
		@editOpen="onEdit"
		@add="onAdd" />
</template>

<script>
import {
	CnIndexPage,
	isNewTabHandled,
	openRowTarget,
	registerIcons,
} from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcEmptyContent, NcLoadingIcon } from '@nextcloud/vue'
import DatabaseAlertOutline from 'vue-material-design-icons/DatabaseAlertOutline.vue'
import DatabaseCogOutline from 'vue-material-design-icons/DatabaseCogOutline.vue'
import DatabaseOffOutline from 'vue-material-design-icons/DatabaseOffOutline.vue'
import { catalogScopePairs, normaliseIdList } from '../../services/catalogScope.js'
import {
	getPublicationStatus,
	hasInvalidWindow,
} from '../../services/publicationStatus.js'
import { navigationStore, objectStore } from '../../store/store.js'

/**
 * The row icon of a row without a status. The table draws an icon for every row and falls back to a question mark for an empty name, so this one draws nothing.
 */
const NO_STATUS_ICON = 'PublicationRowNoStatus'
registerIcons({
	[NO_STATUS_ICON]: { name: NO_STATUS_ICON, render: () => null },
})

/** Listeners CnPageRenderer binds for its own row opening, which only works on `type:"index"` pages. */
const RENDERER_ROW_LISTENERS = [
	'onView',
	'onRowClick',
	'onRowAuxClick',
	'onEditOpen',
]

/**
 * CatalogPublicationsIndex: the publications of one catalog, scoped like the
 * backend's `/api/{catalogSlug}`, to the catalog's registers × schemas.
 *
 * Renders the library's CnIndexPage over all of the catalog's pairs at once,
 * listed from `/api/{catalogSlug}` through its `collectionUrl`. The page's own
 * pair is the publication pair when the catalog holds it, else its first pair.
 * Rows of the publication pair open on PublicationDetail, rows of any other
 * pair on the generic CatalogObjectDetail page. Edit opens the object modal
 * for every row that has a detail page, else CnIndexPage's form. Takes the
 * page config and route params from CnPageRenderer, and passes the rest of the
 * config through to CnIndexPage, plus `publicationPairConfig` when the page's
 * pair is the publication pair and `otherPairConfig` when it is not.
 *
 * @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003
 * @spec openspec/specs/publications/spec.md#requirement-an-object-of-another-schema-in-a-catalog-opens-on-its-own-detail-page-cos-001
 */
export default {
	name: 'CatalogPublicationsIndex',
	components: {
		CnIndexPage,
		DatabaseAlertOutline,
		DatabaseCogOutline,
		DatabaseOffOutline,
		NcButton,
		NcEmptyContent,
		NcLoadingIcon,
	},

	inject: {
		/** The app's handler map, which CnAppRoot provides as `customComponents`. */
		cnCustomComponents: { default: () => ({}) },
	},

	inheritAttrs: false,

	props: {
		/** The catalog slug, from the route. */
		catalogSlug: { type: String, required: true },
		/** The page's show and selectable toggles, spread onto CnIndexPage. */
		actionToggles: { type: Object, default: () => ({}) },
		/**
		 * The publication register and schema ids, the pair PublicationDetail
		 * shows. CnIndexPage gets the catalog's active pair instead.
		 */
		register: { type: String, default: '' },
		schema: { type: String, default: '' },
		/**
		 * CnIndexPage props that only fit the publication schema, such as its
		 * columns and row actions. Passed when the page's pair is the
		 * publication pair; its custom row actions show on publication rows only.
		 */
		publicationPairConfig: { type: Object, default: () => ({}) },
		/**
		 * CnIndexPage props for a catalog without the publication pair, such as
		 * a default column set, so not every schema property becomes a column.
		 */
		otherPairConfig: { type: Object, default: () => ({}) },
	},

	data() {
		return {
			/** The catalog from the by-slug lookup, when the menu list lacks it. */
			lookedUpCatalog: null,
			resolving: false,
			failed: false,
			resolveSequence: 0,
			/** A bulk action opened a dialog; when it closes the list reloads. */
			selectionActionOpen: false,
		}
	},

	computed: {
		/** @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003 */
		menuCatalogs() {
			return objectStore.menuCatalogs
		},

		/** @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003 */
		menuCatalog() {
			return (
				this.menuCatalogs.find(
					(catalog) => catalog.slug === this.catalogSlug,
				) ?? null
			)
		},

		/** @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003 */
		catalog() {
			if (this.menuCatalog) {
				return this.menuCatalog
			}
			return this.lookedUpCatalog?.slug === this.catalogSlug
				? this.lookedUpCatalog
				: null
		},

		/**
		 * @return {'loading'|'error'|'not-found'|'ready'}
		 *
		 * @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003
		 */
		status() {
			if (this.catalog) {
				return 'ready'
			}
			if (this.resolving) {
				return 'loading'
			}
			return this.failed ? 'error' : 'not-found'
		},

		/** @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003 */
		pairs() {
			return catalogScopePairs(this.catalog)
		},

		/**
		 * The publication register and schema ids, or null when either is unknown.
		 *
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-table-actions-and-pagination-req-tbl-003
		 */
		publicationPair() {
			const [register] = normaliseIdList([this.register])
			const [schema] = normaliseIdList([this.schema])
			return register !== undefined && schema !== undefined
				? { register, schema }
				: null
		},

		/**
		 * The page's own pair for CnIndexPage: the publication pair when the
		 * catalog holds it, else the catalog's first pair.
		 *
		 * @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003
		 */
		primaryPair() {
			return (
				this.pairs.find((pair) => this.isPublicationPair(pair))
				?? this.pairs[0]
				?? null
			)
		},

		/**
		 * The catalog's own list endpoint, which searches all of its pairs at once.
		 *
		 * @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003
		 */
		collectionUrl() {
			return generateUrl('/apps/opencatalogi/api/{catalogSlug}', {
				catalogSlug: this.catalogSlug,
			})
		},

		/** @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003 */
		indexKey() {
			const pair = this.primaryPair
			return `${this.catalogSlug}:${pair?.register}:${pair?.schema}`
		},

		/**
		 * Whether the page's pair is the publication pair, which picks the config.
		 *
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-table-actions-and-pagination-req-tbl-003
		 */
		isPublicationPagePair() {
			return this.isPublicationPair(this.primaryPair)
		},

		/**
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-table-actions-and-pagination-req-tbl-003
		 * @spec openspec/specs/publications/spec.md#requirement-a-catalog-without-the-publication-schema-lists-a-default-column-set-cos-003
		 */
		indexProps() {
			const attrs = { ...this.$attrs }
			for (const listener of RENDERER_ROW_LISTENERS) {
				delete attrs[listener]
			}
			if (!this.isPublicationPagePair) {
				return { ...this.actionToggles, ...attrs, ...this.otherPairConfig }
			}
			const config = { ...this.publicationPairConfig }
			if (Array.isArray(config.actions)) {
				// The publication's own actions (e.g. its file list) do not fit a row of another schema.
				config.actions = config.actions.map((action) =>
					action && typeof action === 'object'
						? {
								...action,
								visible: (row) =>
									this.isPublicationRow(row)
									&& (typeof action.visible === 'function'
										? action.visible(row)
										: action.visible !== false),
							}
						: action,
				)
			}
			if (Array.isArray(config.bulkActions)) {
				config.bulkActions =
					this.actionToggles.showDeleteAction === false
						? []
						: config.bulkActions.map((action) =>
								this.bindBulkAction(action),
							)
			}
			return {
				...this.actionToggles,
				...attrs,
				...config,
				...this.withNeverLiveLine(config),
			}
		},

		/**
		 * Whether one of the app's modals or dialogs is open.
		 *
		 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-list-reloads-after-a-selection-action-psa-002
		 */
		overlayOpen() {
			return Boolean(navigationStore.modal || navigationStore.dialog)
		},

		/** @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003 */
		catalogRoute() {
			const id = this.catalog?.id
			return id ? { name: 'CatalogDetail', params: { id: String(id) } } : null
		},
	},

	watch: {
		/**
		 * After a dialog a bulk action opened has closed, the list reloads and
		 * the selection clears, so the rows show what the dialog changed.
		 *
		 * @param {boolean} open Whether a modal or dialog is open.
		 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-list-reloads-after-a-selection-action-psa-002
		 */
		overlayOpen(open) {
			if (open || !this.selectionActionOpen) {
				return
			}
			this.selectionActionOpen = false
			const index = this.$refs.index
			index?.onSelect?.([])
			index?.onRefreshEvent?.()
		},

		catalogSlug: {
			immediate: true,
			/** @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003 */
			handler() {
				this.resolveCatalog()
			},
		},

		/**
		 * A reloaded menu list can drop the catalog or change its scope. A
		 * catalog the list holds updates through `menuCatalog`; one it lacks is
		 * looked up again.
		 *
		 * @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003
		 */
		menuCatalogs() {
			if (!this.resolving && !this.menuCatalog) {
				this.resolveCatalog({ walk: false })
			}
		},
	},

	methods: {
		/**
		 * Find the catalog for the current slug. The menu list is the source;
		 * on a deep link it may still be loading, so wait for it, and look the
		 * slug up on its own when the list does not hold it.
		 *
		 * @param {object} [options] Options.
		 * @param {boolean} [options.walk] Wait for the menu list first; false right after it reloaded.
		 * @return {Promise<void>}
		 * @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003
		 */
		async resolveCatalog({ walk = true } = {}) {
			const sequence = ++this.resolveSequence
			const isCurrent = () => sequence === this.resolveSequence
			const slug = this.catalogSlug
			this.failed = false
			if (this.menuCatalog) {
				this.resolving = false
				return
			}

			this.resolving = true
			try {
				if (walk) {
					// 0 joins a walk already in flight, or starts one when none is.
					await objectStore.fetchMenuCatalogs(0).catch((error) => {
						// eslint-disable-next-line no-console
						console.warn(
							'Failed to load the catalog menu entries:',
							error,
						)
					})
					if (!isCurrent() || this.menuCatalog) {
						return
					}
				}
				const catalog = await objectStore.fetchMenuCatalogBySlug(slug)
				if (isCurrent()) {
					this.lookedUpCatalog = catalog
				}
			} catch (error) {
				if (isCurrent()) {
					this.failed = true
				}
				// eslint-disable-next-line no-console
				console.warn(`Failed to look up the catalog "${slug}":`, error)
			} finally {
				if (isCurrent()) {
					this.resolving = false
				}
			}
		},

		/**
		 * Bind a bulk action whose `handler` names a function in the app's
		 * handler map, so it is called with the selected rows themselves and
		 * the action's own `props`, not only their ids. Any other entry is
		 * left to CnIndexPage.
		 *
		 * @param {object} action The manifest bulk action.
		 * @return {object} The action, with a bound handler when it names one.
		 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-selection-bar-opens-the-mass-dialogs-on-the-selected-publications-psa-001
		 */
		bindBulkAction(action) {
			const handler =
				action && typeof action.handler === 'string'
					? this.cnCustomComponents?.[action.handler]
					: null
			if (typeof handler !== 'function') {
				return action
			}
			return {
				...action,
				handler: (scope) => {
					const ids = (scope?.selectedIds || []).map(String)
					const objects = (this.$refs.index?.selectedObjects || []).filter(
						(row) => ids.includes(String(row?.id)),
					)
					const opened = handler({
						...scope,
						objects,
						props: action.props || {},
					})
					if (opened) {
						this.selectionActionOpen = true
					}
				},
			}
		},

		/**
		 * Whether a pair is the publication pair.
		 *
		 * @param {{register: number, schema: number}|null} pair The pair.
		 * @return {boolean} True for the publication pair.
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-table-actions-and-pagination-req-tbl-003
		 */
		isPublicationPair(pair) {
			const publication = this.publicationPair
			return Boolean(
				pair
				&& publication
				&& pair.register === publication.register
				&& pair.schema === publication.schema,
			)
		},

		/**
		 * Whether a row is a publication, by its own `@self` register and schema.
		 *
		 * @param {object} row The row.
		 * @return {boolean} True for a publication row.
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-table-actions-and-pagination-req-tbl-003
		 */
		isPublicationRow(row) {
			const self = row?.['@self'] || {}
			const [register] = normaliseIdList([self.register])
			const [schema] = normaliseIdList([self.schema])
			return this.isPublicationPair({ register, schema })
		},

		/**
		 * The table row classes: the status class that colors the row's icon, and for a publication whose window closes before it opens the never-live marking, since it never goes live.
		 *
		 * @param {object} row The row.
		 * @return {string} The classes, or none.
		 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
		 * @spec openspec/changes/publication-list-status-icons/specs/publications/spec.md#requirement-a-publication-row-starts-with-its-status-icon-req-psi-001
		 */
		rowClass(row) {
			const neverLive =
				this.isPublicationRow(row) && hasInvalidWindow(row)
					? 'publication-row--never-live'
					: ''
			return [this.rowStatusClass(row), neverLive].filter(Boolean).join(' ')
		},

		/**
		 * The second line of a publication's title cell: the never-goes-live label for a window that closes before it opens, so the table names it in text and not by colour alone.
		 *
		 * @param {object} row The row.
		 * @return {string} The label, or none.
		 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
		 */
		neverLiveLine(row) {
			return this.isPublicationRow(row) && hasInvalidWindow(row)
				? t(
						'opencatalogi',
						'Never goes live: the depublication date is on or before the publication date',
					)
				: ''
		},

		/**
		 * The column config with `neverLiveLine` as the second line of the title column, the one the table treats as the title: the first `link` column, else the first. An object column takes it directly; a schema key takes it through `columnOverrides`, which the table applies only to string columns. A column with a template line of its own keeps it.
		 *
		 * @param {object} config The page config.
		 * @return {object} The `columns` and `columnOverrides` to use, or none.
		 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
		 */
		withNeverLiveLine(config) {
			const columns = config.columns
			if (!Array.isArray(columns) || columns.length === 0) {
				return {}
			}
			const linked = columns.findIndex((c) => c?.link === true)
			const index = linked === -1 ? 0 : linked
			const column = columns[index]
			if (typeof column === 'string') {
				const overrides = config.columnOverrides || {}
				const own = overrides[column]?.secondary
				if (own !== undefined && typeof own !== 'function') {
					return {}
				}
				return {
					columnOverrides: {
						...overrides,
						[column]: {
							...overrides[column],
							secondary: (row) =>
								this.neverLiveLine(row) || (own ? own(row) : ''),
						},
					},
				}
			}
			const own = column?.secondary
			if (!column || (own !== undefined && typeof own !== 'function')) {
				return {}
			}
			const titled = [...columns]
			titled[index] = {
				...column,
				secondary: (row) => this.neverLiveLine(row) || (own ? own(row) : ''),
			}
			return { columns: titled }
		},

		/**
		 * The status icon a publication row starts with, the one its card shows; other rows get an icon that draws nothing.
		 *
		 * @param {object} row The table row.
		 * @return {string} The icon name.
		 * @spec openspec/changes/publication-list-status-icons/specs/publications/spec.md#requirement-a-publication-row-starts-with-its-status-icon-req-psi-001
		 */
		rowStatusIcon(row) {
			return this.cardAccent(row)?.icon ?? NO_STATUS_ICON
		},

		/**
		 * The class that colors a publication row's status icon by its status.
		 *
		 * @param {object} row The table row.
		 * @return {string} The class, or '' for none.
		 * @spec openspec/changes/publication-list-status-icons/specs/publications/spec.md#requirement-a-publication-row-starts-with-its-status-icon-req-psi-001
		 */
		rowStatusClass(row) {
			const variant = this.cardAccent(row)?.variant
			return variant ? `publication-row--${variant}` : ''
		},

		/**
		 * A publication card's status color and icon; other rows get none.
		 *
		 * @param {object} row The card's object.
		 * @return {?{variant: string, icon: string, label: string}}
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-publication-card-req-tbl-005
		 */
		cardAccent(row) {
			if (!this.isPublicationRow(row)) {
				return null
			}
			switch (getPublicationStatus(row)) {
				case 'published':
					return {
						variant: 'success',
						icon: 'ListBoxOutline',
						label: t('opencatalogi', 'Published'),
					}
				case 'depublished':
					return {
						variant: 'error',
						icon: 'AlertOutline',
						label: t('opencatalogi', 'Depublished'),
					}
				case 'scheduled':
					return {
						variant: 'info',
						icon: 'CalendarClock',
						label: t('opencatalogi', 'Scheduled'),
					}
				case 'invalid':
					return {
						variant: 'error',
						icon: 'AlertCircleOutline',
						label: t(
							'opencatalogi',
							'Never goes live: the depublication date is on or before the publication date',
						),
					}
				default:
					return {
						variant: 'warning',
						icon: 'Pencil',
						label: t('opencatalogi', 'Concept'),
					}
			}
		},

		/**
		 * Where a row opens: a publication on its detail page in this catalog,
		 * an object of another schema on the generic detail page for its pair.
		 *
		 * @param {object} row The row.
		 * @return {object|null} The router location, or null for a row without an id, register or schema.
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-table-actions-and-pagination-req-tbl-003
		 * @spec openspec/specs/publications/spec.md#requirement-an-object-of-another-schema-in-a-catalog-opens-on-its-own-detail-page-cos-001
		 */
		rowTarget(row) {
			const self = row?.['@self'] || {}
			const id = row?.id ?? self.id ?? self.uuid ?? row?.uuid
			if (id === undefined || id === null || id === '') {
				return null
			}
			if (this.isPublicationRow(row)) {
				return {
					name: 'PublicationDetail',
					params: { catalogSlug: this.catalogSlug, id: String(id) },
				}
			}
			const [register] = normaliseIdList([self.register])
			const [schema] = normaliseIdList([self.schema])
			if (register === undefined || schema === undefined) {
				return null
			}
			return {
				name: 'CatalogObjectDetail',
				params: {
					catalogSlug: this.catalogSlug,
					register: String(register),
					schema: String(schema),
					id: String(id),
				},
			}
		},

		/**
		 * Open a row on a click, a middle click or the View action, on its
		 * detail page. A ctrl/cmd/shift or middle click opens it in a new tab. A
		 * row without a detail page opens in the form for its own schema instead.
		 *
		 * @param {object} row The row.
		 * @param {Event} [event] The originating event, when there is one.
		 * @return {void}
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-table-actions-and-pagination-req-tbl-003
		 * @spec openspec/specs/publications/spec.md#requirement-an-object-of-another-schema-in-a-catalog-opens-on-its-own-detail-page-cos-001
		 */
		onRowOpen(row, event) {
			const nativeEvent =
				typeof Event !== 'undefined' && event instanceof Event
					? event
					: undefined
			if (isNewTabHandled(nativeEvent)) {
				return
			}
			const target = this.rowTarget(row)
			if (target) {
				openRowTarget(nativeEvent, target, this.$router)
				return
			}
			// A middle click has nothing to open in a new tab.
			if (nativeEvent?.button !== 1) {
				this.$refs.index?.openFormDialog(row)
			}
		},

		/**
		 * The View action: every row opens on its detail page.
		 *
		 * @param {object} row The row.
		 * @param {Event} [event] The originating event, when there is one.
		 * @return {void}
		 * @spec openspec/specs/publications/spec.md#requirement-an-object-of-another-schema-in-a-catalog-opens-on-its-own-detail-page-cos-001
		 */
		onView(row, event) {
			this.onRowOpen(row, event)
		},

		/**
		 * The Edit action: a row with a detail page, of any schema, opens in the
		 * app's own object modal with its Properties, Metadata and Files tabs. A
		 * row without numeric register and schema ids opens in CnIndexPage's form.
		 *
		 * @param {object} row The row.
		 * @return {void}
		 * @spec openspec/specs/generic-object-modals/spec.md#requirement-provide-single-object-lifecycle-modals-driven-by-the-navigation-store-gom-001
		 * @spec openspec/specs/publications/spec.md#requirement-an-object-of-another-schema-in-a-catalog-opens-on-its-own-detail-page-cos-001
		 */
		onEdit(row) {
			if (!this.rowTarget(row)) {
				this.$refs.index?.openFormDialog(row)
				return
			}
			objectStore.setActiveObject('publication', row)
			navigationStore.setModal('viewObject')
		},

		/**
		 * Open the app's own create modal, which lets the user pick a schema.
		 *
		 * @return {void}
		 * @spec openspec/specs/generic-object-modals/spec.md#requirement-provide-single-object-lifecycle-modals-driven-by-the-navigation-store-gom-001
		 */
		onAdd() {
			objectStore.setActiveObject('publication', null)
			navigationStore.setModal('viewObject')
		},
	},
}
</script>

<style scoped>
.catalog-publications__loading {
	display: flex;
	justify-content: center;
	padding: calc(var(--default-grid-baseline) * 10);
}

:deep(tr.publication-row--never-live > td) {
	background: color-mix(
		in srgb,
		var(--color-error) 8%,
		var(--color-main-background)
	);
}

:deep(tr.publication-row--never-live > td:first-child) {
	border-inline-start: 3px solid var(--color-error);
}

:deep(tr.publication-row--never-live .cn-table-cell__secondary) {
	color: var(--color-error-text);
	font-weight: 600;
}

/* A publication row's status icon, in the colors the card view uses. */
:deep(.publication-row--success .cn-table-col--icon .material-design-icon) {
	color: var(--color-element-success);
}

:deep(.publication-row--warning .cn-table-col--icon .material-design-icon) {
	color: var(--color-element-warning);
}

:deep(.publication-row--error .cn-table-col--icon .material-design-icon) {
	color: var(--color-element-error);
}

:deep(.publication-row--info .cn-table-col--icon .material-design-icon) {
	color: var(--color-element-info);
}
</style>
