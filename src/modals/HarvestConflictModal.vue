<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<NcModal
		:name="row.title"
		labelId="harvest-conflict-modal"
		size="large"
		data-testid="harvest-conflict-modal"
		@close="$emit('close')">
		<div class="harvest-conflict-modal">
			<p class="harvest-conflict-modal__context">
				{{ row.feed }}<template v-if="reason"> · {{ reason }} </template>
			</p>
			<h2 id="harvest-conflict-modal" class="harvest-conflict-modal__heading">
				{{ row.title }}
			</h2>

			<NcNoteCard
				v-if="error"
				type="error"
				data-testid="harvest-conflict-modal-error">
				{{ error }}
			</NcNoteCard>
			<NcNoteCard
				v-if="mappingError"
				type="warning"
				data-testid="harvest-conflict-modal-mapping">
				{{
					t(
						'opencatalogi',
						'The harvested version could not be mapped: {error}',
						{ error: mappingError },
					)
				}}
			</NcNoteCard>

			<p class="harvest-conflict-modal__intro">
				{{
					t(
						'opencatalogi',
						"Only the properties that differ. Choose per property which version you keep. Protected fields and the harvest's provenance are not offered.",
					)
				}}
			</p>

			<p v-if="fields.length === 0" data-testid="harvest-conflict-modal-same">
				{{ t('opencatalogi', 'No property differs that you can choose.') }}
			</p>
			<table
				v-else
				class="harvest-conflict-modal__table"
				data-testid="harvest-conflict-modal-fields">
				<thead>
					<tr>
						<th scope="col">{{ t('opencatalogi', 'Property') }}</th>
						<th scope="col">{{ t('opencatalogi', 'Ours') }}</th>
						<th scope="col">{{ t('opencatalogi', 'Harvested') }}</th>
						<th scope="col">{{ t('opencatalogi', 'Keep') }}</th>
					</tr>
				</thead>
				<tbody>
					<tr
						v-for="field in fields"
						:key="field.name"
						:data-testid="'harvest-conflict-field-' + field.name">
						<th scope="row">
							{{ field.name }}
						</th>
						<td>{{ valueText(field.ours) }}</td>
						<td>{{ valueText(field.theirs) }}</td>
						<td class="harvest-conflict-modal__keep">
							<NcSelect
								:modelValue="sideOption(field.name)"
								:options="sideOptions"
								label="label"
								:clearable="false"
								:inputLabel="
									t('opencatalogi', 'Keep for {property}', {
										property: field.name,
									})
								"
								@update:modelValue="pick(field.name, $event)" />
						</td>
					</tr>
				</tbody>
			</table>

			<div class="harvest-conflict-modal__actions">
				<NcButton
					class="harvest-conflict-modal__drop"
					variant="error"
					:disabled="busy"
					data-testid="harvest-conflict-drop"
					@click="decide(actions.drop)">
					{{ t('opencatalogi', 'Drop the harvested version') }}
				</NcButton>
				<NcButton
					variant="secondary"
					:disabled="busy"
					data-testid="harvest-conflict-keep"
					@click="decide(actions.keep)">
					{{ t('opencatalogi', 'Keep ours') }}
				</NcButton>
				<NcButton
					variant="secondary"
					:disabled="busy || !harvestable"
					data-testid="harvest-conflict-use-harvested"
					@click="decide(actions.harvested)">
					{{ t('opencatalogi', 'Use the harvested version') }}
				</NcButton>
				<NcButton
					variant="primary"
					:disabled="busy || !harvestable || fields.length === 0"
					data-testid="harvest-conflict-merge"
					@click="decide(actions.merge)">
					{{ t('opencatalogi', 'Save the merge') }}
				</NcButton>
			</div>
		</div>
	</NcModal>
</template>

<script>
import { NcButton, NcModal, NcNoteCard, NcSelect } from '@nextcloud/vue'
import {
	ACTIONS,
	differingFields,
	mergeFields,
	refusalMessage,
	resolveConflict,
	SIDES,
	valueText,
} from '../services/harvestReview.js'

/**
 * Decide one harvest conflict (board OcHarvestConflict): the differing
 * properties side by side with a keep choice each, and the four actions sent
 * to OpenRegister's resolve route. A refusal keeps the conflict and says why.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2
 */
export default {
	name: 'HarvestConflictModal',
	components: { NcButton, NcModal, NcNoteCard, NcSelect },

	props: {
		/** A row of the review page: `record`, `source`, `local`, `title`, `feed`, `reason`, `key`. */
		row: {
			type: Object,
			required: true,
		},
	},

	emits: ['close', 'resolved'],

	data() {
		return {
			busy: false,
			error: '',
			picks: {},
			actions: ACTIONS,
		}
	},

	computed: {
		/** @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2 */
		fields() {
			return differingFields(this.row.record, this.row.local, this.row.source)
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2 */
		harvestable() {
			return Boolean(this.row.record?.mappedData)
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2 */
		mappingError() {
			return this.row.record?.mappingError ?? ''
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2 */
		reason() {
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
			return labels[this.row.reason] ?? (this.row.reason || '')
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2 */
		sideOptions() {
			return [
				{ id: SIDES.ours, label: this.t('opencatalogi', 'Ours') },
				{ id: SIDES.harvested, label: this.t('opencatalogi', 'Harvested') },
			]
		},
	},

	methods: {
		valueText,

		/**
		 * The option a property is set to; ours until the person picks.
		 *
		 * @param {string} name The property.
		 * @return {object} The option.
		 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2
		 */
		sideOption(name) {
			const side =
				this.picks[name] === SIDES.harvested ? SIDES.harvested : SIDES.ours
			return this.sideOptions.find((option) => option.id === side)
		},

		/**
		 * Record the person's choice for a property.
		 *
		 * @param {string} name The property.
		 * @param {{id: string}|null} option The option picked.
		 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2
		 */
		pick(name, option) {
			this.picks = { ...this.picks, [name]: option?.id ?? SIDES.ours }
		},

		/**
		 * Send the decision. On success the conflict leaves the list; a refusal keeps it.
		 *
		 * @param {string} action The action.
		 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2
		 */
		async decide(action) {
			this.busy = true
			this.error = ''
			try {
				const fields =
					action === ACTIONS.merge
						? mergeFields(this.fields, this.picks)
						: undefined
				await resolveConflict(
					this.row.sourceId,
					this.row.recordId,
					action,
					fields,
				)
				this.$emit('resolved', this.row.key)
			} catch (error) {
				this.error = refusalMessage(error, this.t)
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.harvest-conflict-modal {
	padding: 22px 24px;
	display: flex;
	flex-direction: column;
	gap: 14px;
}

.harvest-conflict-modal__context {
	margin: 0;
	font-size: 13px;
	font-weight: 600;
	color: var(--color-text-maxcontrast);
}

.harvest-conflict-modal__heading {
	margin: 0;
	font-size: 20px;
	font-weight: 700;
}

.harvest-conflict-modal__intro {
	margin: 0;
}

.harvest-conflict-modal__table {
	width: 100%;
	border-collapse: collapse;
}

.harvest-conflict-modal__table th,
.harvest-conflict-modal__table td {
	padding: 10px 12px;
	text-align: start;
	vertical-align: top;
	border-top: 1px solid var(--color-border);
}

.harvest-conflict-modal__table thead th {
	border-top: 0;
	color: var(--color-text-maxcontrast);
	font-size: 13px;
}

.harvest-conflict-modal__keep {
	width: 180px;
}

.harvest-conflict-modal__actions {
	display: flex;
	flex-wrap: wrap;
	justify-content: flex-end;
	gap: 10px;
	padding-top: 16px;
	border-top: 1px solid var(--color-border);
}

.harvest-conflict-modal__drop {
	margin-inline-end: auto;
}
</style>
