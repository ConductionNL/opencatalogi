<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<fieldset class="harvest-conflict-policy" data-testid="harvest-conflict-policy">
		<legend class="harvest-conflict-policy__legend">
			{{
				t(
					'opencatalogi',
					'When a harvested dataset collides with a publication here',
				)
			}}
		</legend>

		<div
			v-for="choice in choices"
			:key="choice.id"
			class="harvest-conflict-policy__choice">
			<NcCheckboxRadioSwitch
				:modelValue="policy"
				:value="choice.id"
				name="harvest-conflict-policy"
				type="radio"
				:data-testid="'harvest-conflict-policy-' + choice.id"
				@update:modelValue="$emit('update:policy', $event)">
				{{ choice.label }}
			</NcCheckboxRadioSwitch>
			<p class="harvest-conflict-policy__line">
				{{ choice.line }}
			</p>
			<p
				v-if="choice.id === 'overlay'"
				class="harvest-conflict-policy__warning"
				data-testid="harvest-conflict-policy-overlay-warning">
				{{
					t(
						'opencatalogi',
						'This changes the public text of a publication that is already published.',
					)
				}}
			</p>
		</div>
		<p
			v-if="policyError"
			class="harvest-conflict-policy__error"
			data-testid="harvest-conflict-policy-error">
			{{ policyError }}
		</p>

		<h4 class="harvest-conflict-policy__subheading">
			{{ t('opencatalogi', 'Different per situation') }}
		</h4>
		<NcNoteCard
			v-if="foreign"
			type="info"
			data-testid="harvest-conflict-overrides-foreign">
			{{
				t(
					'opencatalogi',
					'Set in OpenRegister. The rules there are more detailed than this form, so it leaves them as they are.',
				)
			}}
		</NcNoteCard>
		<template v-else>
			<NcSelect
				v-for="reason in reasons"
				:key="reason.id"
				:modelValue="overrideOption(reason.id)"
				:options="overrideOptions"
				label="label"
				:clearable="false"
				:inputLabel="reason.label"
				:data-testid="'harvest-conflict-override-' + reason.id"
				@update:modelValue="setOverride(reason.id, $event)" />
		</template>
		<p
			v-if="overridesError"
			class="harvest-conflict-policy__error"
			data-testid="harvest-conflict-overrides-error">
			{{ overridesError }}
		</p>
	</fieldset>
</template>

<script>
import { NcCheckboxRadioSwitch, NcNoteCard, NcSelect } from '@nextcloud/vue'
import {
	CONFLICT_CHOICES,
	CONFLICT_REASONS,
	SAME_AS_DEFAULT,
} from '../../services/harvestFeedForm.js'

/**
 * The conflict policy of a harvest feed: the four choices with a line each,
 * the warning next to "Use the harvested version", and one override per
 * collision reason. A table set in OpenRegister that this form did not
 * write is shown, not changed.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.1
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.2
 */
export default {
	name: 'HarvestConflictPolicy',
	components: { NcCheckboxRadioSwitch, NcNoteCard, NcSelect },

	props: {
		/** The chosen policy, one of CONFLICT_CHOICES' ids. */
		policy: { type: String, default: 'manual-review' },
		/** Reason => choice id, or SAME_AS_DEFAULT. */
		overrides: { type: Object, default: () => ({}) },
		/** Whether the stored table was set in OpenRegister and is left alone. */
		foreign: { type: Boolean, default: false },
		/** A refusal of the policy. */
		policyError: { type: String, default: '' },
		/** A refusal of the overrides, by this app or by OpenRegister. */
		overridesError: { type: String, default: '' },
	},

	emits: ['update:policy', 'update:overrides'],

	computed: {
		/** @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.1 */
		choices() {
			const labels = {
				'manual-review': [
					this.t('opencatalogi', 'Ask a person'),
					this.t(
						'opencatalogi',
						'The harvested version waits on the review page until someone decides.',
					),
				],

				overlay: [
					this.t('opencatalogi', 'Use the harvested version'),
					this.t('opencatalogi', 'The harvested version replaces ours.'),
				],

				'shadow-local': [
					this.t('opencatalogi', 'Keep ours, store theirs aside'),
					this.t(
						'opencatalogi',
						'Our publication stays as it is; the harvested version is kept beside it.',
					),
				],

				'reject-on-conflict': [
					this.t('opencatalogi', 'Drop the harvested version'),
					this.t(
						'opencatalogi',
						'The harvested version is not written; ours stays.',
					),
				],
			}
			return CONFLICT_CHOICES.map((id) => ({
				id,
				label: labels[id][0],
				line: labels[id][1],
			}))
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.2 */
		reasons() {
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
			return CONFLICT_REASONS.map((id) => ({ id, label: labels[id] }))
		},

		/** @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.2 */
		overrideOptions() {
			return [
				{
					id: SAME_AS_DEFAULT,
					label: this.t('opencatalogi', 'Same as the default'),
				},
				...this.choices.map((choice) => ({
					id: choice.id,
					label: choice.label,
				})),
			]
		},
	},

	methods: {
		/**
		 * The option a reason's select shows.
		 *
		 * @param {string} reason The collision reason.
		 * @return {{id: string, label: string}} The option.
		 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.2
		 */
		overrideOption(reason) {
			const chosen = this.overrides?.[reason] ?? SAME_AS_DEFAULT
			return (
				this.overrideOptions.find((option) => option.id === chosen)
				?? this.overrideOptions[0]
			)
		},

		/**
		 * Change one reason's override.
		 *
		 * @param {string} reason The collision reason.
		 * @param {{id: string}|null} option The option picked.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.2
		 */
		setOverride(reason, option) {
			this.$emit('update:overrides', {
				...this.overrides,
				[reason]: option ? option.id : SAME_AS_DEFAULT,
			})
		},
	},
}
</script>

<style scoped>
.harvest-conflict-policy {
	border: 0;
	padding: 0;
	margin: 0;
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.harvest-conflict-policy__legend {
	font-weight: bold;
	margin-bottom: 4px;
}

.harvest-conflict-policy__line {
	color: var(--color-text-maxcontrast);
	margin: 0 0 0 36px;
}

.harvest-conflict-policy__warning {
	color: var(--color-warning-text);
	margin: 0 0 0 36px;
}

.harvest-conflict-policy__subheading {
	margin: 8px 0 0;
}

.harvest-conflict-policy__error {
	color: var(--color-error-text);
	margin: 0;
}
</style>
