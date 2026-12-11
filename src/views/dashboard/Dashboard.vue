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
						colors: publicationsByCategoryData.colors,
						stroke: { width: 2, colors: [chartInk.surface] },
						states: { hover: { filter: { type: 'none' } } },
						legend: {
							position: 'bottom',
							fontSize: '13px',
							labels: { colors: chartInk.text },
							itemMargin: { horizontal: 8, vertical: 4 },
							formatter: (label, opts) =>
								label
								+ ': '
								+ opts.w.globals.series[opts.seriesIndex],
						},
						plotOptions: {
							pie: {
								donut: {
									size: '65%',
									labels: {
										show: true,
										name: { color: chartInk.text },
										total: {
											show: true,
											label: t('opencatalogi', 'Total'),
											fontSize: '14px',
											fontWeight: 600,
											color: chartInk.text,
										},
										value: {
											fontSize: '28px',
											fontWeight: 700,
											color: chartInk.text,
										},
									},
								},
							},
						},
						dataLabels: { enabled: false },
						tooltip: {
							fillSeriesColor: false,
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
					:route="publicationsRoute()" />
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
					:route="publicationsRoute('concept')" />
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
					:route="publicationsRoute('scheduled')" />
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
					:route="publicationsRoute('published')" />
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
					:route="publicationsRoute('depublished')" />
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
						colors: categoricalChartColors,
						legend: { labels: { colors: chartInk.text } },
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
import { NcButton } from '@nextcloud/vue'
import AlertOutline from 'vue-material-design-icons/AlertOutline.vue'
import CalendarClock from 'vue-material-design-icons/CalendarClock.vue'
import ChartAreaspline from 'vue-material-design-icons/ChartAreaspline.vue'
import DatabaseEyeOutline from 'vue-material-design-icons/DatabaseEyeOutline.vue'
import FileDocumentCheckOutline from 'vue-material-design-icons/FileDocumentCheckOutline.vue'
import FileDocumentEditOutline from 'vue-material-design-icons/FileDocumentEditOutline.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import {
	CATEGORICAL_CHART_SLOTS,
	useAccentChartColor,
	useCategoricalChartColors,
	useChartInk,
	useOtherChartColor,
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
import { schemaDateFields } from '../../services/publicationWindow.js'
import { countingStartNote, fetchInstanceSeries } from '../../services/usageStats.js'
import { navigationStore, objectStore } from '../../store/store.js'

/** The catalog the dashboard's publications come from; its registers and schemas scope the counts. */
const PUBLICATIONS_CATALOG = 'publications'

/** The most pages of upcoming windows read to find the invalid ones. */
const MAX_WINDOW_PAGES = 20

/** The most count requests the dashboard has open at once; a catalog of many registers and schemas would send hundreds together. */
const MAX_COUNT_REQUESTS = 5

/** The count requests running, and those waiting for one of them to finish. */
let runningCountRequests = 0
const waitingCountRequests = []

/**
 * GET a count or schema from OpenRegister, at most `MAX_COUNT_REQUESTS` at a time. A server error, such as OpenRegister shedding the count under load, is asked once more before it counts as refused.
 *
 * @param {string} url The URL.
 * @return {Promise<Response>} The answer.
 */
async function countRequest(url) {
	if (runningCountRequests >= MAX_COUNT_REQUESTS) {
		await new Promise((resolve) => waitingCountRequests.push(resolve))
	}
	runningCountRequests++
	try {
		const response = await fetch(url, { method: 'GET', headers: buildHeaders() })
		return response.status >= 500
			? await fetch(url, { method: 'GET', headers: buildHeaders() })
			: response
	} finally {
		runningCountRequests--
		waitingCountRequests.shift()?.()
	}
}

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
	const response = await countRequest(url)
	return response.ok ? countOf(response) : null
}

/**
 * The count in an OpenRegister ad-hoc count answer.
 *
 * @param {Response} response The answer.
 * @return {Promise<number|null>} The count, or null when it holds none.
 */
async function countOf(response) {
	const data = await response.json()
	return typeof data?.value === 'number' ? data.value : null
}

/**
 * The ids of a catalog's `registers` or `schemas`, read as the catalog endpoint reads them: a list, or a JSON string of one, of positive whole ids.
 *
 * @param {Array|string|undefined} raw The catalog field.
 * @return {number[]} The ids.
 */
function catalogIds(raw) {
	let list = raw
	if (typeof list === 'string') {
		try {
			list = JSON.parse(list)
		} catch {
			list = []
		}
	}
	if (!Array.isArray(list)) {
		return []
	}
	const ids = list
		.filter(
			(id) =>
				Number.isInteger(id) || (typeof id === 'string' && /^\d+$/.test(id)),
		)
		.map(Number)
		.filter((id) => id > 0)
	return [...new Set(ids)]
}

/**
 * A catalog's register/schema pairs, read from the catalog endpoint the list comes from: every register with every schema; and the server's moment, from the answer's `Date` header, which the list's Status filter measures against.
 *
 * @param {string} prefix `/index.php` or nothing.
 * @param {string} slug The catalog's slug.
 * @return {Promise<{pairs: ?string[], serverNow: ?Date}>} The pairs as `register/schema`, empty when the catalog cannot be read or names no register or no schema, null when there is no such catalog; the server's moment, null when it did not say.
 */
async function fetchCatalogPairs(prefix, slug) {
	const response = await fetch(
		`${prefix}/apps/opencatalogi/api/${encodeURIComponent(slug)}?_page=1&_limit=1`,
		{ method: 'GET', headers: buildHeaders() },
	)
	const header = response.headers?.get?.('Date')
	const serverNow = header ? new Date(header) : null
	const read = {
		serverNow: serverNow && !isNaN(serverNow.getTime()) ? serverNow : null,
	}
	if (response.status === 404) {
		return { ...read, pairs: null }
	}
	if (!response.ok) {
		return { ...read, pairs: [] }
	}
	const catalog = (await response.json())?.['@catalog']
	const schemas = catalogIds(catalog?.schemas)
	return {
		...read,
		pairs: catalogIds(catalog?.registers).flatMap((register) =>
			schemas.map((schema) => `${register}/${schema}`),
		),
	}
}

/**
 * The date properties of each schema, read from OpenRegister, as `schemaDateFields` picks them: a Woo schema keeps its dates as `publicatiedatum` and `depublicatiedatum`. A schema that cannot be read, such as a stale id in the catalog or one the user may not read, is left out and named in the console.
 *
 * @param {string} prefix `/index.php` or nothing.
 * @param {string[]} schemaIds The schema ids.
 * @return {Promise<Map<string, object>>} Schema id → date properties, of the schemas that could be read.
 */
async function fetchDateFields(prefix, schemaIds) {
	const entries = await Promise.all(
		schemaIds.map(async (id) => {
			const response = await countRequest(
				`${prefix}/apps/openregister/api/schemas/${id}`,
			)
			return response.ok ? [id, schemaDateFields(await response.json())] : null
		}),
	)
	const unread = schemaIds.filter((id, i) => entries[i] === null)
	if (unread.length > 0) {
		// eslint-disable-next-line no-console
		console.warn(
			`Publication status counts leave out schema ${unread.join(', ')}: it could not be read`,
		)
	}
	return new Map(entries.filter((entry) => entry !== null))
}

/**
 * Count one register/schema pair per filter set of `statusCountFilters`, the total first. OpenRegister answers 404 for a schema the register does not carry; the catalog search finds nothing there either.
 *
 * @param {string} url The pair's aggregation URL, without query.
 * @param {object} filters The filter sets.
 * @return {Promise<?object>} Count name → count, `null` where one was refused; null for a pair the register does not carry.
 */
async function countPair(url, filters) {
	const query = (name) =>
		withFilters(filters[name], new URLSearchParams({ metric: 'count' }))
	const response = await countRequest(`${url}?${query('total')}`)
	if (response.status === 404) {
		return null
	}
	const total = response.ok ? await countOf(response) : null
	const names = Object.keys(filters).filter((name) => name !== 'total')
	// An empty pair needs no other count.
	const values =
		total === 0
			? names.map(() => 0)
			: await Promise.all(
					names.map((name) => readCount(`${url}?${query(name)}`)),
				)
	return {
		total,
		...Object.fromEntries(names.map((name, i) => [name, values[i]])),
	}
}

/**
 * Add up the counts of several pairs, name by name; a count refused in one pair is refused in the sum.
 *
 * @param {object[]} parts Count name → count, `null` where one was refused.
 * @param {string[]} names The count names.
 * @return {object} Count name → summed count, or null.
 */
function sumCounts(parts, names) {
	return Object.fromEntries(
		names.map((name) => [
			name,
			parts.some((part) => part[name] === null)
				? null
				: parts.reduce((sum, part) => sum + part[name], 0),
		]),
	)
}

/**
 * Count the invalid windows among the publications whose two dates both lie ahead. An invalid window compares two fields, which no count filter can, so these publications are read and checked here.
 *
 * @param {string} listUrl The objects list URL, without query.
 * @param {string} nowIso The moment to measure at.
 * @param {{publication: ?string, depublication: ?string}} fields The schema's date properties.
 * @return {Promise<number|null>} The count, or null when a page cannot be read.
 */
async function countInvalidWindows(listUrl, nowIso, fields) {
	const pub = fields.publication || 'publicationDate'
	const depub = fields.depublication || 'depublicationDate'
	const filters = {
		[pub]: { gt: nowIso },
		[depub]: { gt: nowIso },
	}
	let invalid = 0
	for (let page = 1; page <= MAX_WINDOW_PAGES; page++) {
		const params = withFilters(filters)
		params.append('_fields', `${pub},${depub}`)
		params.append('_limit', '500')
		params.append('_page', String(page))
		const response = await countRequest(`${listUrl}?${params}`)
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
 * @param {?object} counts The counts that were read, `null` where one was refused; null when nothing was counted.
 * @param {?object} statusCounts What `deriveStatusCounts` made of them.
 * @param {string} [reason] Why nothing was counted.
 */
function warnStatusCountFallback(counts, statusCounts, reason = '') {
	const prefix = 'Publication status counts use the loaded page:'
	if (counts === null) {
		// eslint-disable-next-line no-console
		console.warn(`${prefix} ${reason}`)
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
			// The catalog the KPIs count and the tiles open: `publications`, else the first catalog; null for none.
			countedCatalogSlug: PUBLICATIONS_CATALOG,
			// Its lookup, shared by the counts and the page of publications of one load.
			countedCatalogLookup: null,
			// The publications of a schema without a publication date: in the total, in no status.
			undatedTotal: 0,
			// TODO: Re-add when concept attachments widget is restored. Do NOT remove.
			// attachmentsList: [],
		}
	},

	computed: {
		/**
		 * Theme-aware categorical palette, resolved from NC CSS variables instead
		 * of hardcoded hex literals (ADR-004 / ADR-010 NL Design).
		 *
		 * @spec openspec/changes/nc-css-vars-color-cleanup/tasks.md#task-1
		 * @spec openspec/changes/dashboard-chart-contrast/specs/dashboard/spec.md#requirement-dashboard-charts-and-icons-meet-wcag-contrast-dcc-001
		 */
		categoricalChartColors() {
			return useCategoricalChartColors()
		},

		/**
		 * The colours of chart text and of the gaps between donut slices.
		 *
		 * @spec openspec/changes/dashboard-chart-contrast/specs/dashboard/spec.md#requirement-dashboard-charts-and-icons-meet-wcag-contrast-dcc-001
		 */
		chartInk() {
			return useChartInk()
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
			const breakdown = {}
			const invalid = this.kpis.invalidPublicationCount
			if (invalid > 0) {
				breakdown[t('opencatalogi', 'Never go live')] = invalid
			}
			// Objects of a schema without a publication date are counted in the total, but have no status.
			if (this.undatedTotal > 0) {
				breakdown[t('opencatalogi', 'Without a status')] = this.undatedTotal
			}
			return Object.keys(breakdown).length > 0 ? breakdown : null
		},

		/**
		 * The donut's slices: the publications per schema, largest first, the ones past the palette folded into "Other".
		 *
		 * @return {{labels: string[], series: number[], colors: string[]}} The slices.
		 * @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1
		 * @spec openspec/changes/dashboard-chart-contrast/specs/dashboard/spec.md#requirement-dashboard-charts-and-icons-meet-wcag-contrast-dcc-001
		 */
		publicationsByCategoryData() {
			// Counted per schema, and named afterwards, so two schemas with one title, or a schema titled like the
			// folded slice, stay apart.
			const counts = new Map()
			for (const pub of this.allPublications) {
				const schemaRef = pub['@self']?.schema
				const key =
					typeof schemaRef === 'object' && schemaRef
						? String(schemaRef.id ?? schemaRef.title ?? schemaRef.name)
						: String(schemaRef ?? '')
				const slice = counts.get(key) ?? {
					label: this.schemaLabel(schemaRef),
					count: 0,
				}
				slice.count++
				counts.set(key, slice)
			}
			const slices = [...counts.entries()]
				.map(([key, slice]) => ({ key, ...slice }))
				.sort((a, b) => b.count - a.count)
			const colors = this.categoricalChartColors.slice(0, slices.length)
			// A sixth colour would be one nobody checked: the rest share one slice.
			if (slices.length > CATEGORICAL_CHART_SLOTS) {
				const rest = slices.splice(CATEGORICAL_CHART_SLOTS - 1)
				slices.push({
					key: null,
					label: t('opencatalogi', 'Other'),
					count: rest.reduce((sum, slice) => sum + slice.count, 0),
				})
				colors[CATEGORICAL_CHART_SLOTS - 1] = useOtherChartColor()
			}
			const labelCount = (label) =>
				slices.filter((slice) => slice.label === label).length
			return {
				labels: slices.map((slice) =>
					slice.key !== null && labelCount(slice.label) > 1
						? `${slice.label} (${slice.key})`
						: slice.label,
				),

				series: slices.map((slice) => slice.count),
				colors,
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1 */
		hasData() {
			return this.catalogs.length > 0 || this.allPublications.length > 0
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
					titleIconColor: 'var(--color-element-warning)',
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
					titleIconColor: 'var(--color-element-success)',
				},
				{
					id: 'depublished-publications',
					title: t('opencatalogi', 'Depublished Publications'),
					type: 'custom',
					titleIconPosition: 'left',
					titleIconColor: 'var(--color-element-error)',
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
			this.countedCatalogLookup = null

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
		 * Count the publications, in total and per status, with OpenRegister's ad-hoc count (`GET /api/objects/aggregations/{register}/{schema}/value`), over every register/schema pair of the publications catalog, so the counts cover the publications the page and the lists show. The statuses are derived from the dates, so each is a difference of counts with date filters (`statusCountFilters`) on the date properties of the pair's schema, all measured at the start of the current minute: the requests share one moment, and OpenRegister's 60-second count cache can answer a reload. When the statuses cannot be derived, `statusCounts` stays null and the KPIs count the fetched page.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/dashboard/spec.md#requirement-dashboard-overview-view-dsh-010
		 */
		async fetchPublicationAggregations() {
			try {
				const prefix = window.location.pathname.includes('/index.php')
					? '/index.php'
					: ''
				const base = `${prefix}/apps/openregister/api/objects`
				const { pairs: catalogPairs, serverNow } =
					await this.resolveCountedCatalog(prefix)
				// The server's moment, which the list's Status filter uses, so a tile counts what its link shows.
				const now = serverNow ?? new Date()
				now.setUTCSeconds(0, 0)
				const nowIso = now.toISOString()
				const schemaOf = (pair) => pair.split('/')[1]
				const dateFields = await fetchDateFields(prefix, [
					...new Set((catalogPairs ?? []).map(schemaOf)),
				])
				const pairs = (catalogPairs ?? []).filter((pair) =>
					dateFields.has(schemaOf(pair)),
				)
				if (pairs.length === 0 && (catalogPairs ?? []).length > 0) {
					this.statusCounts = null
					warnStatusCountFallback(
						null,
						null,
						'the date properties of a catalog schema could not be read',
					)
					return
				}
				const counted = (
					await Promise.all(
						pairs.map(async (pair) => {
							const fields = dateFields.get(schemaOf(pair))
							// A schema without a publication date has no status, as in the list's Status filter: only its total counts.
							const dated = Boolean(fields.publication)
							return {
								pair,
								fields,
								dated,
								counts: await countPair(
									`${base}/aggregations/${pair}/value`,
									dated
										? statusCountFilters(nowIso, fields)
										: { total: {} },
								),
							}
						}),
					)
				).filter(({ counts }) => counts !== null)
				if (counted.length === 0) {
					this.statusCounts = null
					warnStatusCountFallback(
						null,
						null,
						`the ${this.countedCatalogSlug ?? PUBLICATIONS_CATALOG} catalog names no register and schema OpenRegister can count`,
					)
					return
				}
				const datedParts = counted.filter((part) => part.dated)
				const counts = sumCounts(
					datedParts.map((part) => part.counts),
					Object.keys(statusCountFilters(nowIso)),
				)
				const { total: undatedTotal } = sumCounts(
					counted.filter((part) => !part.dated).map((part) => part.counts),
					['total'],
				)
				if (typeof counts.total === 'number' && undatedTotal !== null) {
					this.publicationTotal = counts.total + undatedTotal
					this.undatedTotal = undatedTotal
				}
				const windows = await Promise.all(
					datedParts
						.filter((part) => part.counts.total !== 0)
						.map((part) =>
							countInvalidWindows(
								`${base}/${part.pair}`,
								nowIso,
								part.fields,
							).catch(() => null),
						),
				)
				counts.invalid = windows.includes(null)
					? null
					: windows.reduce((sum, n) => sum + n, 0)
				this.statusCounts = deriveStatusCounts(counts)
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
				await this.resolveCountedCatalog(prefix)
				if (this.countedCatalogSlug === null) {
					return
				}
				const response = await fetch(
					`${prefix}/apps/opencatalogi/api/${encodeURIComponent(this.countedCatalogSlug)}?_page=1&_limit=1000&_extend=@self.schema,@self.register`,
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
		 * Open a publication from a status list in the object dialog, as the publications table's Edit action does.
		 * This release opens no publication on a detail page.
		 *
		 * @param {object} publication The publication.
		 * @return {void}
		 * @spec openspec/changes/retrofit-2026-05-26-dashboard-widgets/tasks.md#task-1
		 * @spec openspec/changes/dashboard-kpi-links/specs/dashboard/spec.md#requirement-a-status-list-opens-a-publication-in-the-object-dialog-dkl-002
		 */
		openPublication(publication) {
			objectStore.setActiveObject('publication', publication)
			navigationStore.setModal('viewObject')
		},

		/**
		 * Where a KPI tile leads: the publications it counts, those of the `publications` catalog, filtered on its status. The tile is a link to it, so it can be opened in a new tab or copied; without that catalog it is no link.
		 *
		 * The status goes in the address as `_status`, the key the Status header filter writes, so the list opens with
		 * that filter set and shows it as a chip that takes it off again.
		 *
		 * @param {string|null} [status] The status to filter on (concept, scheduled, published, depublished), or none.
		 * @return {object|null} The route, or null when there is no publications catalog.
		 * @spec openspec/specs/retrofit-2026-05-26-dashboard-widgets/spec.md#requirement-dashboard-actions-and-layout-req-dash-002
		 * @spec openspec/changes/dashboard-kpi-links/specs/dashboard/spec.md#requirement-a-kpi-tile-opens-its-publications-filtered-dkl-001
		 */
		publicationsRoute(status = null) {
			if (!this.countedCatalogSlug) {
				return null
			}
			return {
				name: 'Publications',
				params: { catalogSlug: this.countedCatalogSlug },
				query: status ? { _status: status } : {},
			}
		},

		/**
		 * The catalog the dashboard counts, read once per load: the `publications` catalog, else, on an install without one (a Woo-only install), the first catalog there is, so the tiles count and open a catalog that exists. Sets `countedCatalogSlug`, null when there is no catalog at all.
		 *
		 * @param {string} prefix `/index.php` or nothing.
		 * @return {Promise<{pairs: ?string[], serverNow: ?Date}>} The catalog's pairs and the server's moment.
		 * @spec openspec/changes/dashboard-kpi-links/specs/dashboard/spec.md#requirement-a-kpi-tile-opens-its-publications-filtered-dkl-001
		 */
		resolveCountedCatalog(prefix) {
			this.countedCatalogLookup ??= (async () => {
				const preferred = await fetchCatalogPairs(
					prefix,
					PUBLICATIONS_CATALOG,
				)
				if (preferred.pairs !== null) {
					this.countedCatalogSlug = PUBLICATIONS_CATALOG
					return preferred
				}
				await objectStore.fetchCollection('catalog')
				const first = (
					objectStore.getCollection('catalog').results || []
				).find((catalog) => catalog?.slug)
				this.countedCatalogSlug = first?.slug ?? null
				if (this.countedCatalogSlug === null) {
					return preferred
				}
				return fetchCatalogPairs(prefix, this.countedCatalogSlug)
			})()
			return this.countedCatalogLookup
		},

		/**
		 * A schema's name on the donut, from the row's `@self.schema`: the extended schema, or its id looked up.
		 *
		 * @param {object|number|string|null} schemaRef The row's schema.
		 * @return {string} The name.
		 * @spec openspec/changes/dashboard-chart-contrast/specs/dashboard/spec.md#requirement-dashboard-charts-and-icons-meet-wcag-contrast-dcc-001
		 */
		schemaLabel(schemaRef) {
			if (typeof schemaRef === 'object' && schemaRef) {
				return (
					schemaRef.title || schemaRef.name || t('opencatalogi', 'Unknown')
				)
			}
			if (schemaRef) {
				const match = objectStore.availableSchemas.find(
					(s) => Number(s.id) === Number(schemaRef),
				)
				return match?.title || match?.name || String(schemaRef)
			}
			return t('opencatalogi', 'Unknown')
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
	color: var(--color-element-error);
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
	/* stylelint-disable-next-line color-no-hex -- var() fallback, see stylelint.config.js */
	color: var(--color-error-text, #7a1515);
}

.dashboard-error p {
	margin-bottom: 12px;
}
</style>
