<template>
	<div>
		<CnDashboardPage
			:title="t('opencatalogi', 'Dashboard')"
			:widgets="widgetDefs"
			:layout="dashboardLayout"
			:loading="globalLoading && !hasData"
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
					:countLabel="t('opencatalogi', 'depublished')"
					:icon="AlertOutline"
					variant="error"
					horizontal
					:clickable="true"
					@click="navigateToPublications()" />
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
					:options="{
						stroke: { curve: 'smooth', width: 2 },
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
					}" />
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
					:options="{
						stroke: { curve: 'smooth', width: 2 },
						colors: usageChartColors,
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
					}" />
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
					<div v-if="popularSearchTerms.length === 0" class="widget-empty">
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
			<template #widget-concept-publications>
				<div class="concept-widget-content" tabindex="0">
					<div
						v-if="conceptPublications.length === 0"
						class="widget-empty">
						{{ t('opencatalogi', 'No concept publications') }}
					</div>
					<div v-else class="concept-list">
						<div
							v-for="publication in conceptPublications"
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
							<span class="concept-item-status">{{
								t('opencatalogi', 'Concept')
							}}</span>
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
			<template #widget-scheduled-publications>
				<div class="concept-widget-content" tabindex="0">
					<div
						v-if="scheduledPublications.length === 0"
						class="widget-empty">
						{{ t('opencatalogi', 'No scheduled publications') }}
					</div>
					<div v-else class="concept-list">
						<div
							v-for="publication in scheduledPublications"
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
							<span class="scheduled-item-status">{{
								t('opencatalogi', 'Scheduled')
							}}</span>
						</div>
					</div>
				</div>
			</template>

			<!-- Published Publications widget -->
			<template #widget-published-publications-title-icon>
				<FileDocumentCheckOutline :size="20" />
			</template>
			<template #widget-published-publications>
				<div class="concept-widget-content" tabindex="0">
					<div
						v-if="publishedPublications.length === 0"
						class="widget-empty">
						{{ t('opencatalogi', 'No published publications') }}
					</div>
					<div v-else class="concept-list">
						<div
							v-for="publication in publishedPublications"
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
							<span class="published-item-status">{{
								t('opencatalogi', 'Published')
							}}</span>
						</div>
					</div>
				</div>
			</template>

			<!-- Depublished Publications widget -->
			<template #widget-depublished-publications-title-icon>
				<AlertOutline :size="20" />
			</template>
			<template #widget-depublished-publications>
				<div class="concept-widget-content" tabindex="0">
					<div
						v-if="depublishedPublications.length === 0"
						class="widget-empty">
						{{ t('opencatalogi', 'No depublished publications') }}
					</div>
					<div v-else class="concept-list">
						<div
							v-for="publication in depublishedPublications"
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
							<span class="depublished-item-status">{{
								t('opencatalogi', 'Depublished')
							}}</span>
						</div>
					</div>
				</div>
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
import { NcButton } from '@nextcloud/vue'
import AlertOutline from 'vue-material-design-icons/AlertOutline.vue'
import CalendarClock from 'vue-material-design-icons/CalendarClock.vue'
import ChartAreaspline from 'vue-material-design-icons/ChartAreaspline.vue'
import DatabaseEyeOutline from 'vue-material-design-icons/DatabaseEyeOutline.vue'
import FileDocumentCheckOutline from 'vue-material-design-icons/FileDocumentCheckOutline.vue'
import FileDocumentEditOutline from 'vue-material-design-icons/FileDocumentEditOutline.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import {
	useAccentChartColor,
	useCategoricalChartColors,
} from '../../composables/useChartColors.js'
import {
	deriveStatusCounts,
	hasInvalidWindow,
	isConcept,
	isDepublished,
	isPublished,
	isScheduled,
	statusCountFilters,
} from '../../services/publicationStatus.js'
import { countingStartNote, fetchInstanceSeries } from '../../services/usageStats.js'
import { navigationStore, objectStore } from '../../store/store.js'

// Register/schema ids for the `publication` schema, surfaced as initial state by
// UiController::MANIFEST_CONFIG_KEYS (same zero-network resolution AddDirectoryModal.vue
// uses for `default_directory_url`). Needed to address OR's generic ad-hoc aggregation
// endpoint, which is scoped per (register, schema) and does not know app-specific slugs.
const PUBLICATION_REGISTER = loadState('opencatalogi', 'publication_register', '')
const PUBLICATION_SCHEMA = loadState('opencatalogi', 'publication_schema', '')

/** The most pages of upcoming windows read to find the invalid ones. */
const MAX_WINDOW_PAGES = 20

/**
 * The query parameters of a filter map, as `filter[field][operator]=value`.
 *
 * @param {{[field: string]: {[operator: string]: string}}} filters Field → operator → value.
 * @param {URLSearchParams} [params] The parameters to add them to.
 * @return {URLSearchParams} The parameters.
 */
function withFilters(filters, params = new URLSearchParams()) {
	for (const [field, operators] of Object.entries(filters)) {
		for (const [operator, value] of Object.entries(operators)) {
			params.append(`filter[${field}][${operator}]`, value)
		}
	}
	return params
}

/**
 * Read one OpenRegister ad-hoc count.
 *
 * @param {string} url The aggregation URL, query included.
 * @return {Promise<number|null>} The count, or null when it cannot be read.
 */
async function readCount(url) {
	const response = await fetch(url, { method: 'GET', headers: buildHeaders() })
	if (!response.ok) {
		return null
	}
	const data = await response.json()
	return typeof data?.value === 'number' ? data.value : null
}

/**
 * Count the invalid windows among the publications whose two dates both lie ahead. An invalid window compares two fields, which no count filter can, so these publications are read and checked here.
 *
 * @param {string} listUrl The objects list URL, without query.
 * @param {string} nowIso The moment to measure at.
 * @return {Promise<number|null>} The count, or null when a page cannot be read.
 */
async function countInvalidWindows(listUrl, nowIso) {
	const filters = {
		publicationDate: { gt: nowIso },
		depublicationDate: { gt: nowIso },
	}
	let invalid = 0
	for (let page = 1; page <= MAX_WINDOW_PAGES; page++) {
		const params = withFilters(filters)
		params.append('_fields', 'publicationDate,depublicationDate')
		params.append('_limit', '500')
		params.append('_page', String(page))
		const response = await fetch(`${listUrl}?${params}`, {
			method: 'GET',
			headers: buildHeaders(),
		})
		if (!response.ok) {
			return null
		}
		const data = await response.json()
		if (!Array.isArray(data?.results)) {
			return null
		}
		invalid += data.results.filter((p) => hasInvalidWindow(p)).length
		if (!(page < Number(data.pages))) {
			return invalid
		}
	}
	return null
}

/**
 * Say why the status KPIs count the loaded page instead of OpenRegister's counts.
 *
 * @param {object} counts The counts that were read, `null` where one was refused.
 * @param {?object} statusCounts What `deriveStatusCounts` made of them.
 */
function warnStatusCountFallback(counts, statusCounts) {
	const prefix = 'Publication status counts use the loaded page:'
	if (statusCounts === null && counts.total === 0) {
		// eslint-disable-next-line no-console
		console.warn(
			`${prefix} the publication register and schema hold no publications, so the catalogs keep theirs elsewhere`,
		)
	} else if (statusCounts === null) {
		const refused = Object.keys(counts).filter(
			(name) => name !== 'invalid' && counts[name] === null,
		)
		// eslint-disable-next-line no-console
		console.warn(
			refused.length > 0
				? `${prefix} OpenRegister refused the count of ${refused.join(', ')}`
				: `${prefix} the counts contradict each other or do not add up to the total`,
			counts,
		)
	} else if (statusCounts.invalid === null) {
		// eslint-disable-next-line no-console
		console.warn(
			`${prefix} the publications with both dates ahead could not be read, so Scheduled and the invalid windows are counted from the page`,
		)
	}
}

/**
 * Default dashboard layout:
 * - KPI grid (left half, rows 0-5): the total, then the four statuses 2×2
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
		gridWidth: 6,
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
		id: 13,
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
	// TODO: Re-add when the usage and search widgets mean something to a Woo user (#3221). Do NOT remove.
	// Restoring them puts the status lists below back at gridY 16.
	// { id: 11, widgetId: 'usage', gridX: 0, gridY: 11, gridWidth: 8, gridHeight: 5 },
	// { id: 12, widgetId: 'popular-searches', gridX: 8, gridY: 11, gridWidth: 4, gridHeight: 5 },
	{
		id: 6,
		widgetId: 'concept-publications',
		gridX: 0,
		gridY: 11,
		gridWidth: 3,
		gridHeight: 5,
	},
	{
		id: 14,
		widgetId: 'scheduled-publications',
		gridX: 3,
		gridY: 11,
		gridWidth: 3,
		gridHeight: 5,
	},
	{
		id: 8,
		widgetId: 'published-publications',
		gridX: 6,
		gridY: 11,
		gridWidth: 3,
		gridHeight: 5,
	},
	{
		id: 10,
		widgetId: 'depublished-publications',
		gridX: 9,
		gridY: 11,
		gridWidth: 3,
		gridHeight: 5,
	},
	// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
	// { id: 7, widgetId: 'concept-attachments', ... },
]

/**
 * Dashboard — overview view: catalogs, publication totals, activity chart.
 *
 * @spec openspec/specs/dashboard/spec.md
 */
export default {
	name: 'Dashboard',
	components: {
		NcButton,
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
			// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
			// PaperclipOff,
			globalLoading: false,
			error: null,
			refreshTimer: null,
			dashboardLayout: [...DEFAULT_LAYOUT],
			activityChartData: { labels: [], series: [] },
			usageChartData: { labels: [], series: [] },
			usageCountingStart: null,
			popularSearchTerms: [],
			publicationTotal: 0,
			statusCounts: null,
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
		/**
		 * The KPI counts: OpenRegister's counts per status when they could be read, else the counts of the fetched page.
		 *
		 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
		 */
		kpis() {
			const counts = this.statusCounts
			return {
				catalogCount: this.catalogs.length,
				publicationCount:
					this.publicationTotal || this.allPublications.length,

				conceptPublicationCount:
					counts?.concept ?? this.conceptPublications.length,

				scheduledPublicationCount:
					counts?.scheduled ?? this.scheduledPublications.length,

				publishedPublicationCount:
					counts?.published ?? this.publishedPublications.length,

				depublishedPublicationCount:
					counts?.depublished ?? this.depublishedPublications.length,

				invalidPublicationCount:
					counts?.invalid
					?? this.allPublications.filter((p) => hasInvalidWindow(p))
						.length,
				// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
				// conceptAttachmentCount: this.conceptAttachments.length,
			}
		},

		/**
		 * The publications in no status tile, because their window closes before it opens, named on the total tile so the tiles add up to it.
		 *
		 * @return {object|null} Label → count, or null when there are none.
		 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
		 */
		publicationBreakdown() {
			const invalid = this.kpis.invalidPublicationCount
			return invalid > 0
				? { [t('opencatalogi', 'Never go live')]: invalid }
				: null
		},

		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		publicationsByCategoryData() {
			const counts = {}
			for (const pub of this.allPublications) {
				const schemaRef = pub['@self']?.schema
				let name
				if (typeof schemaRef === 'object' && schemaRef) {
					name =
						schemaRef.title
						|| schemaRef.name
						|| t('opencatalogi', 'Unknown')
				} else if (schemaRef) {
					const match = objectStore.availableSchemas.find(
						(s) => Number(s.id) === Number(schemaRef),
					)
					name = match?.title || match?.name || String(schemaRef)
				} else {
					name = t('opencatalogi', 'Unknown')
				}
				counts[name] = (counts[name] || 0) + 1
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
		 * First catalog slug available in the store, used for Publications route navigation.
		 *
		 * @spec openspec/specs/retrofit-2026-05-26-dashboard-widgets/spec.md#requirement-dashboard-actions-and-layout-req-dash-002
		 */
		firstCatalogSlug() {
			return this.catalogs[0]?.slug || null
		},

		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		widgetDefs() {
			return [
				{
					id: 'count-publications',
					title: t('opencatalogi', 'Publications'),
					type: 'custom',
				},
				{
					id: 'count-concept-publications',
					title: t('opencatalogi', 'Concept Publications'),
					type: 'custom',
				},
				{
					id: 'count-scheduled-publications',
					title: t('opencatalogi', 'Scheduled Publications'),
					type: 'custom',
				},
				{
					id: 'count-published-publications',
					title: t('opencatalogi', 'Published Publications'),
					type: 'custom',
				},
				{
					id: 'count-depublished-publications',
					title: t('opencatalogi', 'Depublished Publications'),
					type: 'custom',
				},
				// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
				// { id: 'count-concept-attachments', title: t('opencatalogi', 'Concept Attachments'), type: 'custom' },
				{
					id: 'publications-by-category',
					title: t('opencatalogi', 'Publications by Category'),
					type: 'custom',
				},
				{
					id: 'activity',
					title: t('opencatalogi', 'Activity'),
					type: 'custom',
				},
				// TODO: Re-add with their layout entries (#3221). Do NOT remove.
				// { id: 'usage', title: t('opencatalogi', 'Publication views'), type: 'custom' },
				// { id: 'popular-searches', title: t('opencatalogi', 'Popular Search Terms'), type: 'custom' },
				{
					id: 'concept-publications',
					title: t('opencatalogi', 'Concept Publications'),
					type: 'custom',
					titleIconPosition: 'left',
					titleIconColor: 'var(--color-warning)',
				},
				{
					id: 'scheduled-publications',
					title: t('opencatalogi', 'Scheduled Publications'),
					type: 'custom',
					titleIconPosition: 'left',
					titleIconColor: 'var(--color-primary-element)',
				},
				{
					id: 'published-publications',
					title: t('opencatalogi', 'Published Publications'),
					type: 'custom',
					titleIconPosition: 'left',
					titleIconColor: 'var(--color-success)',
				},
				{
					id: 'depublished-publications',
					title: t('opencatalogi', 'Depublished Publications'),
					type: 'custom',
					titleIconPosition: 'left',
					titleIconColor: 'var(--color-error)',
				},
				// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
				// { id: 'concept-attachments', title: t('opencatalogi', 'Concept Attachments'), type: 'custom' },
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
		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		async loadDashboardData() {
			this.globalLoading = true
			this.error = null

			try {
				await Promise.allSettled([
					objectStore.fetchCollection('catalog'),
					this.fetchPublicationAggregations(),
					this.fetchAllPublications(),
					this.fetchActivityChart(),
					// TODO: Re-add with the usage and search widgets (#3221). Do NOT remove.
					// this.fetchUsageChart(),
					// this.fetchPopularSearchTerms(),
				])
			} catch (err) {
				this.error =
					err.message || t('opencatalogi', 'Failed to load dashboard data')
				console.error('Dashboard fetch error:', err)
			} finally {
				this.globalLoading = false
			}
		},

		/**
		 * Count the publications, in total and per status, with OpenRegister's ad-hoc count (`GET /api/objects/aggregations/{register}/{schema}/value`). The statuses are derived from the dates, so each is a difference of counts with date filters (`statusCountFilters`), all measured at the start of the current minute: the requests share one moment, and OpenRegister's 60-second count cache can answer a reload. When the statuses cannot be derived, `statusCounts` stays null and the KPIs count the fetched page.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
		 */
		async fetchPublicationAggregations() {
			if (!PUBLICATION_REGISTER || !PUBLICATION_SCHEMA) {
				return
			}

			try {
				const prefix = window.location.pathname.includes('/index.php')
					? '/index.php'
					: ''
				const pair = `${encodeURIComponent(PUBLICATION_REGISTER)}/${encodeURIComponent(PUBLICATION_SCHEMA)}`
				const base = `${prefix}/apps/openregister/api/objects`
				const now = new Date()
				now.setUTCSeconds(0, 0)
				const nowIso = now.toISOString()
				const filters = statusCountFilters(nowIso)
				const names = Object.keys(filters)
				const values = await Promise.all(
					names.map((name) => {
						const query = withFilters(
							filters[name],
							new URLSearchParams({ metric: 'count' }),
						)
						return readCount(
							`${base}/aggregations/${pair}/value?${query}`,
						)
					}),
				)
				const counts = Object.fromEntries(
					names.map((name, i) => [name, values[i]]),
				)
				if (typeof counts.total === 'number') {
					this.publicationTotal = counts.total
				}
				counts.invalid = await countInvalidWindows(
					`${base}/${pair}`,
					nowIso,
				).catch(() => null)
				// An empty publication pair says nothing about a catalog that files its
				// publications in other schemas, so its zeros are not taken as the statuses.
				this.statusCounts =
					counts.total === 0 ? null : deriveStatusCounts(counts)
				warnStatusCountFallback(counts, this.statusCounts)
			} catch (err) {
				this.statusCounts = null
				console.warn('Failed to load publication count aggregation:', err)
			}
		},

		/**
		 * Fetch a bounded page of publication objects to power the per-status side-panel lists and the category chart. The KPI counts come from `fetchPublicationAggregations()`; this page only stands in for them when those counts cannot be read.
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
