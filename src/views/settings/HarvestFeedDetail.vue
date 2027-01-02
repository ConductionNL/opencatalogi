<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<div class="harvest-feed-detail" data-testid="harvest-feed-detail">
		<NcNoteCard
			v-if="error"
			type="error"
			data-testid="harvest-feed-detail-error">
			{{ error }}
		</NcNoteCard>
		<NcLoadingIcon v-if="loading && !feed" :size="32" />

		<template v-if="feed">
			<header class="harvest-feed-detail__header">
				<h2 class="harvest-feed-detail__name">
					{{ feed.title || t('opencatalogi', 'Untitled feed') }}
				</h2>
				<p class="harvest-feed-detail__source">
					{{
						t('opencatalogi', 'Type: {type}', { type: feed.type || '' })
					}}
					·
					{{
						t('opencatalogi', 'Source: {source}', {
							source: sourceOf(feed),
						})
					}}
				</p>
				<div class="harvest-feed-detail__actions">
					<NcButton
						variant="primary"
						:disabled="busy"
						data-testid="harvest-feed-detail-run"
						@click="runNow">
						{{ t('opencatalogi', 'Run now') }}
					</NcButton>
					<NcButton
						variant="secondary"
						:disabled="busy"
						data-testid="harvest-feed-detail-switch"
						@click="toggle">
						{{
							feed.syncEnabled === false
								? t('opencatalogi', 'Switch on')
								: t('opencatalogi', 'Switch off')
						}}
					</NcButton>
					<a :href="sourcesUrl" data-testid="harvest-feed-detail-open">
						{{ t('opencatalogi', 'Open the source in OpenRegister') }}
					</a>
				</div>
				<NcNoteCard
					v-if="refusal"
					type="warning"
					data-testid="harvest-feed-detail-refusal">
					{{ refusal }}
				</NcNoteCard>
			</header>

			<ul class="harvest-feed-detail__facts">
				<li data-testid="harvest-feed-detail-last-run">
					{{ lastRunLine }}
				</li>
				<li data-testid="harvest-feed-detail-next-run">
					{{ nextRunLine }}
				</li>
			</ul>

			<section
				class="harvest-feed-detail__section"
				aria-labelledby="harvest-feed-records">
				<h3 id="harvest-feed-records">
					{{ t('opencatalogi', 'Records') }}
				</h3>
				<p
					v-if="records.total === 0"
					data-testid="harvest-feed-detail-no-records">
					{{ t('opencatalogi', 'This feed has no records yet.') }}
				</p>
				<ul
					v-else
					class="harvest-feed-detail__counts"
					data-testid="harvest-feed-detail-records">
					<li v-for="row in records.byStatus" :key="row.status">
						{{
							t('opencatalogi', '{status}: {count}', {
								status: row.status,
								count: row.count,
							})
						}}
					</li>
					<li>
						{{
							t('opencatalogi', 'Tombstoned: {count}', {
								count: records.tombstoned,
							})
						}}
					</li>
				</ul>
			</section>

			<section
				class="harvest-feed-detail__section"
				aria-labelledby="harvest-feed-trend">
				<h3 id="harvest-feed-trend">
					{{ t('opencatalogi', 'Errors over the last 20 runs') }}
				</h3>
				<p v-if="trend.length === 0">
					{{ t('opencatalogi', 'No runs yet.') }}
				</p>
				<ol
					v-else
					class="harvest-feed-detail__trend"
					data-testid="harvest-feed-detail-trend">
					<li
						v-for="bar in trend"
						:key="bar.id"
						class="harvest-feed-detail__bar">
						<span
							class="harvest-feed-detail__bar-track"
							aria-hidden="true">
							<span
								class="harvest-feed-detail__bar-fill"
								:style="{
									width: Math.round(bar.share * 100) + '%',
								}" />
						</span>
						<span class="harvest-feed-detail__bar-text">{{
							n(
								'opencatalogi',
								'{when}: {count} error',
								'{when}: {count} errors',
								bar.errors,
								{
									when: moment(bar.started),
									count: bar.errors,
								},
							)
						}}</span>
					</li>
				</ol>
			</section>

			<section
				class="harvest-feed-detail__section"
				aria-labelledby="harvest-feed-runs">
				<h3 id="harvest-feed-runs">
					{{ t('opencatalogi', 'Runs') }}
				</h3>
				<p
					v-if="rows.length === 0"
					data-testid="harvest-feed-detail-no-runs">
					{{ t('opencatalogi', 'No runs yet.') }}
				</p>
				<table
					v-else
					class="harvest-feed-detail__runs"
					data-testid="harvest-feed-detail-runs">
					<thead>
						<tr>
							<th scope="col">{{ t('opencatalogi', 'Started') }}</th>
							<th scope="col">{{ t('opencatalogi', 'Duration') }}</th>
							<th scope="col">{{ t('opencatalogi', 'Status') }}</th>
							<th
								v-for="column in counterColumns"
								:key="column.key"
								scope="col">
								{{ column.label }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr
							v-for="row in rows"
							:key="row.id"
							class="harvest-feed-detail__run"
							tabindex="0"
							:data-testid="'harvest-feed-detail-run-' + row.id"
							@click="openRun(row)"
							@keydown.enter="openRun(row)">
							<td>{{ moment(row.started) }}</td>
							<td>
								{{
									row.seconds === null
										? ''
										: t('opencatalogi', '{seconds} s', {
												seconds: row.seconds,
											})
								}}
							</td>
							<td>{{ row.status }}</td>
							<td v-for="column in counterColumns" :key="column.key">
								{{ row.counters[column.key] }}
							</td>
						</tr>
					</tbody>
				</table>
				<div class="harvest-feed-detail__paging">
					<NcButton
						variant="tertiary"
						:disabled="offset === 0"
						data-testid="harvest-feed-detail-newer"
						@click="page(-1)">
						{{ t('opencatalogi', 'Newer runs') }}
					</NcButton>
					<NcButton
						variant="tertiary"
						:disabled="!hasMore"
						data-testid="harvest-feed-detail-older"
						@click="page(1)">
						{{ t('opencatalogi', 'Older runs') }}
					</NcButton>
				</div>
			</section>
		</template>

		<HarvestRunErrorsDialog
			v-if="openedRun"
			:run="openedRun"
			@close="openedRun = null" />
	</div>
</template>

<script>
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import HarvestRunErrorsDialog from '../../dialogs/HarvestRunErrorsDialog.vue'
import {
	fetchFeedStatus,
	fetchFlowRuns,
	fetchSyncRecords,
	setFeedEnabled,
	sourcesUrl,
	startSync,
} from '../../services/harvestFeedApi.js'
import {
	errorTrend,
	recordCounts,
	runRow,
	TREND_RUNS,
} from '../../services/harvestFeedDetail.js'
import { feedLastRunLabel, runRefusal } from '../../services/harvestFeedLabels.js'

/**
 * The page of one harvest feed: its header actions, last and next run, its
 * sync records counted per status, the errors of its last 20 runs with the
 * numbers as text, its runs paged, and a run's errors. Everything is read
 * from OpenRegister; Run now starts the source's flow there.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */
export default {
	name: 'HarvestFeedDetail',
	components: { HarvestRunErrorsDialog, NcButton, NcLoadingIcon, NcNoteCard },

	props: {
		/**
		 * The feed's source id, as the detail page passes it to a widget it mounts; the route's `sourceId` when absent.
		 */
		objectId: {
			type: [String, Number],
			default: '',
		},
	},

	data() {
		return {
			status: null,
			records: recordCounts([]),
			rows: [],
			offset: 0,
			hasMore: false,
			openedRun: null,
			loading: false,
			busy: false,
			error: '',
			refusal: '',
		}
	},

	computed: {
		/** @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2 */
		sourceId() {
			if (this.objectId !== '' && this.objectId !== null) {
				return String(this.objectId)
			}
			return String(this.$route?.params?.sourceId ?? '')
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2 */
		feed() {
			return this.status?.feed ?? null
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2 */
		sourcesUrl() {
			return sourcesUrl()
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2 */
		lastRunLine() {
			return feedLastRunLabel(this.feed, this.status?.latestRun ?? null)
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2 */
		nextRunLine() {
			if (!this.status?.nextRun) {
				return this.t('opencatalogi', 'Next run: not scheduled')
			}
			return this.t('opencatalogi', 'Next run: {when}', {
				when: this.moment(this.status.nextRun),
			})
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2 */
		trend() {
			return this.offset === 0 ? errorTrend(this.rows) : []
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2 */
		counterColumns() {
			return [
				{ key: 'created', label: this.t('opencatalogi', 'Created') },
				{ key: 'updated', label: this.t('opencatalogi', 'Updated') },
				{ key: 'unchanged', label: this.t('opencatalogi', 'Unchanged') },
				{ key: 'conflicts', label: this.t('opencatalogi', 'Conflicts') },
				{ key: 'rejected', label: this.t('opencatalogi', 'Rejected') },
				{ key: 'tombstoned', label: this.t('opencatalogi', 'Tombstoned') },
				{ key: 'errors', label: this.t('opencatalogi', 'Errors') },
			]
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		/**
		 * A moment in the reader's locale.
		 *
		 * @param {string|null} value An ISO 8601 moment.
		 * @return {string} The moment, or '' when there is none.
		 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
		 */
		moment(value) {
			return value ? new Date(value).toLocaleString() : ''
		},

		/**
		 * The feed's source address or integriq slug.
		 *
		 * @param {object} feed The feed.
		 * @return {string} The source.
		 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
		 */
		sourceOf(feed) {
			return (
				feed?.config?.sourceUrl
				|| feed?.config?.sourceSlug
				|| this.t('opencatalogi', 'none')
			)
		},

		/**
		 * Read the feed's status, then its records and runs.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
		 */
		async load() {
			this.loading = true
			try {
				this.status = await fetchFeedStatus(this.sourceId)
				this.error = ''
			} catch (e) {
				this.error =
					e?.response?.data?.error
					?? this.t(
						'opencatalogi',
						'The harvest feed could not be loaded.',
					)
			} finally {
				this.loading = false
			}
			if (this.feed) {
				await Promise.all([this.loadRecords(), this.loadRuns()])
			}
		},

		/**
		 * Count the source's sync records.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
		 */
		async loadRecords() {
			try {
				this.records = recordCounts(await fetchSyncRecords(this.sourceId))
			} catch {
				this.records = recordCounts([])
			}
		},

		/**
		 * Read one page of the flow's runs, newest first.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
		 */
		async loadRuns() {
			const flowId = this.status?.flow?.id
			if (!flowId) {
				this.rows = []
				this.hasMore = false
				return
			}
			try {
				const runs = await fetchFlowRuns(flowId, TREND_RUNS, this.offset)
				this.rows = runs.map(runRow)
				this.hasMore = runs.length === TREND_RUNS
			} catch {
				this.rows = []
				this.hasMore = false
			}
		},

		/**
		 * Page the runs.
		 *
		 * @param {number} step -1 for newer runs, 1 for older ones.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
		 */
		page(step) {
			this.offset = Math.max(0, this.offset + step * TREND_RUNS)
			return this.loadRuns()
		},

		/**
		 * Open a run's errors.
		 *
		 * @param {object} row The run row.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
		 */
		openRun(row) {
			this.openedRun = row
		},

		/**
		 * Start a run through OpenRegister's sync route, then read the page again.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
		 */
		async runNow() {
			this.busy = true
			this.refusal = ''
			try {
				await startSync(this.sourceId)
			} catch (e) {
				this.refusal = runRefusal(e?.response?.data)
			} finally {
				this.busy = false
			}
			this.offset = 0
			await this.load()
		},

		/**
		 * Switch the feed off, or on again.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
		 */
		async toggle() {
			this.busy = true
			this.refusal = ''
			try {
				await setFeedEnabled(this.sourceId, this.feed.syncEnabled === false)
			} catch (e) {
				this.refusal =
					e?.response?.data?.error
					?? this.t('opencatalogi', 'That did not work. Try again.')
			}
			this.busy = false
			await this.load()
		},
	},
}
</script>

<style scoped>
.harvest-feed-detail {
	padding: 16px 24px;
	max-width: 1100px;
}

.harvest-feed-detail__name {
	margin: 0 0 4px;
}

.harvest-feed-detail__source {
	margin: 0 0 8px;
	overflow-wrap: anywhere;
}

.harvest-feed-detail__actions,
.harvest-feed-detail__paging {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	margin-bottom: 12px;
}

.harvest-feed-detail__facts,
.harvest-feed-detail__counts {
	list-style: none;
	padding: 0;
	margin: 0 0 16px;
}

.harvest-feed-detail__section {
	margin-bottom: 24px;
}

.harvest-feed-detail__trend {
	list-style: none;
	padding: 0;
	margin: 0;
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.harvest-feed-detail__bar {
	display: flex;
	align-items: center;
	gap: 8px;
}

.harvest-feed-detail__bar-track {
	display: inline-block;
	flex: 0 0 240px;
	height: 12px;
	background: var(--color-background-dark);
	border-radius: var(--border-radius);
	overflow: hidden;
}

.harvest-feed-detail__bar-fill {
	display: block;
	height: 100%;
	background: var(--color-error);
}

.harvest-feed-detail__runs {
	width: 100%;
	border-collapse: collapse;
}

.harvest-feed-detail__runs th,
.harvest-feed-detail__runs td {
	text-align: start;
	padding: 4px 8px;
	border-bottom: 1px solid var(--color-border);
}

.harvest-feed-detail__run {
	cursor: pointer;
}

.harvest-feed-detail__run:hover,
.harvest-feed-detail__run:focus {
	background: var(--color-background-hover);
}
</style>
