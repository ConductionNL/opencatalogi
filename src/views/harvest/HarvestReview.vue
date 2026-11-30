<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<div class="harvest-review" data-testid="harvest-review">
		<header class="harvest-review__header">
			<h1 class="harvest-review__title">
				{{ t('opencatalogi', 'Harvest review') }}
			</h1>
			<p class="harvest-review__lead">
				{{
					t(
						'opencatalogi',
						'Harvested datasets that collide with a publication here. You only see publications you may change.',
					)
				}}
			</p>
		</header>

		<NcNoteCard v-if="error" type="error" data-testid="harvest-review-error">
			{{ error }}
		</NcNoteCard>

		<NcNoteCard
			v-if="failed.length > 0"
			type="error"
			data-testid="harvest-review-failed">
			<p class="harvest-review__failed-heading">
				{{
					t('opencatalogi', 'Not resolved: {count}', {
						count: failed.length,
					})
				}}
			</p>
			<ul class="harvest-review__failed">
				<li v-for="item in failed" :key="item.key">
					{{ item.line }}
				</li>
			</ul>
		</NcNoteCard>

		<NcLoadingIcon v-if="loading" :size="32" />

		<template v-else>
			<div
				v-if="selected.length > 0"
				class="harvest-review__selection"
				role="region"
				:aria-label="t('opencatalogi', 'Selection')"
				data-testid="harvest-review-selection">
				<strong>{{
					t('opencatalogi', 'Selected: {count}', {
						count: selected.length,
					})
				}}</strong>
				<NcButton
					v-for="action in bulkActions"
					:key="action.id"
					variant="secondary"
					:disabled="busy"
					:data-testid="'harvest-review-bulk-' + action.id"
					@click="applyToSelection(action.id)">
					{{ action.label }}
				</NcButton>
				<NcButton variant="tertiary" :disabled="busy" @click="selected = []">
					{{ t('opencatalogi', 'Clear selection') }}
				</NcButton>
			</div>

			<NcEmptyContent
				v-if="rows.length === 0"
				:name="t('opencatalogi', 'Nothing waits for a decision.')"
				data-testid="harvest-review-empty" />

			<div v-else class="harvest-review__table-wrap">
				<table
					class="harvest-review__table"
					data-testid="harvest-review-table">
					<thead>
						<tr>
							<th scope="col" class="harvest-review__check">
								<input
									type="checkbox"
									:checked="allSelected"
									:aria-label="
										t('opencatalogi', 'Select all conflicts')
									"
									@change="toggleAll($event.target.checked)" />
							</th>
							<th scope="col">
								{{ t('opencatalogi', 'Publication') }}
							</th>
							<th scope="col">{{ t('opencatalogi', 'Feed') }}</th>
							<th scope="col">{{ t('opencatalogi', 'Reason') }}</th>
							<th scope="col">{{ t('opencatalogi', 'Since') }}</th>
							<th scope="col">
								<span class="hidden-visually">{{
									t('opencatalogi', 'Actions')
								}}</span>
							</th>
						</tr>
					</thead>
					<tbody>
						<tr
							v-for="row in rows"
							:key="row.key"
							:data-testid="'harvest-review-row-' + row.key">
							<td class="harvest-review__check">
								<input
									v-model="selected"
									type="checkbox"
									:value="row.key"
									:aria-label="
										t('opencatalogi', 'Select {title}', {
											title: row.title,
										})
									" />
							</td>
							<td>
								<router-link
									v-if="row.route"
									:to="row.route"
									class="harvest-review__publication">
									{{ row.title }}
								</router-link>
								<span v-else class="harvest-review__publication">{{
									row.title
								}}</span>
								<span class="harvest-review__dataset">
									{{
										t('opencatalogi', 'Dataset: {title}', {
											title: row.dataset,
										})
									}}
								</span>
							</td>
							<td>{{ row.feed }}</td>
							<td>{{ reasonLabel(row.reason) }}</td>
							<td class="harvest-review__since">
								{{ sinceLabel(row.since) }}
							</td>
							<td class="harvest-review__decide">
								<NcButton
									variant="secondary"
									:data-testid="'harvest-review-decide-' + row.key"
									@click="open = row">
									{{ t('opencatalogi', 'Decide') }}
								</NcButton>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</template>

		<HarvestConflictModal
			v-if="open"
			:row="open"
			@close="open = null"
			@resolved="dropRows([$event])" />
	</div>
</template>

<script>
import { NcButton, NcEmptyContent, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import HarvestConflictModal from '../../modals/HarvestConflictModal.vue'
import {
	ACTIONS,
	fetchCatalogSlugs,
	fetchConflicts,
	fetchLocalObject,
	fetchReviewSources,
	resolveSelection,
	reviewRows,
} from '../../services/harvestReview.js'

/**
 * The harvest review page at /harvest/review (board OcOogstBeoordelen): the
 * conflicts of every OpenCatalogi source as OpenRegister lists them for the
 * caller, a decision per conflict in HarvestConflictModal, and keep ours,
 * use the harvested version or drop it for a selection.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.1
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.3
 */
export default {
	name: 'HarvestReview',
	components: {
		HarvestConflictModal,
		NcButton,
		NcEmptyContent,
		NcLoadingIcon,
		NcNoteCard,
	},

	data() {
		return {
			loading: true,
			busy: false,
			error: '',
			rows: [],
			selected: [],
			failed: [],
			open: null,
		}
	},

	computed: {
		/** @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.3 */
		bulkActions() {
			return [
				{ id: ACTIONS.keep, label: this.t('opencatalogi', 'Keep ours') },
				{
					id: ACTIONS.harvested,
					label: this.t('opencatalogi', 'Use the harvested version'),
				},
				{
					id: ACTIONS.drop,
					label: this.t('opencatalogi', 'Drop the harvested version'),
				},
			]
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.3 */
		allSelected() {
			return this.rows.length > 0 && this.selected.length === this.rows.length
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		/**
		 * Read every source's conflicts and the publications they collide with.
		 *
		 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.1
		 */
		async load() {
			this.loading = true
			this.error = ''
			try {
				const sources = await fetchReviewSources()
				const [lists, slugs] = await Promise.all([
					Promise.all(sources.map((source) => fetchConflicts(source.id))),
					fetchCatalogSlugs(),
				])
				const conflicts = new Map(
					sources.map((source, i) => [String(source.id), lists[i]]),
				)
				const pending = []
				sources.forEach((source, i) => {
					for (const record of lists[i]) {
						if (record.objectUuid) {
							pending.push(
								fetchLocalObject(source, record.objectUuid).then(
									(object) => [record.objectUuid, object],
								),
							)
						}
					}
				})
				const locals = new Map(await Promise.all(pending))
				this.rows = reviewRows(sources, conflicts, locals, slugs)
				this.selected = []
			} catch {
				this.error = this.t(
					'opencatalogi',
					'The conflicts could not be loaded. Try again later.',
				)
				this.rows = []
			} finally {
				this.loading = false
			}
		},

		/**
		 * The label of OpenRegister's conflict reason.
		 *
		 * @param {string|null} reason The reason.
		 * @return {string} The label.
		 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.1
		 */
		reasonLabel(reason) {
			const labels = {
				'local-edited': this.t(
					'opencatalogi',
					'Someone edited the publication here',
				),

				'pre-existing-claim': this.t(
					'opencatalogi',
					'A publication here already claims this dataset',
				),
			}
			return labels[reason] ?? (reason || '')
		},

		/**
		 * When the conflict arose, as a short local date and time.
		 *
		 * @param {string|null} since The record's date.
		 * @return {string} The text.
		 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.1
		 */
		sinceLabel(since) {
			const date = since ? new Date(since) : null
			if (!date || Number.isNaN(date.getTime())) {
				return ''
			}
			return date.toLocaleString(undefined, {
				day: 'numeric',
				month: 'short',
				hour: '2-digit',
				minute: '2-digit',
			})
		},

		/**
		 * Select or clear every row.
		 *
		 * @param {boolean} on Whether to select.
		 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.3
		 */
		toggleAll(on) {
			this.selected = on ? this.rows.map((row) => row.key) : []
		},

		/**
		 * Remove settled conflicts from the list.
		 *
		 * @param {Array<string>} keys The rows' keys.
		 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2
		 */
		dropRows(keys) {
			const gone = new Set(keys)
			this.rows = this.rows.filter((row) => !gone.has(row.key))
			this.selected = this.selected.filter((key) => !gone.has(key))
			if (this.open && gone.has(this.open.key)) {
				this.open = null
			}
		},

		/**
		 * Apply one action to the selection; what failed stays listed with its reason.
		 *
		 * @param {string} action The action.
		 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.3
		 */
		async applyToSelection(action) {
			const chosen = this.rows.filter((row) => this.selected.includes(row.key))
			if (chosen.length === 0) {
				return
			}
			this.busy = true
			try {
				const outcome = await resolveSelection(chosen, action)
				const titles = new Map(chosen.map((row) => [row.key, row.title]))
				this.failed = outcome.failed.map((item) => ({
					key: item.key,
					line:
						titles.get(item.key)
						+ ': '
						+ (item.error
							|| this.t(
								'opencatalogi',
								'The decision could not be saved',
							)),
				}))
				this.dropRows(outcome.settled)
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.harvest-review {
	padding: 24px 28px;
	display: flex;
	flex-direction: column;
	gap: 20px;
	max-width: 1240px;
}

.harvest-review__header {
	display: flex;
	flex-direction: column;
	gap: 6px;
}

.harvest-review__title {
	margin: 0;
	font-size: 28px;
	font-weight: 700;
}

.harvest-review__lead {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.harvest-review__failed-heading {
	font-weight: 600;
}

.harvest-review__failed {
	margin: 4px 0 0;
	padding-inline-start: 18px;
	list-style: disc;
}

.harvest-review__selection {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: center;
	padding: 10px 14px;
	border-radius: var(--border-radius-large);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}

.harvest-review__table-wrap {
	overflow-x: auto;
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.harvest-review__table {
	width: 100%;
	border-collapse: collapse;
}

.harvest-review__table th,
.harvest-review__table td {
	padding: 12px;
	text-align: start;
	border-bottom: 1px solid var(--color-border);
	vertical-align: middle;
}

.harvest-review__table th {
	color: var(--color-text-maxcontrast);
	font-weight: 600;
}

.harvest-review__check {
	width: 28px;
}

.harvest-review__publication {
	display: block;
	font-weight: 600;
}

.harvest-review__dataset {
	display: block;
	font-size: 13px;
	color: var(--color-text-maxcontrast);
}

.harvest-review__since {
	white-space: nowrap;
}

.harvest-review__decide {
	text-align: end;
}
</style>
