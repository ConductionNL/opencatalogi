<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<script setup>
import { translate as t } from '@nextcloud/l10n'
import { useIsAdmin } from '../../composables/useIsAdmin.js'
import { navigationStore, objectStore } from '../../store/store.js'

// Editing a catalog is an admin action, so the control that starts it is
// admin-only — see the `v-if` on the Edit button below.
//
// This lives in <script setup> rather than a `setup()` option because this
// component has BOTH blocks, and Vue forbids a `setup()` option in the
// companion <script> when <script setup> is present. Putting it there compiled
// but produced a component that rendered nothing at all — the e2e caught it as
// `[data-testid="cn-detail-page"]` never appearing, which looks like a routing
// failure rather than a script-block conflict.
const { isAdmin } = useIsAdmin()
</script>

<template>
	<CnDetailPage
		:title="catalog?.title || t('opencatalogi', 'Catalog')"
		:description="catalog?.summary || ''"
		icon="DatabaseEyeOutline"
		:loading="loading"
		:loadingLabel="t('opencatalogi', 'Loading catalog...')"
		:empty="!catalog && !loading"
		:emptyLabel="t('opencatalogi', 'Catalog not found')"
		:error="!!error"
		:errorMessage="error"
		:onRetry="loadCatalog"
		:layout="pageLayout"
		:widgets="widgetDefs"
		:sidebar="!!catalog"
		:sidebarOpen="sidebarOpen"
		objectType="catalog"
		:objectId="catalogId"
		:sidebarProps="{
			register: String(catalog?.['@self']?.register || ''),
			schema: String(catalog?.['@self']?.schema || ''),
		}">
		<!-- Header actions -->
		<template #actions>
			<NcButton @click="goBack">
				<template #icon>
					<ArrowLeft :size="20" />
				</template>
				{{ t('opencatalogi', 'Back') }}
			</NcButton>
			<NcButton v-if="isAdmin" variant="primary" @click="editCatalog">
				<template #icon>
					<Pencil :size="20" />
				</template>
				{{ t('opencatalogi', 'Edit') }}
			</NcButton>
			<NcButton @click="openPublications">
				<template #icon>
					<OpenInApp :size="20" />
				</template>
				{{ t('opencatalogi', 'View Publications') }}
			</NcButton>
		</template>

		<!-- Metadata widget -->
		<template #widget-metadata>
			<CnDetailGrid :items="metadataItems" layout="horizontal" />
		</template>

		<!-- Description widget -->
		<template #widget-description>
			<div class="description-content">
				<p v-if="catalog?.description">
					{{ catalog.description }}
				</p>
				<p v-else class="empty-text">
					{{ t('opencatalogi', 'No description provided') }}
				</p>
			</div>
		</template>

		<!-- Configuration widget -->
		<template #widget-configuration>
			<CnDetailGrid :items="configItems" layout="horizontal" />
		</template>

		<!-- Feed consumers widget (administrators only, see widgetDefs) -->
		<template #widget-feed-consumers>
			<FeedConsumersPanel
				v-if="isAdmin && catalogSlug"
				:catalogSlug="catalogSlug" />
		</template>

		<!-- Raw data widget -->
		<template #widget-raw-data>
			<CnJsonViewer
				:value="JSON.stringify(catalog, null, 2)"
				language="json"
				:readOnly="true"
				height="300px" />
		</template>
	</CnDetailPage>
</template>

<script>
import { CnDetailGrid, CnDetailPage, CnJsonViewer } from '@conduction/nextcloud-vue'
import { NcButton } from '@nextcloud/vue'
import { defineAsyncComponent } from 'vue'
import ArrowLeft from 'vue-material-design-icons/ArrowLeft.vue'
import OpenInApp from 'vue-material-design-icons/OpenInApp.vue'
import Pencil from 'vue-material-design-icons/Pencil.vue'
import {
	catalogCountRows,
	catalogFeatureRows,
	catalogMetadataItems,
} from '../../services/catalogMetadata.js'

// Administrators alone see the Feed consumers section, so its code is loaded
// only when it renders.
const FeedConsumersPanel = defineAsyncComponent(
	() => import('../../components/catalogi/FeedConsumersPanel.vue'),
)

const DETAIL_LAYOUT = [
	{ id: 1, widgetId: 'metadata', gridX: 0, gridY: 0, gridWidth: 6, gridHeight: 4 },
	{
		id: 2,
		widgetId: 'configuration',
		gridX: 6,
		gridY: 0,
		gridWidth: 6,
		gridHeight: 4,
	},
	{
		id: 3,
		widgetId: 'description',
		gridX: 0,
		gridY: 4,
		gridWidth: 12,
		gridHeight: 2,
	},
	{
		id: 4,
		widgetId: 'raw-data',
		gridX: 0,
		gridY: 6,
		gridWidth: 12,
		gridHeight: 4,
	},
	{
		id: 5,
		widgetId: 'feed-consumers',
		gridX: 0,
		gridY: 10,
		gridWidth: 12,
		gridHeight: 5,
	},
]

/**
 * CatalogDetailPage — route view for a single catalog, resolved by route id.
 *
 * @spec openspec/specs/catalogs/spec.md
 */
export default {
	name: 'CatalogDetailPage',
	components: {
		FeedConsumersPanel,
		CnDetailPage,
		CnDetailGrid,
		CnJsonViewer,
		NcButton,
		ArrowLeft,
		Pencil,
		OpenInApp,
	},

	data() {
		return {
			loading: false,
			error: null,
			sidebarOpen: true,
			detailLayout: [...DETAIL_LAYOUT],
		}
	},

	computed: {
		/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-3 */
		catalogId() {
			return this.$route.params.id
		},

		/**
		 * Prefer the id-keyed cache populated by `fetchObject` (route-driven
		 * loads never set active, so `getActiveObject` returns null on a
		 * fresh detail load), fall back to the active-object slot for
		 * flows that set active before navigating (edit modal → detail).
		 *
		 * @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-3
		 */
		catalog() {
			return (
				objectStore.getObject('catalog', this.catalogId)
				|| objectStore.getActiveObject('catalog')
			)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-3 */
		metadataItems() {
			return catalogMetadataItems(this.catalog)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-3 */
		configItems() {
			if (!this.catalog) return []
			return [
				...catalogCountRows(this.catalog),
				...catalogFeatureRows(this.catalog),
			]
		},

		/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-3 */
		widgetDefs() {
			const defs = [
				['metadata', t('opencatalogi', 'Metadata')],
				['configuration', t('opencatalogi', 'Configuration')],
				['description', t('opencatalogi', 'Description')],
				['raw-data', t('opencatalogi', 'Data')],
			]
			// Read from the composable, not `this.isAdmin`: a production build
			// inlines the <script setup> template, so its bindings never reach
			// `this` here and the widget stayed hidden from every administrator.
			if (useIsAdmin().isAdmin.value) {
				defs.push(['feed-consumers', t('opencatalogi', 'Feed consumers')])
			}
			return defs.map(([id, title]) => ({ id, title, type: 'custom' }))
		},

		/**
		 * The layout cells of the widgets this viewer gets: no empty cell for a
		 * widget an administrator alone sees.
		 *
		 * @return {Array<object>}
		 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-account-based-access-keeps-working-and-is-visible-req-fcc-004
		 */
		pageLayout() {
			const ids = this.widgetDefs.map((def) => def.id)
			return this.detailLayout.filter((cell) => ids.includes(cell.widgetId))
		},

		/**
		 * The catalogue's slug, which the Feed consumers endpoints are addressed by.
		 *
		 * @return {string}
		 * @spec openspec/changes/integration-feed-consumer-credentials/specs/ooapi-catalog-publication/spec.md#requirement-an-administrator-issues-a-key-to-a-consumer-for-one-catalogue-req-fcc-001
		 */
		catalogSlug() {
			return String(this.catalog?.slug || this.catalog?.['@self']?.slug || '')
		},
	},

	watch: {
		catalogId: {
			immediate: true,
			/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-3 */
			handler() {
				if (this.catalogId) {
					this.loadCatalog()
				}
			},
		},
	},

	methods: {
		/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-3 */
		async loadCatalog() {
			this.loading = true
			this.error = null
			try {
				await objectStore.fetchObject('catalog', this.catalogId)
			} catch (err) {
				this.error = err.message
			} finally {
				this.loading = false
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-3 */
		goBack() {
			this.$router.push({ name: 'Catalogs' })
		},

		/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-3 */
		editCatalog() {
			objectStore.setActiveObject('catalog', this.catalog)
			navigationStore.setModal('catalog')
		},

		/** @spec openspec/changes/retrofit-2026-05-26-catalog-management/tasks.md#task-3 */
		openPublications() {
			if (this.catalog?.slug) {
				this.$router.push({
					name: 'Publications',
					params: { catalogSlug: this.catalog.slug },
				})
			}
		},
	},
}
</script>

<style scoped>
.description-content {
	padding: 12px 16px;
	line-height: 1.6;
}

.empty-text {
	color: var(--color-text-maxcontrast);
	font-style: italic;
	padding: 12px 16px;
}
</style>
