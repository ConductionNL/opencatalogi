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
		:cardAccent="cardAccent"
		:rowIcon="showsPublicationStatus ? rowStatusIcon : null"
		:rowClass="rowClass"
		:editOpensDetail="true"
		@select="onSelectionChange"
		@editOpen="onEdit"
		@add="onAdd">
		<template #column-status="{ row, value }">
			<template v-if="isPublicationRow(row)">
				{{ statusLine(row) }}
			</template>
			<template v-else>
				{{ value ?? '—' }}
			</template>
		</template>
		<template #[filesColumnSlot]="{ row }">
			<NcCounterBubble :count="filesCount(row)" />
		</template>
		<template #[updatedColumnSlot]="{ value }">
			{{ formatDate(value) }}
		</template>
		<!-- A card shows what the table shows: the title column as its title and the other columns as its facts, in
			the table's order and as its cells read them, so the Columns tab picks them for both views. -->
		<template #card="{ object, selected }">
			<CnObjectCard
				:object="cardObject(object)"
				:schema="cardSchema()"
				:selectable="Boolean($refs.index?.selectable)"
				:clickToView="Boolean($refs.index?.rowClickOpens)"
				:selected="selected"
				:accent="cardAccent(object)"
				:class="rowClass(object)"
				data-testid="catalog-publications-card"
				v-on="cardListeners(object)"
				@mouseover="onCardHover(object, $event)">
				<template #metadata>
					<div
						v-for="column in cardFacts()"
						:key="column.key"
						class="catalog-publications__card-fact">
						<span class="catalog-publications__card-fact-label">
							{{ columnLabel(column) }}
						</span>
						<span v-if="cardFactKind(object, column) === 'status'">
							{{ statusLine(object) }}
						</span>
						<span v-else-if="cardFactKind(object, column) === 'files'">
							<NcCounterBubble :count="filesCount(object)" />
						</span>
						<span v-else-if="cardFactKind(object, column) === 'updated'">
							{{ formatDate(cardCellValue(object, column)) }}
						</span>
						<CnCellRenderer
							v-else
							v-bind="cardCellProps(object, column)" />
					</div>
				</template>
				<template v-if="$refs.index?.hasRowActions" #actions>
					<CnRowActions
						:actions="$refs.index.rowActionsFor(object)"
						:row="object"
						:rowLabel="$refs.index.rowTitleFor(object)"
						@action="$refs.index.onRowAction($event)" />
				</template>
			</CnObjectCard>
		</template>
		<!-- The active filters, above the table or cards and outside their frame, in every state: with no rows
			the library shows the empty state in place of the table and its header filters, and these stay. -->
		<template #before-collection>
			<div
				v-if="activeFilterChips().length > 0"
				class="catalog-publications__filters"
				data-testid="catalog-publications-filters">
				<span
					:id="filtersHeadingId"
					class="catalog-publications__filters-heading">
					{{ t('opencatalogi', 'Active filters') }}
				</span>
				<ul
					class="catalog-publications__filter-chips"
					:aria-labelledby="filtersHeadingId">
					<li
						v-for="chip in activeFilterChips()"
						:key="chip.key"
						class="catalog-publications__filter-chip">
						<span>{{ chip.text }}</span>
						<button
							type="button"
							class="catalog-publications__filter-chip-remove"
							:aria-label="chip.removeLabel"
							:title="chip.removeLabel"
							@click="removeFilterChip(chip)">
							<Close :size="16" />
						</button>
					</li>
				</ul>
				<NcButton
					variant="tertiary"
					data-testid="catalog-publications-clear-filters"
					@click="clearAllFilters">
					{{ t('opencatalogi', 'Clear all filters') }}
				</NcButton>
			</div>
		</template>
		<template #empty>
			<NcEmptyContent
				:name="emptyStateName()"
				:description="emptyStateDescription()"
				data-testid="catalog-publications-empty">
				<template #icon>
					<DatabaseSearch :size="64" />
				</template>
				<template v-if="activeFilterChips().length > 0" #action>
					<NcButton @click="clearAllFilters">
						{{ t('opencatalogi', 'Clear all filters') }}
					</NcButton>
				</template>
			</NcEmptyContent>
		</template>
	</CnIndexPage>
</template>

<script>
import {
	CnCellRenderer,
	CnIndexPage,
	CnObjectCard,
	CnRowActions,
	columnsFromSchema,
	registerIcons,
} from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import {
	NcButton,
	NcCounterBubble,
	NcEmptyContent,
	NcLoadingIcon,
} from '@nextcloud/vue'
import Close from 'vue-material-design-icons/Close.vue'
import DatabaseAlertOutline from 'vue-material-design-icons/DatabaseAlertOutline.vue'
import DatabaseCogOutline from 'vue-material-design-icons/DatabaseCogOutline.vue'
import DatabaseOffOutline from 'vue-material-design-icons/DatabaseOffOutline.vue'
import DatabaseSearch from 'vue-material-design-icons/DatabaseSearch.vue'
import {
	clearedColumnFilterParams,
	columnFilterDef,
	columnFilterParamKeys,
	columnFilterState,
	isColumnFilterActive,
} from '../../patches/nextcloud-vue/utils/columnFilters.js'
import { catalogScopePairs, normaliseIdList } from '../../services/catalogScope.js'
import getValidISOstring from '../../services/getValidISOstring.js'
import {
	DATE_ONLY,
	getPublicationStatus,
	hasInvalidWindow,
	readDate,
} from '../../services/publicationStatus.js'
import {
	canDepublish,
	canPublish,
	publicationDateFields,
} from '../../services/publicationWindow.js'
import { resolveSchema } from '../../services/schemaHelpers.js'
import { navigationStore, objectStore } from '../../store/store.js'

/**
 * The row icon of a row without a status. The table draws an icon for every row and falls back to a question mark for an empty name, so this one draws nothing.
 */
const NO_STATUS_ICON = 'PublicationRowNoStatus'
registerIcons({
	[NO_STATUS_ICON]: { name: NO_STATUS_ICON, render: () => null },
})

/** Each publication status's colour and icon, on its row, its card and its option in the Status filter. */
const STATUS_ICONS = {
	concept: { variant: 'warning', icon: 'Pencil' },
	scheduled: { variant: 'info', icon: 'CalendarClock' },
	published: { variant: 'success', icon: 'ListBoxOutline' },
	depublished: { variant: 'error', icon: 'AlertOutline' },
	invalid: { variant: 'error', icon: 'AlertCircleOutline' },
}

/** The Files and Updated columns, which the page renders itself in a table cell and on a card. */
const FILES_COLUMN_KEY = '@self.files'
const UPDATED_COLUMN_KEY = '@self.updated'

/** Their table cell slots, whose `@self.` keys a static slot name cannot hold. */
const FILES_COLUMN_SLOT = `column-${FILES_COLUMN_KEY}`
const UPDATED_COLUMN_SLOT = `column-${UPDATED_COLUMN_KEY}`

/** The system dates, which have no schema property behind them; the table renders them as date-times. */
const SYSTEM_DATE_KEYS = [
	'@self.created',
	'@self.updated',
	'@self.published',
	'@self.depublished',
]

/** The field a card reads its title from: the title column's value, which a dotted key such as `@self.name` cannot name. */
const CARD_TITLE_FIELD = '__cardTitle'

/** Listeners CnPageRenderer binds for its own row opening, which only works on `type:"index"` pages. */
const RENDERER_ROW_LISTENERS = [
	'onView',
	'onRowClick',
	'onRowAuxClick',
	'onEditOpen',
]

/**
 * Whether a row action's own `visible` rule shows it on a row.
 *
 * @param {object} action The row action.
 * @param {object} row The row.
 * @return {boolean} True when it shows.
 */
function isActionVisible(action, row) {
	return typeof action.visible === 'function'
		? action.visible(row)
		: action.visible !== false
}

/** The share of a catalog's schemas a property needs to be listed as shared by most of them. */
const SHARED_BY_MOST = 0.7

/**
 * A catalog's schema properties as sidebar column groups, by how many of the schemas have them: the keys every schema has, then a group of those at least SHARED_BY_MOST of them have, then a group per schema with its properties fewer schemas share. Such a property shows in the group of every schema that has it.
 *
 * @param {Array<object>} schemas The catalog's schemas, at least two.
 * @return {{shared: Array<string>, groups: Array<object>}} The shared keys and the groups after them.
 * @spec openspec/changes/publications-sidebar-columns-per-schema/specs/publications/spec.md#requirement-the-columns-tab-groups-the-properties-of-a-catalogs-schemas-psc-001
 */
function schemaColumnTiers(schemas) {
	const perSchema = schemas.map((schema) => columnsFromSchema(schema))
	const columns = new Map()
	const counts = new Map()
	perSchema.flat().forEach((column) => {
		if (!columns.has(column.key)) {
			columns.set(column.key, column)
		}
		counts.set(column.key, (counts.get(column.key) || 0) + 1)
	})
	const share = (key) => counts.get(key) / schemas.length
	const keys = [...columns.keys()]
	const groups = []
	const most = keys
		.filter((key) => share(key) < 1 && share(key) >= SHARED_BY_MOST)
		.map((key) => columns.get(key))
	if (most.length > 0) {
		groups.push({
			id: 'shared-by-most',
			label: t('opencatalogi', 'Shared by most schemas'),
			columns: most,
		})
	}
	schemas.forEach((schema, index) => {
		const own = perSchema[index].filter(
			(column) => share(column.key) < SHARED_BY_MOST,
		)
		if (own.length > 0) {
			groups.push({
				id: `schema-${schema.id}`,
				label: schema.title || schema.slug || String(schema.id),
				columns: own,
			})
		}
	})
	return { shared: keys.filter((key) => share(key) === 1), groups }
}

/** Whether a row offers the dialog a row action opens; a dialog not listed always applies. */
const ROW_DIALOG_APPLIES = {
	massPublishObjects: (row) => canPublish(row, Date.now()),
	massDepublishObjects: (row) => canDepublish(row, Date.now()),
}

/**
 * CatalogPublicationsIndex: the publications of one catalog, scoped like the
 * backend's `/api/{catalogSlug}`, to the catalog's registers × schemas.
 *
 * Renders the library's CnIndexPage over all of the catalog's pairs at once,
 * listed from `/api/{catalogSlug}` through its `collectionUrl`. The page's own
 * pair is the publication pair when the catalog holds it, else its first pair.
 * A row click selects the row; no row opens on a detail page, and there is no
 * View action. Edit opens the object modal for a row with numeric register and
 * schema ids, else CnIndexPage's form. Takes the
 * page config and route params from CnPageRenderer, and passes the rest of the
 * config through to CnIndexPage, plus `publicationPairConfig` when the page's
 * pair is the publication pair and `otherPairConfig` when it is not.
 * Publish and Depublish, in the selection bar and on a row, show where they apply.
 * A card shows the columns the table shows.
 *
 * @spec openspec/specs/publications/spec.md#requirement-publication-list-endpoint-must-filter-by-the-catalogs-configured-registers-and-schemas-pub-003
 * @spec openspec/changes/publications-table-without-detail-pages/specs/publications/spec.md#requirement-the-publications-table-selects-a-row-on-a-click-and-opens-it-in-the-object-dialog-ptd-001
 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
 */
export default {
	name: 'CatalogPublicationsIndex',
	components: {
		Close,
		CnCellRenderer,
		CnIndexPage,
		CnObjectCard,
		CnRowActions,
		DatabaseAlertOutline,
		DatabaseCogOutline,
		DatabaseOffOutline,
		DatabaseSearch,
		NcButton,
		NcCounterBubble,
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
			/**
			 * What opened the dialog the list reloads after, 'bulk' (which also clears the selection) or 'row', or null.
			 */
			selectionActionOpen: null,
			/** The ids CnIndexPage last reported selected; their rows are read from it. */
			selectedIds: [],
			filesColumnSlot: FILES_COLUMN_SLOT,
			updatedColumnSlot: UPDATED_COLUMN_SLOT,
		}
	},

	computed: {
		/**
		 * The id of the active filters' heading, which names their list for assistive technology.
		 *
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-active-filters-show-above-the-list-and-can-be-removed-phf-004
		 */
		filtersHeadingId() {
			return `catalog-publications-filters-${this.$.uid}`
		},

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
		 * Whether the table shows the publication status: a pair of the catalog has a schema that declares a publication date, as every Woo schema does. The status follows the dates alone, whatever the schema.
		 *
		 * @spec openspec/changes/publication-list-status-icons/specs/publications/spec.md#requirement-a-publication-row-starts-with-its-status-icon-req-psi-001
		 */
		showsPublicationStatus() {
			return this.pairs.some((pair) => this.hasPublicationDates(pair))
		},

		/**
		 * The catalog's table layout: the one it sets, else `publications` when a schema of the catalog declares a publication date, as a Woo catalog does, and `simple` otherwise.
		 *
		 * @return {'publications'|'simple'} The layout.
		 * @spec openspec/changes/publication-list-status-icons/specs/publications/spec.md#requirement-a-catalog-sets-the-layout-of-its-publications-table-req-psi-002
		 */
		tableLayout() {
			const own = this.catalog?.tableLayout
			if (own === 'publications' || own === 'simple') {
				return own
			}
			return this.showsPublicationStatus ? 'publications' : 'simple'
		},

		/**
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-table-actions-and-pagination-req-tbl-003
		 * @spec openspec/specs/publications/spec.md#requirement-a-catalog-without-the-publication-schema-lists-a-default-column-set-cos-003
		 * @spec openspec/changes/publications-sidebar-columns-per-schema/specs/publications/spec.md#requirement-the-columns-tab-groups-the-properties-of-a-catalogs-schemas-psc-001
		 */
		indexProps() {
			const attrs = { ...this.$attrs }
			for (const listener of RENDERER_ROW_LISTENERS) {
				delete attrs[listener]
			}
			if (attrs.sidebar) {
				attrs.sidebar = this.withFieldsTab(
					this.withSchemaColumnGroups(attrs.sidebar),
				)
			}
			const config = this.pairIndexConfig()
			return {
				...this.actionToggles,
				...attrs,
				...config,
				...(this.showsPublicationStatus
					? this.withNeverLiveLine(config)
					: {}),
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
		 * After a dialog a bulk or row action opened has closed, the list reloads, so the rows show what the dialog changed. A bulk action also clears the selection; a row action keeps it.
		 *
		 * @param {boolean} open Whether a modal or dialog is open.
		 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-the-list-reloads-after-a-selection-action-psa-002
		 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-a-row-can-be-published-or-depublished-on-its-own-psa-005
		 */
		overlayOpen(open) {
			if (open || !this.selectionActionOpen) {
				return
			}
			const index = this.$refs.index
			if (this.selectionActionOpen === 'bulk') {
				index?.onSelect?.([])
			}
			this.selectionActionOpen = null
			index?.onRefreshEvent?.()
		},

		/**
		 * A new index page (another catalog) starts without a selection.
		 *
		 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
		 */
		indexKey() {
			this.selectedIds = []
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
		 * Every filter on the list, as chips above it: one per column with a header filter set, any other filter the list carries (a sidebar facet, a filter on a column that is not shown), and the search term. Read from the index page while it renders, so the chips follow its filters.
		 *
		 * @return {Array<{key: string, text: string, removeLabel: string, params?: object, search?: boolean}>} The chips.
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-active-filters-show-above-the-list-and-can-be-removed-phf-004
		 */
		activeFilterChips() {
			const page = this.$refs.index
			if (!page) {
				return []
			}
			const filters = page.effectiveActiveFilters || {}
			const claimed = new Set()
			const chips = this.columnFilterChips(page, filters, claimed)
			for (const [key, raw] of Object.entries(filters)) {
				const values = (Array.isArray(raw) ? raw : [raw]).filter(
					(value) => value !== undefined && value !== null && value !== '',
				)
				if (claimed.has(key) || values.length === 0) {
					continue
				}
				chips.push(
					this.filterChip(
						key,
						this.filterKeyLabel(key, page.effectiveSchema),
						values.join(', '),
						{ [key]: [] },
					),
				)
			}
			const term = String(page.effectiveSearchValue || '').trim()
			if (term !== '') {
				chips.push({
					...this.filterChip('search', t('opencatalogi', 'Search'), term),
					search: true,
				})
			}
			return chips
		},

		/**
		 * The chips of the columns with a header filter set, read through the column filters the table itself uses. Every query parameter such a filter owns is added to `claimed`.
		 *
		 * @param {object} page The index page.
		 * @param {object} filters Its active filters.
		 * @param {Set<string>} claimed The parameters the chips cover so far.
		 * @return {Array<object>} The chips.
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-active-filters-show-above-the-list-and-can-be-removed-phf-004
		 */
		columnFilterChips(page, filters, claimed) {
			const columns =
				Array.isArray(page.renderedColumns)
				&& page.renderedColumns.length > 0
					? page.renderedColumns
					: this.indexProps.columns || []
			const chips = []
			for (const column of columns) {
				const def =
					column && typeof column === 'object'
						? columnFilterDef(column, page.effectiveSchema)
						: null
				if (!def || !isColumnFilterActive(def, filters)) {
					continue
				}
				columnFilterParamKeys(def).forEach((key) => claimed.add(key))
				chips.push(
					this.filterChip(
						column.key,
						t('opencatalogi', column.label || column.key),
						this.filterSummary(def, columnFilterState(def, filters)),
						clearedColumnFilterParams(def),
					),
				)
			}
			return chips
		},

		/**
		 * One chip: "Status: Published", and the name of its remove button.
		 *
		 * @param {string} key The chip's key.
		 * @param {string} label What it filters on.
		 * @param {string} value The value it filters on.
		 * @param {object} [params] The query parameters that clear it.
		 * @return {object} The chip.
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-active-filters-show-above-the-list-and-can-be-removed-phf-004
		 */
		filterChip(key, label, value, params) {
			return {
				key,
				params,
				text: t('opencatalogi', '{column}: {value}', {
					column: label,
					value,
				}),

				removeLabel: t('opencatalogi', 'Remove filter {column}', {
					column: label,
				}),
			}
		},

		/**
		 * The name of a filter no column shows: the title of the schema property it filters, else the property itself. `titel[like]` reads as "Titel".
		 *
		 * @param {string} key The query parameter.
		 * @param {object|null} schema The page's schema.
		 * @return {string} The name.
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-active-filters-show-above-the-list-and-can-be-removed-phf-004
		 */
		filterKeyLabel(key, schema) {
			const field = key.replace(/(\[[^\]]*\])+$/, '')
			return schema?.properties?.[field]?.title || field
		},

		/**
		 * A header filter's value as text: the chosen options, the term, the range or yes/no.
		 *
		 * @param {object} def The column's filter definition.
		 * @param {object} state The filter's state.
		 * @return {string} The text.
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-active-filters-show-above-the-list-and-can-be-removed-phf-004
		 */
		filterSummary(def, state) {
			if (def.kind === 'enum' || def.kind === 'reference') {
				const labels = Object.fromEntries(
					(def.options || []).map((option) => [
						option.value,
						option.label,
					]),
				)
				const chosen = (state.values || [])
					.map((value) => labels[value] ?? value)
					.join(', ')
				const range = def.range ? this.rangeSummary(state) : ''
				return range ? `${chosen}, ${range}` : chosen
			}
			if (def.kind === 'date' || def.kind === 'number') {
				return this.rangeSummary(state)
			}
			if (def.kind === 'boolean') {
				return state.value === 'true'
					? t('opencatalogi', 'Yes')
					: t('opencatalogi', 'No')
			}
			return state.value || ''
		},

		/**
		 * A range as text: "from … to …", "from …" or "up to …", none when it has no bound.
		 *
		 * @param {object} state The filter's state, with `from` and `to`.
		 * @return {string} The text.
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
		 */
		rangeSummary(state) {
			if (state.from && state.to) {
				return t('opencatalogi', '{from} to {to}', {
					from: state.from,
					to: state.to,
				})
			}
			if (state.from) {
				return t('opencatalogi', 'from {value}', { value: state.from })
			}
			return state.to
				? t('opencatalogi', 'up to {value}', { value: state.to })
				: ''
		},

		/**
		 * Remove one filter, through the index page as its header filter or search box would.
		 *
		 * @param {object} chip The chip from activeFilterChips().
		 * @return {void}
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-active-filters-show-above-the-list-and-can-be-removed-phf-004
		 */
		removeFilterChip(chip) {
			const page = this.$refs.index
			if (!page) {
				return
			}
			if (chip.search) {
				page.onSearchEvent('')
				return
			}
			page.onColumnFilterEvent({ key: chip.key, params: chip.params })
		},

		/**
		 * Clear every filter and the search term, through the index page.
		 *
		 * @return {void}
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-active-filters-show-above-the-list-and-can-be-removed-phf-004
		 */
		clearAllFilters() {
			this.$refs.index?.onClearFilters()
		},

		/**
		 * The empty state's heading: that the filters match nothing, or the page's own empty text.
		 *
		 * @return {string} The heading.
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-active-filters-show-above-the-list-and-can-be-removed-phf-004
		 */
		emptyStateName() {
			return this.activeFilterChips().length > 0
				? t('opencatalogi', 'No publications match these filters')
				: t('opencatalogi', 'No publications found')
		},

		/**
		 * The empty state's line under the heading, telling how to get the publications back when filters emptied the list.
		 *
		 * @return {string} The description, or none.
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-active-filters-show-above-the-list-and-can-be-removed-phf-004
		 */
		emptyStateDescription() {
			return this.activeFilterChips().length > 0
				? t(
						'opencatalogi',
						'Remove a filter, or clear them all, to see publications again.',
					)
				: ''
		},

		/**
		 * A column with its status filter labelled in the user's language, each status with the icon its rows show, and a date range under its options. The Status column filters on the backend's `_status`, whose values are the status ids; the manifest cannot translate, so the labels come from here. The range filters `_statusDate` on the date each status is about, for the statuses that have one.
		 *
		 * @param {object|string} column The column.
		 * @return {object|string} The column, with `enumLabels`, `enumIcons` and `filterRange` when it filters on `_status`.
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
		 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-the-status-filter-shows-each-statuss-icon-plf-003
		 */
		withStatusFilterLabels(column) {
			if (column?.filterField !== '_status') {
				return column
			}
			return {
				...column,
				enumLabels: {
					concept: t('opencatalogi', 'Concept'),
					scheduled: t('opencatalogi', 'Scheduled'),
					published: t('opencatalogi', 'Published'),
					depublished: t('opencatalogi', 'Depublished'),
					invalid: t('opencatalogi', 'Never goes live'),
				},

				enumIcons: STATUS_ICONS,

				filterRange: {
					key: '_statusDate',
					for: ['scheduled', 'published', 'depublished'],
					label: t('opencatalogi', 'Date'),
					hint: t(
						'opencatalogi',
						'The publication date for Scheduled and Published, the depublication date for Depublished.',
					),

					disabledHint: t(
						'opencatalogi',
						'Choose Scheduled, Published or Depublished to filter on their date.',
					),
				},
			}
		},

		/**
		 * The config of the page's pair for the index page: the publication pair's or the other pair's. The columns follow the catalog's table layout instead: the publication pair's for the publications layout, the other pair's for the simple one. Row actions that open a mass dialog on their row are bound and show on a row of any schema where they apply; the publication pair's other row actions are kept to publication rows. Bulk actions are bound (none without the delete action).
		 *
		 * @return {object} The config.
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-table-actions-and-pagination-req-tbl-003
		 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-a-row-can-be-published-or-depublished-on-its-own-psa-005
		 * @spec openspec/changes/publication-list-status-icons/specs/publications/spec.md#requirement-a-catalog-sets-the-layout-of-its-publications-table-req-psi-002
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
		 */
		pairIndexConfig() {
			const publicationPair = this.isPublicationPagePair
			const config = {
				...(publicationPair
					? this.publicationPairConfig
					: this.otherPairConfig),
			}
			const layoutColumns =
				this.tableLayout === 'publications'
					? this.publicationPairConfig.columns
					: this.otherPairConfig.columns
			if (Array.isArray(layoutColumns)) {
				config.columns = layoutColumns.map((column) =>
					this.withStatusFilterLabels(column),
				)
			}
			if (Array.isArray(config.actions)) {
				config.actions = config.actions.map((action) => {
					if (this.isRowDialogAction(action)) {
						return this.bindRowDialogAction(action)
					}
					return publicationPair
						? this.publicationRowAction(action)
						: action
				})
			}
			if (Array.isArray(config.bulkActions)) {
				config.bulkActions = this.boundBulkActions(config.bulkActions)
			}
			return config
		},

		/**
		 * The sidebar config with the catalog's schemas in its Columns tab, grouped by how many schemas share a property. The first accordion lists the properties every schema has, the next those of at least 70% of the schemas, and then each schema with properties fewer schemas share gets an accordion of its own, under its title, with those. A catalog of one schema keeps the sidebar as configured.
		 *
		 * The library builds its first accordion, and the sidebar's filters, from the schema it hands the sidebar, and CnIndexPage spreads `sidebar.search` over the sidebar's props last. So the page hands it its own schema with only the shared properties, and names that accordion, through `sidebar.search`.
		 *
		 * @param {object} sidebar The configured sidebar.
		 * @return {object} The sidebar to use.
		 * @spec openspec/changes/publications-sidebar-columns-per-schema/specs/publications/spec.md#requirement-the-columns-tab-groups-the-properties-of-a-catalogs-schemas-psc-001
		 */
		withSchemaColumnGroups(sidebar) {
			const schemas = [...new Set(this.pairs.map((pair) => pair.schema))]
				.map((schemaId) => resolveSchema({ '@self': { schema: schemaId } }))
				.filter(Boolean)
			if (schemas.length < 2) {
				return sidebar
			}
			const { shared, groups } = schemaColumnTiers(schemas)
			const page =
				resolveSchema({ '@self': { schema: this.primaryPair?.schema } })
				|| schemas[0]
			const sharedProperties = Object.fromEntries(
				Object.entries(page.properties || {}).filter(([key]) =>
					shared.includes(key),
				),
			)
			return {
				...sidebar,
				columnGroups: [...(sidebar.columnGroups || []), ...groups],
				search: {
					...sidebar.search,
					schema: { ...page, properties: sharedProperties },
					propertiesGroupLabel: t('opencatalogi', 'Shared by all schemas'),
				},
			}
		},

		/**
		 * The sidebar config with its Columns tab named Fields: the tab picks the table's columns and the cards' facts alike. CnIndexPage spreads `sidebar.search` over the sidebar's props, so the name goes there.
		 *
		 * @param {object} sidebar The sidebar config.
		 * @return {object} The sidebar to use.
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-the-sidebar-tab-that-picks-the-columns-is-named-fields-pcf-002
		 */
		withFieldsTab(sidebar) {
			return {
				...sidebar,
				search: {
					...sidebar.search,
					columnsTabLabel: t('opencatalogi', 'Fields'),
				},
			}
		},

		/**
		 * Whether a row action opens a mass dialog on its own row: its handler is `openSelectionDialog` and its `props` name the dialog.
		 *
		 * @param {object|string} action The row action, or a built-in placeholder.
		 * @return {boolean} True when it does.
		 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-a-row-can-be-published-or-depublished-on-its-own-psa-005
		 */
		isRowDialogAction(action) {
			return Boolean(
				action
				&& typeof action === 'object'
				&& action.handler === 'openSelectionDialog'
				&& typeof this.cnCustomComponents?.openSelectionDialog === 'function'
				&& (action.props?.dialog || action.props?.modal),
			)
		},

		/**
		 * A row action that opens its dialog on its own row, shown where that dialog applies to the row. The list reloads when the dialog closes.
		 *
		 * @param {object} action The row action.
		 * @return {object} The bound action.
		 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-a-row-can-be-published-or-depublished-on-its-own-psa-005
		 */
		bindRowDialogAction(action) {
			const handler = this.cnCustomComponents.openSelectionDialog
			const props = action.props
			const applies = ROW_DIALOG_APPLIES[props.dialog || props.modal]
			return {
				...action,
				visible: (row) =>
					isActionVisible(action, row) && (!applies || applies(row)),

				handler: (row) => {
					if (handler({ objects: [row], props })) {
						this.selectionActionOpen = 'row'
					}
				},
			}
		},

		/**
		 * A row action of the publications config, shown on the rows that have a status: those of a schema that declares a publication date. The actions are about a publication's dates and files, so a row without a publication date gets none of them.
		 *
		 * @param {object|string} action The row action, or a built-in placeholder.
		 * @return {object|string} The action.
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-table-actions-and-pagination-req-tbl-003
		 */
		publicationRowAction(action) {
			if (!action || typeof action !== 'object') {
				return action
			}
			return {
				...action,
				visible: (row) =>
					this.isPublicationRow(row) && isActionVisible(action, row),
			}
		},

		/**
		 * Bind the bulk actions that apply to the selection, or none when the page has no delete action.
		 *
		 * @param {Array<object>} bulkActions The bulk actions.
		 * @return {Array<object>} The bound actions.
		 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-selection-actions-follow-the-delete-right-psa-003
		 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
		 */
		boundBulkActions(bulkActions) {
			if (this.actionToggles.showDeleteAction === false) {
				return []
			}
			return bulkActions
				.filter((action) => this.appliesToSelection(action))
				.map((action) => this.bindBulkAction(action))
		},

		/**
		 * Whether a bulk action applies to the selection: a dialog with a row rule (Publish, Depublish) needs a selected row it applies to, so the bar never offers an action every selected row would skip.
		 *
		 * @param {object} action The bulk action.
		 * @return {boolean} True when it applies.
		 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
		 */
		appliesToSelection(action) {
			const applies =
				ROW_DIALOG_APPLIES[action?.props?.dialog || action?.props?.modal]
			return !applies || this.selectedRowsNow().some((row) => applies(row))
		},

		/**
		 * The selected rows as CnIndexPage holds them now, so the bar follows a reload or a page change. Read inside a computed, CnIndexPage's `selectedObjects` is tracked from the first selection on.
		 *
		 * @return {Array<object>} The selected rows on the current page.
		 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
		 */
		selectedRowsNow() {
			if (this.selectedIds.length === 0) {
				return []
			}
			return this.$refs.index?.selectedObjects || []
		},

		/**
		 * Note the selection, so the bulk actions are worked out again.
		 *
		 * @param {Array<string>} ids The selected ids.
		 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
		 */
		onSelectionChange(ids) {
			this.selectedIds = Array.isArray(ids) ? [...ids] : []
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
						this.selectionActionOpen = 'bulk'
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
		 * Whether a pair's schema declares a publication date, under the English or the Dutch name.
		 *
		 * @param {{register: number, schema: number}|null} pair The pair.
		 * @return {boolean} True when it does.
		 * @spec openspec/changes/publication-list-status-icons/specs/publications/spec.md#requirement-a-publication-row-starts-with-its-status-icon-req-psi-001
		 */
		hasPublicationDates(pair) {
			return Boolean(
				pair
				&& publicationDateFields({ '@self': { schema: pair.schema } })
					.publication,
			)
		},

		/**
		 * Whether a row is a publication, by its own `@self` schema: one that declares a publication date, under the English or the Dutch name. The status follows the dates alone, whatever the schema.
		 *
		 * @param {object} row The row.
		 * @return {boolean} True for a publication row.
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-table-actions-and-pagination-req-tbl-003
		 * @spec openspec/changes/publication-list-status-icons/specs/publications/spec.md#requirement-a-publication-row-starts-with-its-status-icon-req-psi-001
		 */
		isPublicationRow(row) {
			const [schema] = normaliseIdList([row?.['@self']?.schema])
			return this.hasPublicationDates({ schema })
		},

		/**
		 * The classes of a table row and of its card: the status class that colors the row's icon, and for a publication whose window closes before it opens the never-live marking, since it never goes live, which tints the row and the card.
		 *
		 * @param {object} row The row.
		 * @return {string} The classes, or none.
		 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
		 * @spec openspec/changes/publication-list-status-icons/specs/publications/spec.md#requirement-a-publication-row-starts-with-its-status-icon-req-psi-001
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
		 */
		rowClass(row) {
			const neverLive =
				this.isPublicationRow(row) && hasInvalidWindow(this.statusDates(row))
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
			return this.isPublicationRow(row)
				&& hasInvalidWindow(this.statusDates(row))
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
			switch (getPublicationStatus(this.statusDates(row))) {
				case 'published':
					return {
						...STATUS_ICONS.published,
						label: t('opencatalogi', 'Published'),
					}
				case 'depublished':
					return {
						...STATUS_ICONS.depublished,
						label: t('opencatalogi', 'Depublished'),
					}
				case 'scheduled':
					return {
						...STATUS_ICONS.scheduled,
						label: t('opencatalogi', 'Scheduled'),
					}
				case 'invalid':
					return {
						...STATUS_ICONS.invalid,
						label: t(
							'opencatalogi',
							'Never goes live: the depublication date is on or before the publication date',
						),
					}
				default:
					return {
						...STATUS_ICONS.concept,
						label: t('opencatalogi', 'Concept'),
					}
			}
		},

		/**
		 * The columns the list shows, in the table's order: those the index page renders after the Columns tab, else the configured ones. A column given as a key becomes `{ key }`.
		 *
		 * @return {Array<object>} The columns.
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
		 */
		listColumns() {
			const page = this.$refs.index
			const columns =
				Array.isArray(page?.renderedColumns)
				&& page.renderedColumns.length > 0
					? page.renderedColumns
					: this.indexProps.columns || []
			return columns
				.map((column) =>
					typeof column === 'string' ? { key: column } : column,
				)
				.filter(
					(column) =>
						typeof column?.key === 'string'
						&& column.key !== ''
						&& !column.key.startsWith('__'),
				)
		},

		/**
		 * The column the table takes for the title: the first `link` column, else the first.
		 *
		 * @param {Array<object>} columns The columns the list shows.
		 * @return {?object} The title column, or none.
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
		 */
		titleColumn(columns) {
			return (
				columns.find((column) => column.link === true) ?? columns[0] ?? null
			)
		},

		/**
		 * A card's facts: every column the list shows but the title column, in the table's order.
		 *
		 * @return {Array<object>} The columns.
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
		 */
		cardFacts() {
			const columns = this.listColumns()
			const title = this.titleColumn(columns)
			return columns.filter((column) => column !== title)
		},

		/**
		 * The object a card draws: the row, with its title column's value in the field the card reads its title from. A title that is not text leaves the card its own fallback, the row's title, name or id.
		 *
		 * @param {object} row The row.
		 * @return {object} The card's object.
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
		 */
		cardObject(row) {
			return { ...row, [CARD_TITLE_FIELD]: this.cardTitle(row) || undefined }
		},

		/**
		 * The text of a row's title column, or '' when it holds no text.
		 *
		 * @param {object} row The row.
		 * @return {string} The title.
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
		 */
		cardTitle(row) {
			const title = this.titleColumn(this.listColumns())
			const value = title ? this.cardCellValue(row, title) : undefined
			return typeof value === 'string' || typeof value === 'number'
				? String(value)
				: ''
		},

		/**
		 * On hovering a card's title, give it the full title as its tooltip while the card cuts it off, and none while it fits, as the table does for its cells. Read on every hover, so a card resized since answers for its new width. The text is the card's own title, not the heading's text, which also holds the status icon.
		 *
		 * @param {object} row The card's row.
		 * @param {MouseEvent} event The mouseover event.
		 * @return {void}
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
		 */
		onCardHover(row, event) {
			const heading = event?.target?.closest?.('.cn-object-card__title')
			if (!heading) {
				return
			}
			// 1px of tolerance, as the table's check: sub-pixel rounding otherwise reports a title that fits as cut off.
			if (heading.scrollWidth - heading.clientWidth > 1) {
				const text =
					this.cardTitle(row)
					|| String(row.title || row.name || row.id || '')
				heading.setAttribute('title', text)
			} else {
				heading.removeAttribute('title')
			}
		},

		/**
		 * The schema a card is drawn with, the same for every row of any schema: its title from the title column, and a property per fact, without which the card leaves out the block the `#metadata` slot fills with them. It names no description or image, so a card shows the list's columns only.
		 *
		 * @return {object} The schema.
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
		 */
		cardSchema() {
			return {
				properties: Object.fromEntries(
					this.cardFacts().map((column) => [column.key, {}]),
				),

				configuration: { objectNameField: CARD_TITLE_FIELD },
			}
		},

		/**
		 * The listeners of a card, as CnCardGrid binds them on its own: a selectable card selects through `select`, and only a card that opens its row gets `click`. The index page is read when the event fires.
		 *
		 * @param {object} row The card's row.
		 * @return {object} The listeners.
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
		 */
		cardListeners(row) {
			const page = this.$refs.index
			const listeners = {
				select: () => {
					const index = this.$refs.index
					index?.onSelect(
						index.toggleIdInArray(
							index.internalSelectedIds,
							row[index.rowKey],
						),
					)
				},
			}
			if (!page?.selectable || page.rowClickOpens) {
				listeners.click = (card, event) =>
					this.$refs.index?.onRowClick(row, event)
				listeners['aux-click'] = (card, event) =>
					this.$refs.index?.onRowAuxClick(row, event)
			}
			return listeners
		},

		/**
		 * How a card renders a fact: as the page's own table cell for Status (on a publication), Files and Updated, else as the table's cell renderer does.
		 *
		 * @param {object} row The card's row.
		 * @param {object} column The fact's column.
		 * @return {'status'|'files'|'updated'|'cell'} The kind.
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
		 */
		cardFactKind(row, column) {
			if (column.key === 'status' && this.isPublicationRow(row)) {
				return 'status'
			}
			if (column.key === FILES_COLUMN_KEY) {
				return 'files'
			}
			return column.key === UPDATED_COLUMN_KEY ? 'updated' : 'cell'
		},

		/**
		 * A column's name in the user's language: its label, else the title of the page schema's property, else its key.
		 *
		 * @param {object} column The column.
		 * @return {string} The name.
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
		 */
		columnLabel(column) {
			const property =
				this.$refs.index?.effectiveSchema?.properties?.[column.key]
			return t('opencatalogi', column.label || property?.title || column.key)
		},

		/**
		 * A row's value of a column, as the table's cell reads it: a dotted key as a path, else the top-level field, else the same field of `@self`.
		 *
		 * @param {object} row The row.
		 * @param {object} column The column; its `valueField` wins over its key.
		 * @return {unknown} The value.
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
		 */
		cardCellValue(row, column) {
			const key = column.valueField || column.key
			if (key.includes('.')) {
				return key.split('.').reduce((value, part) => value?.[part], row)
			}
			const self = row?.['@self']
			if (row?.[key] === undefined && self && typeof self === 'object') {
				return self[key]
			}
			return row?.[key]
		},

		/**
		 * The property a fact renders by, as the table's cell takes it: the row's own schema property (else the page schema's), with the column's type, format and enum over it; a system date without one is a date-time.
		 *
		 * @param {object} row The row.
		 * @param {object} column The column.
		 * @return {object} The property.
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
		 */
		cardCellProperty(row, column) {
			const field = column.valueField || column.key
			const own =
				resolveSchema(row)?.properties?.[field]
				|| this.$refs.index?.effectiveSchema?.properties?.[field]
				|| {}
			const format = typeof column.format === 'string' ? column.format : null
			if (
				Object.keys(own).length === 0
				&& SYSTEM_DATE_KEYS.includes(column.key)
				&& !column.type
				&& !format
			) {
				return { type: 'string', format: 'date-time' }
			}
			return {
				...own,
				...(column.type ? { type: column.type } : {}),
				...(format ? { format } : {}),
				...(column.enum
					? {
							enum: column.enum,
							enumLabels: column.enumLabels || own.enumLabels,
						}
					: {}),
			}
		},

		/**
		 * The cell renderer's props for a fact, as the table hands them for its cell, cut at 60 characters as a card's facts are.
		 *
		 * @param {object} row The row.
		 * @param {object} column The column.
		 * @return {object} The props.
		 * @spec openspec/changes/publications-cards-follow-columns/specs/publications/spec.md#requirement-a-publication-card-shows-the-columns-the-list-shows-pcf-001
		 */
		cardCellProps(row, column) {
			return {
				value: this.cardCellValue(row, column),
				property: this.cardCellProperty(row, column),
				formatter: column.formatter || null,
				formatterOptions: column.formatterOptions || null,
				widget: column.widget || null,
				widgetProps: column.widgetProps || undefined,
				format: typeof column.format === 'object' ? column.format : null,
				row,
				truncate: 60,
			}
		},

		/**
		 * A row's publication and depublication date, under the names its schema declares, as the Status filter and the dashboard read them: a schema that declares both the English and the Dutch name is read under the English one, and a schema without a depublication date has none. A row whose schema is not known is read per value, the English name first.
		 *
		 * @param {object} row The row.
		 * @return {{publicationDate: ?string, depublicationDate: ?string}} The two dates.
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-publications-table-filters-on-publication-status-phf-001
		 */
		statusDates(row) {
			const fields = publicationDateFields(row)
			if (!fields.publication) {
				return {
					publicationDate: row?.publicationDate ?? row?.publicatiedatum,
					depublicationDate:
						row?.depublicationDate ?? row?.depublicatiedatum,
				}
			}
			return {
				publicationDate: row?.[fields.publication],
				depublicationDate: fields.depublication
					? row?.[fields.depublication]
					: null,
			}
		},

		/**
		 * A publication's Status cell, as its card reads it: the date it went live, the date it goes live, or the date it was withdrawn.
		 *
		 * @param {object} row The table row.
		 * @return {string} The status line.
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-publication-card-req-tbl-005
		 */
		statusLine(row) {
			const dates = this.statusDates(row)
			const publicationDate = dates.publicationDate
			switch (getPublicationStatus(dates)) {
				case 'published':
					return t('opencatalogi', 'Published on {date}', {
						date: this.formatDay(publicationDate),
					})
				case 'scheduled':
					return t('opencatalogi', 'Scheduled for {date}', {
						date: this.formatDay(publicationDate),
					})
				case 'depublished':
					return t('opencatalogi', 'Depublished on {date}', {
						date: this.formatDay(dates.depublicationDate),
					})
				case 'invalid':
					return t(
						'opencatalogi',
						'Never goes live: the depublication date is on or before the publication date',
					)
				default:
					return t('opencatalogi', 'Concept')
			}
		},

		/**
		 * The number of files a row holds, as its card counts them.
		 *
		 * @param {object} row The table row.
		 * @return {number} The file count.
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-publication-card-req-tbl-005
		 */
		filesCount(row) {
			const self = row?.['@self'] || {}
			const counted =
				self.filesCount || self.attachmentsCount || self.attachmentCount
			if (typeof counted === 'number') {
				return counted
			}
			if (Array.isArray(self.files)) {
				return self.files.length
			}
			return self.files ? 1 : 0
		},

		/**
		 * A date written out with its time in the user's locale, as the card shows it; a value that is not an ISO 8601 date-time is shown as it is.
		 *
		 * @param {string} value The date.
		 * @return {string} The date, or a dash for none.
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-publication-card-req-tbl-005
		 */
		formatDate(value) {
			if (!value) {
				return '—'
			}
			return getValidISOstring(value)
				? new Date(value).toLocaleString()
				: value
		},

		/**
		 * A date without its time in the user's locale, read as the status reads it (`readDate`). A date-only value (`2024-01-01`) is shown as the day it names, in any time zone; a date and time as the day it falls on where the user is; a value that is no date as it is.
		 *
		 * @param {string} value The date.
		 * @return {string} The date, or a dash for none.
		 * @spec openspec/specs/retrofit-2026-05-26-object-table-listing/spec.md#requirement-publication-card-req-tbl-005
		 */
		formatDay(value) {
			if (!value) {
				return '—'
			}
			const date = readDate(value)
			if (date === null) {
				return value
			}
			return DATE_ONLY.test(value)
				? date.toLocaleDateString(undefined, { timeZone: 'UTC' })
				: date.toLocaleDateString()
		},

		/**
		 * Whether a row opens in the app's object modal: it has an id and numeric register and schema ids, of any schema. The table opens no row on a detail page.
		 *
		 * @param {object} row The row.
		 * @return {boolean} True when the object modal can open it.
		 * @spec openspec/changes/publications-table-without-detail-pages/specs/publications/spec.md#requirement-the-publications-table-selects-a-row-on-a-click-and-opens-it-in-the-object-dialog-ptd-001
		 */
		opensInObjectModal(row) {
			const self = row?.['@self'] || {}
			const id = row?.id ?? self.id ?? self.uuid ?? row?.uuid
			const [register] = normaliseIdList([self.register])
			const [schema] = normaliseIdList([self.schema])
			return (
				id !== undefined
				&& id !== null
				&& id !== ''
				&& register !== undefined
				&& schema !== undefined
			)
		},

		/**
		 * The Edit action: a row with numeric register and schema ids, of any schema, opens in the
		 * app's own object modal with its Properties, Metadata and Files tabs. A
		 * row without them opens in CnIndexPage's form.
		 *
		 * @param {object} row The row.
		 * @return {void}
		 * @spec openspec/specs/generic-object-modals/spec.md#requirement-provide-single-object-lifecycle-modals-driven-by-the-navigation-store-gom-001
		 * @spec openspec/changes/publications-table-without-detail-pages/specs/publications/spec.md#requirement-the-publications-table-selects-a-row-on-a-click-and-opens-it-in-the-object-dialog-ptd-001
		 */
		onEdit(row) {
			if (!this.opensInObjectModal(row)) {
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

/* The active filters: a row of chips between the toolbar and the list, outside
   the table's frame, so it stays when the list is empty. The library's own
   chips, inside the table's frame, are hidden here: these replace them. Chip
   text is the primary light text on its light background (4.5:1 in
   Nextcloud's themes); the remove button is a 24px target with a 16px icon. */
:deep(.cn-data-table__filter-chips) {
	display: none;
}

.catalog-publications__filters {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-block: 0 calc(var(--default-grid-baseline) * 3);
}

.catalog-publications__filters-heading {
	color: var(--color-text-maxcontrast);
	font-weight: bold;
}

.catalog-publications__filter-chips {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	margin: 0;
	padding: 0;
	list-style: none;
}

.catalog-publications__filter-chip {
	display: inline-flex;
	align-items: center;
	gap: var(--default-grid-baseline);
	box-sizing: border-box;
	min-height: 32px;
	padding-block: 0;
	padding-inline: calc(var(--default-grid-baseline) * 3)
		var(--default-grid-baseline);
	border-radius: var(--border-radius-pill, 16px);
	background-color: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}

.catalog-publications__filter-chips .catalog-publications__filter-chip-remove {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 24px;
	min-width: 24px;
	height: 24px;
	min-height: 24px;
	margin: 0;
	padding: 0;
	border: 0;
	border-radius: 50%;
	background-color: transparent;
	color: inherit;
	box-shadow: none;
	cursor: pointer;
}

.catalog-publications__filter-chips .catalog-publications__filter-chip-remove:hover {
	background-color: var(--color-primary-element-light-hover);
}

.catalog-publications__filter-chips
	.catalog-publications__filter-chip-remove:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: 1px;
}

/* The light red of a never-live card (see there for the 8% of the element red). */
:deep(tr.publication-row--never-live > td) {
	background: color-mix(
		in srgb,
		var(--color-element-error) 8%,
		var(--color-main-background)
	);
}

/* An inset shadow, not a border: the table collapses its borders, so a 3px border on one row widens the column's edge for every row and the sticky header no longer covers it. */
:deep(tr.publication-row--never-live > td:first-child) {
	box-shadow: inset 3px 0 0 var(--color-error);
}

:deep(tr.publication-row--never-live > td:first-child:dir(rtl)) {
	box-shadow: inset -3px 0 0 var(--color-error);
}

:deep(tr.publication-row--never-live .cn-table-cell__secondary) {
	color: var(--color-error-text);
	font-weight: 600;
}

/* A card that never goes live, on a light red as its table row is, so it stands apart from a depublished card with the same red accent.
   8% of the element red, not of --color-error, a tint so pale that 8% of it reads as white; 8% keeps the muted fact
   labels at 4.6:1 (AA), where 10% drops them to 4.4:1. A selected card keeps the selection's background. */
.cn-object-card.publication-row--never-live:not(.cn-object-card--selected) {
	background: color-mix(
		in srgb,
		var(--color-element-error) 8%,
		var(--color-main-background)
	);
}

/* A card's facts, as the library's card draws its own: its style is scoped, so it does not reach these. */
.catalog-publications__card-fact {
	display: flex;
	flex-direction: column;
	gap: 2px;
	min-width: 0;
}

.catalog-publications__card-fact-label {
	color: var(--color-text-maxcontrast);
	font-size: 11px;
	font-weight: 500;
	letter-spacing: 0.3px;
	text-transform: uppercase;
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
