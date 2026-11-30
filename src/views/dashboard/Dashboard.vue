<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<div>
		<CnDashboardPage
			:title="t('opencatalogi', 'Dashboard')"
			:widgets="widgetDefs"
			:layout="dashboardLayout"
			:loading="false"
			:emptyLabel="t('opencatalogi', 'No widgets configured')"
			:unavailableLabel="t('opencatalogi', 'Widget not available')"
			:refreshing="globalLoading"
			@layoutChange="onLayoutChange"
			@refresh="loadDashboardData">
			<!-- Header actions. Refresh is NOT repeated here: CnActionsMenu
			     already carries it, and `@refresh` above routes that one item
			     to loadDashboardData. -->
			<template #actions>
				<NcButton variant="primary" @click="createPublication">
					<template #icon>
						<Plus :size="20" />
					</template>
					{{ t('opencatalogi', 'New Publication') }}
				</NcButton>
			</template>

			<!-- Publications by Category donut chart -->
			<template #widget-publications-by-category>
				<CnChartWidget
					v-if="publicationsByCategoryData.series.length > 0"
					type="donut"
					:series="publicationsByCategoryData.series"
					:labels="publicationsByCategoryData.labels"
					:height="360"
					:options="{
						colors: categoricalChartColors,
						legend: {
							position: 'bottom',
							fontSize: '13px',
							itemMargin: { horizontal: 8, vertical: 4 },
						},
						plotOptions: {
							pie: {
								donut: {
									size: '65%',
									labels: {
										show: true,
										total: {
											show: true,
											label: t('opencatalogi', 'Total'),
											fontSize: '14px',
											fontWeight: 600,
										},
										value: { fontSize: '28px', fontWeight: 700 },
									},
								},
							},
						},
						dataLabels: { enabled: false },
						tooltip: {
							y: {
								formatter: (val) =>
									val + ' ' + t('opencatalogi', 'publications'),
							},
						},
					}" />
				<div v-else-if="!loaded.categories" class="widget-empty">
					<NcLoadingIcon :size="32" />
				</div>
				<div v-else class="widget-empty">
					<DatabaseEyeOutline :size="40" class="widget-empty-icon" />
					<p>{{ t('opencatalogi', 'No publications found') }}</p>
				</div>
			</template>

			<!-- Publications count widget -->
			<template #widget-count-publications>
				<CnStatsBlock
					:title="t('opencatalogi', 'Publications')"
					:count="kpis.publicationCount"
					:loading="!countsReady"
					:countLabel="t('opencatalogi', 'publications')"
					:breakdown="publicationBreakdown"
					:icon="DatabaseEyeOutline"
					variant="primary"
					horizontal
					:clickable="true"
					@click="navigateToPublications()" />
			</template>

			<!-- Concept Publications count widget -->
			<template #widget-count-concept-publications>
				<CnStatsBlock
					:title="t('opencatalogi', 'Concept Publications')"
					:count="kpis.conceptPublicationCount"
					:loading="!countsReady"
					:countLabel="t('opencatalogi', 'concept')"
					:icon="FileDocumentEditOutline"
					variant="warning"
					horizontal
					:clickable="true"
					@click="navigateToPublications()" />
			</template>

			<!-- Scheduled Publications count widget -->
			<template #widget-count-scheduled-publications>
				<CnStatsBlock
					:title="t('opencatalogi', 'Scheduled')"
					:count="kpis.scheduledPublicationCount"
					:loading="!countsReady"
					:countLabel="t('opencatalogi', 'scheduled')"
					:icon="CalendarClock"
					variant="primary"
					horizontal
					:clickable="true"
					@click="navigateToPublications()" />
			</template>

			<!-- Published Publications count widget -->
			<template #widget-count-published-publications>
				<CnStatsBlock
					:title="t('opencatalogi', 'Published')"
					:count="kpis.publishedPublicationCount"
					:loading="!countsReady"
					:countLabel="t('opencatalogi', 'published')"
					:icon="FileDocumentCheckOutline"
					variant="success"
					horizontal
					:clickable="true"
					@click="navigateToPublications()" />
			</template>

			<!-- Depublished Publications count widget -->
			<template #widget-count-depublished-publications>
				<CnStatsBlock
					:title="t('opencatalogi', 'Depublished')"
					:count="kpis.depublishedPublicationCount"
					:loading="!countsReady"
					:countLabel="t('opencatalogi', 'depublished')"
					:icon="AlertOutline"
					variant="error"
					horizontal
					:clickable="true"
					@click="navigateToPublications()" />
			</template>

			<!-- Catalogues count widget -->
			<template #widget-count-catalogs>
				<CnStatsBlock
					:title="t('opencatalogi', 'Catalogs')"
					:count="kpis.catalogCount"
					:loading="!loaded.catalogs"
					:countLabel="t('opencatalogi', 'catalogs')"
					:icon="Bookshelf"
					variant="default"
					horizontal />
			</template>

			<!-- Attachments count widget -->
			<template #widget-count-attachments>
				<CnStatsBlock
					:title="t('opencatalogi', 'Attachments')"
					:count="kpis.attachmentCount"
					:loading="!loaded.publications"
					:countLabel="t('opencatalogi', 'attachments')"
					:icon="Paperclip"
					variant="default"
					horizontal />
			</template>

			<!-- Concept Attachments count widget -->
			<!-- TODO: Re-add concept attachments widget once a scalable fetch strategy is in place.
			     Fetching files per-publication does not scale for large catalogs.
			     Do NOT remove this code.
			<template #widget-count-concept-attachments>
				<CnStatsBlock
					:title="t('opencatalogi', 'Concept Attachments')"
					:count="kpis.conceptAttachmentCount"
					:count-label="t('opencatalogi', 'concept')"
					:icon="PaperclipOff"
					:variant="kpis.conceptAttachmentCount > 0 ? 'warning' : 'default'"
					horizontal />
			</template>
			-->

			<!-- Activity graph widget (audit trail actions over time) -->
			<template #widget-activity>
				<CnChartWidget
					v-if="activityChartData.series.length > 0"
					type="area"
					:series="activityChartData.series"
					:categories="activityChartData.labels"
					:height="280"
					:options="areaChartOptions()" />
				<div v-else-if="!loaded.activity" class="widget-empty">
					<NcLoadingIcon :size="32" />
				</div>
				<div v-else class="widget-empty">
					<ChartAreaspline :size="40" class="widget-empty-icon" />
					<p>{{ t('opencatalogi', 'No activity recorded yet') }}</p>
				</div>
			</template>

			<!--
				Publication usage widget: daily publication views and file
				downloads from the privacy-safe usage counters (UsageCounterService,
				GET /api/stats/series). Requests, not unique visitors. It never reads
				the OpenRegister audit trail, whose "read" rows are every API object
				read, officers and admins included. Page views on a Portaliq-served
				portal are measured by Portaliq's traffic analytics, not here.
			-->
			<template #widget-usage>
				<CnChartWidget
					v-if="usageChartData.labels.length > 0"
					type="area"
					:series="usageChartData.series"
					:categories="usageChartData.labels"
					:height="240"
					:options="areaChartOptions(usageChartColors)" />
				<div v-else-if="!loaded.usage" class="widget-empty">
					<NcLoadingIcon :size="32" />
				</div>
				<div v-else class="widget-empty">
					<ChartAreaspline :size="40" class="widget-empty-icon" />
					<p>{{ t('opencatalogi', 'No usage data yet') }}</p>
				</div>
				<p class="usage-note">
					{{
						t(
							'opencatalogi',
							'Daily views and downloads of publications. Counts are requests, not unique visitors.',
						)
					}}
					{{ usageCountingStartNote }}
				</p>
			</template>

			<!-- Popular Search Terms widget -->
			<template #widget-popular-searches>
				<div class="search-terms-content">
					<div v-if="!loaded.searches" class="widget-empty">
						<NcLoadingIcon :size="32" />
					</div>
					<div v-else-if="popularSearchTerms.length === 0" class="widget-empty">
						{{ t('opencatalogi', 'No search data yet') }}
					</div>
					<div v-else class="search-terms-list">
						<div
							v-for="(term, index) in popularSearchTerms"
							:key="term.term || index"
							class="search-term-item">
							<span class="search-term-rank">{{ index + 1 }}</span>
							<span class="search-term-text">{{ term.term }}</span>
							<span class="search-term-count">{{ term.count }}</span>
						</div>
					</div>
				</div>
			</template>

			<!-- Concept Publications widget -->
			<template #widget-concept-publications-title-icon>
				<FileDocumentEditOutline :size="20" />
			</template>
			<template
				v-for="list in statusPublicationLists"
				:key="list.id"
				#[`widget-${list.id}`]>
				<div class="concept-widget-content" tabindex="0">
					<div v-if="!loaded.publications" class="widget-empty">
						<NcLoadingIcon :size="32" />
					</div>
					<div
						v-else-if="list.publications.length === 0"
						class="widget-empty">
						{{ list.emptyText }}
					</div>
					<div v-else class="concept-list">
						<div
							v-for="publication in list.publications"
							:key="publication.id"
							class="concept-item concept-item-clickable"
							role="button"
							tabindex="0"
							@click="openPublication(publication)"
							@keydown.enter="openPublication(publication)"
							@keydown.space.prevent="openPublication(publication)">
							<div class="concept-item-content">
								<span class="concept-item-title">{{
									publication.title
									|| publication.name
									|| publication.titel
									|| publication.naam
									|| publication.id
								}}</span>
								<span class="concept-item-schema">{{
									resolveSchemaName(publication)
								}}</span>
							</div>
							<span :class="list.statusClass">{{ list.statusLabel }}</span>
						</div>
					</div>
				</div>
			</template>

			<!-- Concept Attachments widget -->
			<!-- TODO: Re-add concept attachments widget once a scalable fetch strategy is in place.
			     Fetching files per-publication does not scale for large catalogs.
			     Do NOT remove this code.
			<template #widget-concept-attachments>
				<div class="concept-widget-content" tabindex="0">
					<div v-if="conceptAttachments.length === 0" class="widget-empty">
						{{ t('opencatalogi', 'No concept attachments') }}
					</div>
					<div v-else class="concept-list">
						<div
							v-for="attachment in conceptAttachments"
							:key="attachment.id"
							class="concept-item">
							<Paperclip :size="20" class="concept-item-icon" />
							<div class="concept-item-content">
								<span class="concept-item-title">{{ attachment.title }}</span>
								<span v-if="attachment.summary" class="concept-item-summary">{{ attachment.summary }}</span>
							</div>
							<span class="concept-item-status">{{ t('opencatalogi', 'Concept') }}</span>
						</div>
					</div>
				</div>
			</template>
			-->

			<!-- Scheduled Publications widget -->
			<template #widget-scheduled-publications-title-icon>
				<CalendarClock :size="20" />
			</template>

			<!-- Published Publications widget -->
			<template #widget-published-publications-title-icon>
				<FileDocumentCheckOutline :size="20" />
			</template>

			<!-- Depublished Publications widget -->
			<template #widget-depublished-publications-title-icon>
				<AlertOutline :size="20" />
			</template>

			<!-- Empty state -->
			<template #empty>
				<div class="welcome-message">
					<p>
						{{
							t(
								'opencatalogi',
								'Welcome to OpenCatalogi! Your dashboard will show an overview of your catalogs, publications, and attachments.',
							)
						}}
					</p>
				</div>
			</template>
		</CnDashboardPage>

		<!-- Error display -->
		<div v-if="error" class="dashboard-error">
			<p>{{ error }}</p>
			<NcButton @click="loadDashboardData">
				{{ t('opencatalogi', 'Retry') }}
			</NcButton>
		</div>
	</div>
</template>

<script>
// The `import/named` disable that used to sit here is gone: the flat config
// does not register that rule, so the comment was itself an error. Its note is
// worth keeping though — CnChartWidget exists in the local nc-vue source and
// ships in a later npm release.
import {
	buildHeaders,
	CnChartWidget,
	CnDashboardPage,
	CnStatsBlock,
} from '@conduction/nextcloud-vue'
// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
// import Paperclip from 'vue-material-design-icons/Paperclip.vue'
// import PaperclipOff from 'vue-material-design-icons/PaperclipOff.vue'
import { loadState } from '@nextcloud/initial-state'
import { NcButton, NcLoadingIcon } from '@nextcloud/vue'
import AlertOutline from 'vue-material-design-icons/AlertOutline.vue'
import Bookshelf from 'vue-material-design-icons/Bookshelf.vue'
import CalendarClock from 'vue-material-design-icons/CalendarClock.vue'
import ChartAreaspline from 'vue-material-design-icons/ChartAreaspline.vue'
import DatabaseEyeOutline from 'vue-material-design-icons/DatabaseEyeOutline.vue'
import FileDocumentCheckOutline from 'vue-material-design-icons/FileDocumentCheckOutline.vue'
import FileDocumentEditOutline from 'vue-material-design-icons/FileDocumentEditOutline.vue'
import Paperclip from 'vue-material-design-icons/Paperclip.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import {
	useAccentChartColor,
	useCategoricalChartColors,
} from '../../composables/useChartColors.js'
import {
	hasInvalidWindow,
	isConcept,
	isDepublished,
	isPublished,
	isScheduled,
} from '../../services/publicationStatus.js'
import { catalogPairs, fetchPairCounts, fetchPublicationStatusCounts } from '../../services/publicationStatusCounts.js'
import { countingStartNote, fetchInstanceSeries } from '../../services/usageStats.js'
import { navigationStore, objectStore } from '../../store/store.js'

// Register/schema ids for the `publication` schema, surfaced as initial state by
// UiController::MANIFEST_CONFIG_KEYS (same zero-network resolution AddDirectoryModal.vue
// uses for `default_directory_url`). Needed to address OR's generic ad-hoc aggregation
// endpoint, which is scoped per (register, schema) and does not know app-specific slugs.
const PUBLICATION_REGISTER = loadState('opencatalogi', 'publication_register', '')
const PUBLICATION_SCHEMA = loadState('opencatalogi', 'publication_schema', '')

/**
 * Default dashboard layout:
 * - KPI grid (left half, rows 0-5): totals, then the four statuses 2×2
 * - Publications by category donut (right half, rows 0-5)
 * - Activity chart (full width, rows 6-10)
 * - Usage and popular searches (rows 11-15)
 * - Four publication lists (each 3 cols, rows 16-20)
 */
const DEFAULT_LAYOUT = [
	{
		id: 1,
		widgetId: 'count-publications',
		gridX: 0,
		gridY: 0,
		gridWidth: 2,
		gridHeight: 2,
		showTitle: false,
	},
	{
		id: 13,
		widgetId: 'count-catalogs',
		gridX: 2,
		gridY: 0,
		gridWidth: 2,
		gridHeight: 2,
		showTitle: false,
	},
	{
		id: 14,
		widgetId: 'count-attachments',
		gridX: 4,
		gridY: 0,
		gridWidth: 2,
		gridHeight: 2,
		showTitle: false,
	},
	{
		id: 2,
		widgetId: 'count-concept-publications',
		gridX: 0,
		gridY: 2,
		gridWidth: 3,
		gridHeight: 2,
		showTitle: false,
	},
	{
		id: 15,
		widgetId: 'count-scheduled-publications',
		gridX: 3,
		gridY: 2,
		gridWidth: 3,
		gridHeight: 2,
		showTitle: false,
	},
	{
		id: 3,
		widgetId: 'count-published-publications',
		gridX: 0,
		gridY: 4,
		gridWidth: 3,
		gridHeight: 2,
		showTitle: false,
	},
	{
		id: 9,
		widgetId: 'count-depublished-publications',
		gridX: 3,
		gridY: 4,
		gridWidth: 3,
		gridHeight: 2,
		showTitle: false,
	},
	// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
	// { id: x, widgetId: 'count-concept-attachments', ... },
	{
		id: 4,
		widgetId: 'publications-by-category',
		gridX: 6,
		gridY: 0,
		gridWidth: 6,
		gridHeight: 6,
	},
	{
		id: 5,
		widgetId: 'activity',
		gridX: 0,
		gridY: 6,
		gridWidth: 12,
		gridHeight: 5,
	},
	{
		id: 11,
		widgetId: 'usage',
		gridX: 0,
		gridY: 11,
		gridWidth: 8,
		gridHeight: 5,
	},
	{
		id: 12,
		widgetId: 'popular-searches',
		gridX: 8,
		gridY: 11,
		gridWidth: 4,
		gridHeight: 5,
	},
	{
		id: 6,
		widgetId: 'concept-publications',
		gridX: 0,
		gridY: 16,
		gridWidth: 3,
		gridHeight: 5,
	},
	{
		id: 16,
		widgetId: 'scheduled-publications',
		gridX: 3,
		gridY: 16,
		gridWidth: 3,
		gridHeight: 5,
	},
	{
		id: 8,
		widgetId: 'published-publications',
		gridX: 6,
		gridY: 16,
		gridWidth: 3,
		gridHeight: 5,
	},
	{
		id: 10,
		widgetId: 'depublished-publications',
		gridX: 9,
		gridY: 16,
		gridWidth: 3,
		gridHeight: 5,
	},
	// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
	// { id: 7, widgetId: 'concept-attachments', ... },
]

/**
 * The category name of an embedded schema: its title or name.
 *
 * @param {object} schema - The embedded schema
 * @return {string} The name
 */
function embeddedSchemaName(schema) {
	return schema.title || schema.name || t('opencatalogi', 'Unknown')
}

/**
 * The category name of a schema id: the listed schema's title or name, else
 * the id as text.
 *
 * @param {string|number} schemaRef - The schema id
 * @return {string} The name
 */
function listedSchemaName(schemaRef) {
	const match = objectStore.availableSchemas.find(
		(s) => Number(s.id) === Number(schemaRef),
	)
	return match?.title || match?.name || String(schemaRef)
}

/**
 * The counted publications per category: each pair's count under the name of
 * its schema, named as the listed publications name it, else as the listed
 * schemas do. Pairs without publications are left out.
 *
 * @param {Array<{schema: string, count: number}>} pairCounts - The counted pairs
 * @param {Array<object>} publications - The listed publications, for the schema names
 * @return {object} The count per category name
 */
function countedCategories(pairCounts, publications) {
	const names = {}
	for (const pub of publications) {
		const ref = pub['@self']?.schema
		if (typeof ref === 'object' && ref && ref.id !== undefined) {
			names[String(ref.id)] = embeddedSchemaName(ref)
		}
	}
	const counts = {}
	for (const { schema, count } of pairCounts) {
		if (count > 0) {
			const name = names[String(schema)] || listedSchemaName(schema)
			counts[name] = (counts[name] || 0) + count
		}
	}
	return counts
}

/**
 * The category a publication is counted under: the name of its schema.
 *
 * @param {object} pub - The publication
 * @return {string} The category name
 */
function publicationCategory(pub) {
	const schemaRef = pub['@self']?.schema
	if (typeof schemaRef === 'object' && schemaRef) {
		return embeddedSchemaName(schemaRef)
	}
	if (schemaRef) {
		return listedSchemaName(schemaRef)
	}
	return t('opencatalogi', 'Unknown')
}

/**
 * One custom dashboard widget.
 *
 * @param {string} id - The widget id
 * @param {string} title - The translated title
 * @return {{id: string, title: string, type: string}} The definition
 */
function customWidget(id, title) {
	return { id, title, type: 'custom' }
}

/**
 * How many attachments the publications carry, read from each one's
 * `@self.files`: a count, or the list of its files. Counts what the
 * publications list holds, so no request per publication is made.
 *
 * @param {Array<object>} publications The publications
 * @return {number} The number of attachments
 * @spec openspec/changes/archive/2026-11-24-capability-rows-get-requirements/specs/retrofit-2026-05-26-dashboard-widgets/spec.md#requirement-the-dashboard-counts-catalogues-publications-and-attachments-req-crr-005
 */
export function attachmentCount(publications) {
	return publications.reduce((total, publication) => {
		const files = publication?.['@self']?.files
		if (Array.isArray(files)) {
			return total + files.length
		}
		const count = Number(files)
		return total + (Number.isFinite(count) && count > 0 ? count : 0)
	}, 0)
}

/**
 * A publication list widget whose title icon shows the status colour.
 *
 * @param {string} id - The widget id
 * @param {{title: string, color: string}} look - The translated title and the icon colour
 * @return {object} The definition
 */
function statusListWidget(id, { title, color }) {
	return {
		...customWidget(id, title),
		titleIconPosition: 'left',
		titleIconColor: color,
	}
}

/**
 * The publication count widgets.
 *
 * @return {Array<object>} The definitions
 */
function countWidgetDefs() {
	return [
		customWidget('count-publications', t('opencatalogi', 'Publications')),
		customWidget(
			'count-concept-publications',
			t('opencatalogi', 'Concept Publications'),
		),
		customWidget(
			'count-scheduled-publications',
			t('opencatalogi', 'Scheduled Publications'),
		),
		customWidget(
			'count-published-publications',
			t('opencatalogi', 'Published Publications'),
		),
		customWidget(
			'count-depublished-publications',
			t('opencatalogi', 'Depublished Publications'),
		),
		customWidget('count-catalogs', t('opencatalogi', 'Catalogs')),
		customWidget('count-attachments', t('opencatalogi', 'Attachments')),
		// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
		// { id: 'count-concept-attachments', title: t('opencatalogi', 'Concept Attachments'), type: 'custom' },
	]
}

/**
 * The chart and statistics widgets.
 *
 * @return {Array<object>} The definitions
 */
function chartWidgetDefs() {
	return [
		customWidget(
			'publications-by-category',
			t('opencatalogi', 'Publications by Category'),
		),
		customWidget('activity', t('opencatalogi', 'Activity')),
		customWidget('usage', t('opencatalogi', 'Publication views')),
		customWidget(
			'popular-searches',
			t('opencatalogi', 'Popular Search Terms'),
		),
	]
}

/**
 * The publication list widgets per status.
 *
 * @return {Array<object>} The definitions
 */
function statusListWidgetDefs() {
	return [
		statusListWidget('concept-publications', {
			title: t('opencatalogi', 'Concept Publications'),
			color: 'var(--color-warning)',
		}),
		statusListWidget('scheduled-publications', {
			title: t('opencatalogi', 'Scheduled Publications'),
			color: 'var(--color-primary-element)',
		}),
		statusListWidget('published-publications', {
			title: t('opencatalogi', 'Published Publications'),
			color: 'var(--color-success)',
		}),
		statusListWidget('depublished-publications', {
			title: t('opencatalogi', 'Depublished Publications'),
			color: 'var(--color-error)',
		}),
		// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
		// { id: 'concept-attachments', title: t('opencatalogi', 'Concept Attachments'), type: 'custom' },
	]
}

/**
 * Dashboard — overview view: catalogs, publication totals, activity chart.
 *
 * @spec openspec/specs/dashboard/spec.md
 */
export default {
	name: 'Dashboard',
	components: {
		NcButton,
		NcLoadingIcon,
		CnDashboardPage,
		CnStatsBlock,
		CnChartWidget,
		Plus,
		DatabaseEyeOutline,
		FileDocumentEditOutline,
		CalendarClock,
		FileDocumentCheckOutline,
		AlertOutline,
		ChartAreaspline,
		// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
		// Paperclip,
	},

	data() {
		return {
			// Icon components for CnStatsBlock :icon prop
			DatabaseEyeOutline,
			FileDocumentEditOutline,
			CalendarClock,
			FileDocumentCheckOutline,
			AlertOutline,
			Bookshelf,
			Paperclip,
			// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
			// PaperclipOff,
			globalLoading: false,
			// Which reads have answered at least once. The grid shows at once and
			// each widget shows its own loading state until its read answers, so
			// the page's first content does not wait for its slowest read.
			loaded: {
				catalogs: false,
				publications: false,
				activity: false,
				usage: false,
				searches: false,
				categories: false,
			},

			error: null,
			refreshTimer: null,
			dashboardLayout: [...DEFAULT_LAYOUT],
			activityChartData: { labels: [], series: [] },
			usageChartData: { labels: [], series: [] },
			usageCountingStart: null,
			popularSearchTerms: [],
			publicationTotal: 0,
			// Per-status totals from OR's ad-hoc aggregation; null until they load.
			statusCounts: null,
			categoryCounts: null,
			// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
			// attachmentsList: [],
		}
	},

	computed: {
		/**
		 * Theme-aware donut-chart palette, resolved from NC CSS variables instead
		 * of hardcoded hex literals (ADR-004 / ADR-010 NL Design).
		 *
		 * @spec openspec/changes/nc-css-vars-color-cleanup/tasks.md#task-1
		 */
		categoricalChartColors() {
			return useCategoricalChartColors()
		},

		/**
		 * Theme-aware accent color for single-series charts.
		 *
		 * @spec openspec/changes/nc-css-vars-color-cleanup/tasks.md#task-1
		 */
		accentChartColor() {
			return useAccentChartColor()
		},

		/**
		 * Two theme-aware colours for the usage card: views, then downloads.
		 *
		 * @spec openspec/specs/publication-usage-analytics/spec.md#requirement-dashboard-usage-card-shows-publication-views-and-downloads-ana-009
		 */
		usageChartColors() {
			return useCategoricalChartColors().slice(0, 2)
		},

		/**
		 * Counting-start note under the usage card, so an empty window reads as
		 * "not measured yet" rather than "no reach".
		 *
		 * @spec openspec/specs/publication-usage-analytics/spec.md#requirement-dashboard-usage-card-shows-publication-views-and-downloads-ana-009
		 */
		usageCountingStartNote() {
			return countingStartNote(this.usageCountingStart, t)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		catalogs() {
			return objectStore.getCollection('catalog').results || []
		},

		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		allPublications() {
			return objectStore.getCollection('publication').results || []
		},

		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		conceptPublications() {
			return this.allPublications.filter((p) => isConcept(p))
		},

		/** @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010 */
		scheduledPublications() {
			return this.allPublications.filter((p) => isScheduled(p))
		},

		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		publishedPublications() {
			return this.allPublications.filter((p) => isPublished(p))
		},

		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		depublishedPublications() {
			return this.allPublications.filter((p) => isDepublished(p))
		},

		// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
		// allAttachments() { return this.attachmentsList },
		// conceptAttachments() {
		//   return this.allAttachments.filter((attachment) => attachment.status === 'Concept')
		// },
		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		kpis() {
			return {
				catalogCount: this.catalogs.length,
				publicationCount:
					this.publicationTotal || this.allPublications.length,

				conceptPublicationCount:
					this.statusCounts?.concept ?? this.conceptPublications.length,

				scheduledPublicationCount:
					this.statusCounts?.scheduled ?? this.scheduledPublications.length,

				publishedPublicationCount:
					this.statusCounts?.published ?? this.publishedPublications.length,

				depublishedPublicationCount:
					this.statusCounts?.depublished ?? this.depublishedPublications.length,

				invalidPublicationCount:
					this.statusCounts?.invalid ?? this.allPublications.filter((p) => hasInvalidWindow(p)).length,

				attachmentCount: attachmentCount(this.allPublications),
				// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
				// conceptAttachmentCount: this.conceptAttachments.length,
			}
		},

		/**
		 * The publications in no status tile, because their window closes
		 * before it opens, shown on the total tile so the tiles add up to it.
		 *
		 * @return {object|null} Label → count, or null when there are none.
		 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
		 */
		publicationBreakdown() {
			const invalid = this.kpis.invalidPublicationCount
			return invalid > 0 ? { [t('opencatalogi', 'Never go live')]: invalid } : null
		},

		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		publicationsByCategoryData() {
			const counts = this.categoryCounts
				? countedCategories(this.categoryCounts, this.allPublications)
				: {}
			if (Object.keys(counts).length === 0) {
				for (const pub of this.allPublications) {
					const name = publicationCategory(pub)
					counts[name] = (counts[name] || 0) + 1
				}
			}
			return {
				labels: Object.keys(counts),
				series: Object.values(counts),
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		hasData() {
			return this.catalogs.length > 0 || this.allPublications.length > 0
		},

		/**
		 * Whether the publication counts can be shown: the uncapped counts have
		 * answered, or the publication page they fall back to has.
		 *
		 * @return {boolean}
		 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
		 */
		countsReady() {
			return this.statusCounts !== null || this.loaded.publications
		},

		/**
		 * First catalog slug available in the store, used for Publications route navigation.
		 *
		 * @spec openspec/specs/retrofit-2026-05-26-dashboard-widgets/spec.md#requirement-dashboard-actions-and-layout-req-dash-002
		 */
		firstCatalogSlug() {
			return this.catalogs[0]?.slug || null
		},

		/**
		 * The publication list widgets per status: the publications, the text
		 * without any, and the class and label of their status badge.
		 *
		 * @return {Array<object>} The lists
		 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
		 */
		statusPublicationLists() {
			return [
				{
					id: 'concept-publications',
					publications: this.conceptPublications,
					emptyText: t('opencatalogi', 'No concept publications'),
					statusClass: 'concept-item-status',
					statusLabel: t('opencatalogi', 'Concept'),
				},
				{
					id: 'scheduled-publications',
					publications: this.scheduledPublications,
					emptyText: t('opencatalogi', 'No scheduled publications'),
					statusClass: 'scheduled-item-status',
					statusLabel: t('opencatalogi', 'Scheduled'),
				},
				{
					id: 'published-publications',
					publications: this.publishedPublications,
					emptyText: t('opencatalogi', 'No published publications'),
					statusClass: 'published-item-status',
					statusLabel: t('opencatalogi', 'Published'),
				},
				{
					id: 'depublished-publications',
					publications: this.depublishedPublications,
					emptyText: t('opencatalogi', 'No depublished publications'),
					statusClass: 'depublished-item-status',
					statusLabel: t('opencatalogi', 'Depublished'),
				},
			]
		},

		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		widgetDefs() {
			return [
				...countWidgetDefs(),
				...chartWidgetDefs(),
				...statusListWidgetDefs(),
			]
		},
	},

	/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
	async mounted() {
		await this.loadDashboardData()
		this.refreshTimer = setInterval(
			() => {
				this.loadDashboardData()
			},
			5 * 60 * 1000,
		)
	},

	/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
	beforeUnmount() {
		if (this.refreshTimer) {
			clearInterval(this.refreshTimer)
			this.refreshTimer = null
		}
	},

	methods: {
		areaChartOptions,

		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		async loadDashboardData() {
			this.globalLoading = true
			this.error = null

			try {
				const settle = (read, key) => Promise.resolve(read).finally(() => {
					this.loaded[key] = true
				})
				await Promise.allSettled([
					settle(objectStore.fetchCollection('catalog'), 'catalogs'),
					this.fetchPublicationAggregations(),
					settle(this.fetchAllPublications(), 'publications'),
					settle(this.fetchActivityChart(), 'activity'),
					settle(this.fetchUsageChart(), 'usage'),
					settle(this.fetchPopularSearchTerms(), 'searches'),
				])
				await settle(this.fetchCategoryCounts(), 'categories')
			} catch (err) {
				this.error =
					err.message || t('opencatalogi', 'Failed to load dashboard data')
				console.error('Dashboard fetch error:', err)
			} finally {
				this.globalLoading = false
			}
		},

		/**
		 * Source the publication KPI counts from OR's generic ad-hoc aggregation
		 * endpoint (`GET /api/objects/aggregations/{register}/{schema}/value`)
		 * instead of the `_limit=1000`-capped `fetchAllPublications()` response
		 * (DSH-010 / DSH-OR-001). The endpoint needs no schema-level
		 * `x-openregister-aggregations` declaration and has no row cap.
		 *
		 * The concept / scheduled / published / depublished states are derived
		 * from `publicationDate` / `depublicationDate` against "now", not stored,
		 * so they are counted with date filters — see
		 * `services/publicationStatusCounts.js`. When the register or schema is
		 * not configured or a count fails, the KPIs keep the list-derived counts.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
		 * @spec openspec/changes/dashboard-consume-or-aggregations/tasks.md
		 */
		async fetchPublicationAggregations() {
			const counts = await fetchPublicationStatusCounts({
				register: PUBLICATION_REGISTER,
				schema: PUBLICATION_SCHEMA,
				prefix: window.location.pathname.includes('/index.php')
					? '/index.php'
					: '',
				headers: buildHeaders(),
			})
			if (counts === null) {
				console.warn('Failed to load publication count aggregations')
				return
			}
			this.statusCounts = counts
			this.publicationTotal = counts.total
		},

		/**
		 * Count the publications of each catalogue pair with OpenRegister's uncapped
		 * count, so the category chart is not cut off at the 1,000 publications the
		 * list page holds. When no count can be read the chart counts that page.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
		 */
		async fetchCategoryCounts() {
			this.categoryCounts = await fetchPairCounts({
				pairs: catalogPairs(this.catalogs, objectStore.availableRegisters),
				prefix: window.location.pathname.includes('/index.php')
					? '/index.php'
					: '',
				headers: buildHeaders(),
			})
		},

		/**
		 * Fetch a bounded page of publication objects to power the per-status
		 * side-panel lists and the category chart. The KPI
		 * counts are sourced separately by `fetchPublicationAggregations()`; this
		 * page only stands in for them when that aggregation is unavailable.
		 *
		 * @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1
		 */
		async fetchAllPublications() {
			try {
				const prefix = window.location.pathname.includes('/index.php')
					? '/index.php'
					: ''
				const response = await fetch(
					`${prefix}/apps/opencatalogi/api/publications?_page=1&_limit=1000&_extend=@self.schema,@self.register`,
					{ method: 'GET', headers: buildHeaders() },
				)
				if (response.ok) {
					const data = await response.json()
					// Fall back to the (possibly truncated) page total only when the
					// aggregation call above didn't resolve (e.g. register/schema not
					// yet configured on a fresh install).
					if (!this.publicationTotal) {
						this.publicationTotal = data.total || 0
					}
					objectStore.setCollection('publication', data.results || [])
				}
			} catch (err) {
				console.warn('Failed to load publications:', err)
			}
		},

		// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
		// fetchConceptAttachments fetches files for every publication and filters by status === 'Concept'.
		// Disabled because it issues one HTTP request per publication and does not scale.
		// async fetchConceptAttachments() {
		//   const publications = objectStore.getCollection('publication').results || []
		//   const withFiles = publications.filter((p) => { const c = p['@self']?.files; return c === undefined || c === null || c > 0 })
		//   if (withFiles.length === 0) return
		//   const prefix = window.location.pathname.includes('/index.php') ? '/index.php' : ''
		//   const results = await Promise.allSettled(withFiles.map(async (pub) => {
		//     const register = pub['@self']?.register; const schema = pub['@self']?.schema; const id = pub.id || pub['@self']?.id
		//     if (!register || !schema || !id) return []
		//     const registerId = typeof register === 'object' ? register?.id || register?.uuid : register
		//     const schemaId = typeof schema === 'object' ? schema?.id || schema?.uuid : schema
		//     const response = await fetch(`${prefix}/apps/openregister/api/objects/${registerId}/${schemaId}/${id}/files`, { headers: buildHeaders() })
		//     if (!response.ok) return []
		//     const data = await response.json(); return data.results || []
		//   }))
		//   this.attachmentsList = results.filter((r) => r.status === 'fulfilled').flatMap((r) => r.value)
		// },

		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		async fetchActivityChart() {
			try {
				const prefix = window.location.pathname.includes('/index.php')
					? '/index.php'
					: ''
				const response = await fetch(
					`${prefix}/apps/openregister/api/dashboard/charts/audit-trail-actions`,
					{ method: 'GET', headers: buildHeaders() },
				)
				if (response.ok) {
					const data = await response.json()
					this.activityChartData = {
						labels: data.labels || [],
						series: (data.series || []).map((s) => ({
							...s,
							name: t('opencatalogi', s.name),
						})),
					}
				}
			} catch (err) {
				console.warn('Failed to load activity chart:', err)
			}
		},

		/**
		 * Fetch the instance-wide daily usage series for the "Publication views" card.
		 *
		 * Reads the privacy-safe usage counters through GET /api/stats/series:
		 * publication views and file downloads per day over the last 30 days.
		 * These are request counts, not unique visitors. The card deliberately
		 * does NOT read the OpenRegister audit trail (see fetchActivityChart),
		 * whose "read" rows count every API object read by officers and admins
		 * and no anonymous visitor at all, so they must never be shown as reach.
		 * Page views on a Portaliq-served portal are measured by Portaliq's
		 * traffic analytics, not here.
		 *
		 * @spec openspec/specs/publication-usage-analytics/spec.md#requirement-dashboard-usage-card-shows-publication-views-and-downloads-ana-009
		 */
		async fetchUsageChart() {
			try {
				const data = await fetchInstanceSeries()
				const series = Array.isArray(data?.series) ? data.series : []
				this.usageCountingStart = data?.countingStart || null
				this.usageChartData = {
					labels: series.map((d) => d.date),
					series: [
						{
							name: t('opencatalogi', 'Views'),
							data: series.map((d) => Number(d.views) || 0),
						},
						{
							name: t('opencatalogi', 'Downloads'),
							data: series.map((d) => Number(d.downloads) || 0),
						},
					],
				}
			} catch (err) {
				console.warn('Failed to load usage chart:', err)
			}
		},

		/**
		 * Fetch the most popular search terms from OpenRegister search trails.
		 *
		 * @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1
		 */
		async fetchPopularSearchTerms() {
			try {
				const prefix = window.location.pathname.includes('/index.php')
					? '/index.php'
					: ''
				const response = await fetch(
					`${prefix}/apps/openregister/api/search-trails/popular-terms?limit=10`,
					{ method: 'GET', headers: buildHeaders() },
				)
				if (response.ok) {
					const data = await response.json()
					this.popularSearchTerms = (data.results || []).map((item) => ({
						term: item.search_term || item.term || item.query || '-',
						count: item.count || item.total || 0,
					}))
				}
			} catch (err) {
				console.warn('Failed to load popular search terms:', err)
			}
		},

		/**
		 * @param publication
		 * @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1
		 */
		resolveSchemaName(publication) {
			const schemaRef = publication['@self']?.schema
			if (!schemaRef) return ''
			if (typeof schemaRef === 'object') {
				return schemaRef.title || schemaRef.name || ''
			}
			const match = objectStore.availableSchemas.find(
				(s) => Number(s.id) === Number(schemaRef),
			)
			return match?.title || match?.name || ''
		},

		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		createPublication() {
			objectStore.clearActiveObject('publication')
			navigationStore.setModal('viewObject')
		},

		/**
		 * @param publication
		 * @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1
		 */
		openPublication(publication) {
			const catalogSlug = this.catalogSlugById(publication?.catalog)
			const pubId = publication?.id || publication?.['@self']?.id
			if (catalogSlug && pubId) {
				this.$router.push({
					name: 'PublicationDetail',
					params: { catalogSlug, id: String(pubId) },
				})
			} else if (catalogSlug) {
				this.$router.push({ name: 'Publications', params: { catalogSlug } })
			} else {
				this.$router.push({ name: 'Catalogs' })
			}
		},

		/**
		 * Navigate to the Publications index for the first available catalog,
		 * or fall back to the Catalogs list if no catalog slug is known yet.
		 * Status-based filtering is intentionally omitted: publication status is
		 * derived from date fields (publicationDate / depublicationDate), not a
		 * simple status query parameter.
		 *
		 * @spec openspec/specs/retrofit-2026-05-26-dashboard-widgets/spec.md#requirement-dashboard-actions-and-layout-req-dash-002
		 */
		navigateToPublications() {
			if (this.firstCatalogSlug) {
				this.$router.push({
					name: 'Publications',
					params: { catalogSlug: this.firstCatalogSlug },
				})
			} else {
				this.$router.push({ name: 'Catalogs' })
			}
		},

		/**
		 * Resolve a catalog slug from a catalog ID reference on a publication.
		 *
		 * @param {string|number|object|null} catalogRef - catalog field value from a publication
		 * @return {string|null}
		 * @spec openspec/specs/retrofit-2026-05-26-dashboard-widgets/spec.md#requirement-dashboard-actions-and-layout-req-dash-002
		 */
		catalogSlugById(catalogRef) {
			if (!catalogRef) return this.firstCatalogSlug
			const refId =
				typeof catalogRef === 'object'
					? (catalogRef?.id ?? catalogRef?.slug)
					: catalogRef
			const found = this.catalogs.find(
				(c) => String(c.id) === String(refId) || c.slug === String(refId),
			)
			return found?.slug || this.firstCatalogSlug
		},

		/**
		 * @param newLayout
		 * @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1
		 */
		onLayoutChange(newLayout) {
			this.dashboardLayout = newLayout
		},
	},
}

/**
 * The options of the dashboard's smooth gradient area charts, built fresh for
 * each chart; `colors` (when given) sets the series colours.
 *
 * @param {Array<string>} [colors] The series colours.
 * @return {object} The chart options.
 */
function areaChartOptions(colors) {
	return {
		stroke: { curve: 'smooth', width: 2 },
		...(colors && { colors }),
		fill: {
			type: 'gradient',
			gradient: {
				shadeIntensity: 1,
				opacityFrom: 0.4,
				opacityTo: 0.05,
				stops: [0, 90, 100],
			},
		},
		xaxis: {
			labels: { rotate: -30, style: { fontSize: '11px' } },
			axisBorder: { show: false },
			axisTicks: { show: false },
		},
		yaxis: { labels: { style: { fontSize: '11px' } } },
		grid: {
			borderColor: 'var(--color-border, #e0e0e0)',
			strokeDashArray: 4,
		},
		dataLabels: { enabled: false },
		tooltip: { shared: true, intersect: false },
	}
}
</script>

<style scoped>
/* Search terms widget */
.search-terms-content {
	padding: 4px 0;
	height: 100%;
	overflow: auto;
}

.search-terms-list {
	display: flex;
	flex-direction: column;
}

.search-term-item {
	display: flex;
	align-items: center;
	gap: 12px;
	padding: 8px 12px;
	border-bottom: 1px solid var(--color-border-dark, rgba(0, 0, 0, 0.07));
}

.search-term-rank {
	font-weight: 700;
	color: var(--color-text-maxcontrast);
	min-width: 20px;
	text-align: center;
}

.search-term-text {
	flex: 1;
	font-size: 14px;
}

.search-term-count {
	font-weight: 600;
	color: var(--color-primary-element);
	font-size: 13px;
}

/* Concept widgets (publications & attachments) */
.concept-widget-content {
	padding: 4px 0;
	height: 100%;
	overflow: auto;
}

.concept-list {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.concept-item {
	display: flex;
	align-items: center;
	gap: 12px;
	padding: 10px 12px;
}

.concept-item-clickable,
.concept-item-clickable * {
	cursor: pointer;
}

.concept-item-clickable:hover {
	background: var(--color-background-hover);
	border-radius: 6px;
}

.concept-item-icon {
	color: var(--color-text-maxcontrast);
	flex-shrink: 0;
}

.concept-item-content {
	display: flex;
	flex-direction: column;
	flex: 1;
	min-width: 0;
}

.concept-item-title {
	font-size: 14px;
	font-weight: 500;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.concept-item-summary {
	font-size: 12px;
	color: var(--color-text-maxcontrast);
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.concept-item-schema {
	font-size: 11px;
	font-weight: 600;
	/* stylelint-disable-next-line color-no-hex -- var() fallback, see stylelint.config.js */
	color: var(--color-primary-element, #0082c9);
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
	margin-top: 1px;
}

.concept-item-status {
	display: inline-block;
	padding: 2px 8px;
	border-radius: 4px;
	font-size: 11px;
	font-weight: 600;
	background: var(--color-warning-hover, rgba(233, 163, 0, 0.1));
	/* stylelint-disable-next-line color-no-hex -- var() fallback, see stylelint.config.js */
	color: var(--color-warning-text, #7a5700);
	flex-shrink: 0;
}

.scheduled-item-status {
	display: inline-block;
	padding: 2px 8px;
	border-radius: 4px;
	font-size: 11px;
	font-weight: 600;
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	flex-shrink: 0;
}

.published-item-status {
	display: inline-block;
	padding: 2px 8px;
	border-radius: 4px;
	font-size: 11px;
	font-weight: 600;
	background: var(--color-success-hover, rgba(233, 163, 0, 0.1));
	/* stylelint-disable-next-line color-no-hex -- var() fallback, see stylelint.config.js */
	color: var(--color-success-text, #7a5700);
	flex-shrink: 0;
}

.depublished-item-icon {
	color: var(--color-error);
	flex-shrink: 0;
}

.depublished-item-status {
	display: inline-block;
	padding: 2px 8px;
	border-radius: 4px;
	font-size: 11px;
	font-weight: 600;
	background: var(--color-error-hover, rgba(211, 47, 47, 0.1));
	/* stylelint-disable-next-line color-no-hex -- var() fallback, see stylelint.config.js */
	color: var(--color-error-text, #7a1515);
	flex-shrink: 0;
}

/* Empty state */
.widget-empty {
	padding: 24px;
	text-align: center;
	color: var(--color-text-maxcontrast);
	font-size: 14px;
}

.usage-note {
	margin: 4px 12px 8px;
	color: var(--color-text-maxcontrast);
	font-size: 12px;
}

/* Welcome / error */
.welcome-message {
	text-align: center;
	padding: 40px 20px;
	color: var(--color-text-maxcontrast);
	font-size: 15px;
}

.dashboard-error {
	text-align: center;
	padding: 20px;
	color: var(--color-error);
}

.dashboard-error p {
	margin-bottom: 12px;
}
</style>
