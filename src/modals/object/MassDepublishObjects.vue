<!--
  - SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<MassObjectActionDialog
		:title="dialogTitle"
		:confirmLabel="t('opencatalogi', 'Depublish')"
		confirmVariant="error"
		:confirmDisabled="submitDisabled"
		:loading="loading"
		:success="success"
		:error="error"
		:successMessage="successMessage"
		@close="closeDialog"
		@confirm="depublishObjects()">
		<div class="depublish-step">
			<div class="mode-row">
				<div class="mode-row__mode">
					<span
						v-for="opt in modeOptions"
						:key="opt.id"
						class="mode-row__mode-sizer"
						aria-hidden="true"
						>{{ opt.label }}</span
					>
					<NcSelect
						v-model="selectedMode"
						:options="modeOptions"
						:clearable="false"
						:searchable="false"
						labelAttribute="label"
						:aria-label-combobox="t('opencatalogi', 'Depublishing mode')"
						:disabled="loading">
						<template #option="option">
							<span>{{ option.label }}</span>
						</template>
					</NcSelect>
				</div>
				<!--
					`@nextcloud/vue@9`'s NcDateTimePicker takes `modelValue` and emits
					ONLY `blur` / `update:modelValue` / `update:timezoneId`. The former
					`:value` prop and the `@input` / `@change` / `@update:value`
					listeners no longer exist, so the whole shotgun of handlers was
					dead. `:label` and `:disabled-date` are likewise not v9 props —
					the accessible name is `aria-label`, and the lower bound is
					enforced by `:min` (plus the active guard in `handleDateInput`).
				-->
				<NcDateTimePicker
					v-if="mode === 'later'"
					key="depublish-later-date"
					class="mode-row__date"
					:modelValue="depublishDateObj"
					:aria-label="t('opencatalogi', 'Depublication date')"
					:placeholder="t('opencatalogi', 'Depublication date')"
					type="date"
					:min="minDepublishDate"
					:clearable="false"
					@update:modelValue="handleDateInput" />
			</div>

			<SelectedObjectsList
				hideTitle
				subtitleAttribute="summary"
				:showRemove="true"
				:isDisabled="isObjectUnsupported"
				:disabledReason="unsupportedReason" />
		</div>

		<template #notes>
			<NcNoteCard type="info">
				{{ infoText }}
			</NcNoteCard>
			<NcNoteCard v-if="alreadyDepublishedCount > 0" type="warning">
				{{ alreadyDepublishedWarning }}
			</NcNoteCard>
			<NcNoteCard v-if="conceptCount > 0" type="warning">
				{{ conceptWarning }}
			</NcNoteCard>
			<NcNoteCard v-if="unscheduledCount > 0" type="warning">
				{{ unscheduledWarning }}
			</NcNoteCard>
			<NcNoteCard v-if="unsupportedCount > 0" type="warning">
				{{ unsupportedWarning }}
			</NcNoteCard>
		</template>

		<template #icon>
			<PublishOff :size="20" />
		</template>
	</MassObjectActionDialog>
</template>

<script>
import { NcDateTimePicker, NcNoteCard, NcSelect } from '@nextcloud/vue'
import PublishOff from 'vue-material-design-icons/PublishOff.vue'
import SelectedObjectsList from '../../components/SelectedObjectsList.vue'
import MassObjectActionDialog from './MassObjectActionDialog.vue'
import {
	depublishPatch,
	publicationDateFields,
	publicationWindowStatus,
	todayDate,
} from '../../services/publicationWindow.js'
import { objectStore } from '../../store/store.js'
import massObjectAction from './massObjectAction.js'

/**
 * @spec openspec/specs/generic-object-modals/spec.md
 */
export default {
	name: 'MassDepublishObjects',
	components: {
		MassObjectActionDialog,
		NcDateTimePicker,
		NcNoteCard,
		NcSelect,
		SelectedObjectsList,
		PublishOff,
	},

	mixins: [massObjectAction],

	data() {
		return {
			selectedMode: null,
			depublishDate: null,
		}
	},

	computed: {
		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		mode() {
			return this.selectedMode?.id || 'now'
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		today() {
			return todayDate()
		},

		/**
		 * The moment the dialog measures each publication's window at.
		 *
		 * @return {number} Now, in milliseconds.
		 * @spec openspec/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
		 */
		now() {
			return Date.now()
		},

		/**
		 * The date this depublish writes.
		 *
		 * @return {string} The date, YYYY-MM-DD.
		 * @spec openspec/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
		 */
		targetDate() {
			return this.mode === 'later' ? this.depublishDate : this.today
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		minDepublishDate() {
			const start = new Date()
			start.setHours(0, 0, 0, 0)
			return start
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		depublishDateObj() {
			if (!this.depublishDate) return null
			const [year, month, day] = this.depublishDate.split('-').map(Number)
			return new Date(year, month - 1, day)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		selectedObjects() {
			return objectStore.selectedObjects || []
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		alreadyDepublishedCount() {
			return this.countWithStatus('depublished')
		},

		/** @spec openspec/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004 */
		conceptCount() {
			return this.countWithStatus('concept')
		},

		/** @spec openspec/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004 */
		conceptWarning() {
			const count = this.conceptCount
			if (count === 1) {
				return t(
					'opencatalogi',
					'1 of the selected publications is a concept and will be skipped.',
				)
			}
			return t(
				'opencatalogi',
				'{count} of the selected publications are concepts and will be skipped.',
				{ count },
			)
		},

		/**
		 * How many scheduled publications this depublish takes back to concept,
		 * because the date does not fall after their publication date.
		 *
		 * @spec openspec/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
		 */
		unscheduledCount() {
			if (!this.targetDate) return 0
			return this.selectedObjects.filter((obj) => {
				const patch = depublishPatch(obj, this.targetDate, this.now)
				const fields = publicationDateFields(obj)
				return patch !== null && Object.hasOwn(patch, fields.publication)
			}).length
		},

		/** @spec openspec/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004 */
		unscheduledWarning() {
			const count = this.unscheduledCount
			if (count === 1) {
				return t(
					'opencatalogi',
					'1 of the selected publications is scheduled and goes back to concept: its publication date is cleared.',
				)
			}
			return t(
				'opencatalogi',
				'{count} of the selected publications are scheduled and go back to concept: their publication dates are cleared.',
				{ count },
			)
		},

		/**
		 * How many selected publications this depublish changes.
		 *
		 * @spec openspec/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
		 */
		depublishableCount() {
			return this.selectedObjects.filter(
				(obj) => depublishPatch(obj, this.today, this.now) !== null,
			).length
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		alreadyDepublishedWarning() {
			const count = this.alreadyDepublishedCount
			if (count === 1) {
				return t(
					'opencatalogi',
					'1 of the selected publications is already depublished and will be skipped. Its depublication date will not be changed.',
				)
			}
			return t(
				'opencatalogi',
				'{count} of the selected publications are already depublished and will be skipped. Their depublication dates will not be changed.',
				{ count },
			)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		unsupportedCount() {
			return this.selectedObjects.filter((obj) =>
				this.isObjectUnsupported(obj),
			).length
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		unsupportedWarning() {
			const count = this.unsupportedCount
			if (count === 1) {
				return t(
					'opencatalogi',
					'1 of the selected publications has a schema that does not support depublishing and will be skipped. Ask your IT manager for help.',
				)
			}
			return t(
				'opencatalogi',
				'{count} of the selected publications have schemas that do not support depublishing and will be skipped. Ask your IT manager for help.',
				{ count },
			)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		modeOptions() {
			return [
				{ id: 'now', label: t('opencatalogi', 'Depublish now') },
				{ id: 'later', label: t('opencatalogi', 'Depublish later') },
			]
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		dialogTitle() {
			const count = this.selectedObjects.length
			if (count === 1) {
				return t('opencatalogi', 'Depublish publication')
			}
			return t('opencatalogi', 'Depublish {count} publications', { count })
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		infoText() {
			if (this.mode === 'later') {
				return t(
					'opencatalogi',
					'The depublication date will be set to the chosen date. The publication date will remain unchanged.',
				)
			}
			return t(
				'opencatalogi',
				"Publications will be depublished with today's date. The publication date will remain unchanged.",
			)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		submitDisabled() {
			if (this.loading) return true
			if (this.selectedObjects.length === 0) return true
			if (this.mode === 'later' && !this.depublishDate) return true
			// Nothing to do if every selected item would be skipped.
			return this.depublishableCount === 0
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		successMessage() {
			const plural = this.originalSelectedCount > 1
			return plural
				? t('opencatalogi', 'Publications successfully depublished')
				: t('opencatalogi', 'Publication successfully depublished')
		},
	},

	/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
	mounted() {
		// The publication-date check reads the schema's properties: load the full schemas (the page boot reads summaries).
		objectStore.ensureFullSchemas?.()
		this.selectedMode = this.modeOptions[0]
	},

	methods: {
		/**
		 * How many selected publications whose schema has a depublication date
		 * stand at this status.
		 *
		 * @param {string} status The publication window status.
		 * @return {number} The count.
		 * @spec openspec/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
		 */
		countWithStatus(status) {
			return this.selectedObjects.filter(
				(obj) =>
					!this.isObjectUnsupported(obj)
					&& publicationWindowStatus(obj, this.now) === status,
			).length
		},

		/**
		 * Predicate passed to SelectedObjectsList: items whose schema has no
		 * depublication date (`depublicationDate` or `depublicatiedatum`) render
		 * at reduced opacity and are skipped during the depublish loop.
		 *
		 * @param {object} obj - The publication object.
		 * @return {boolean} true when the object will be skipped.
		 * @spec openspec/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
		 */
		isObjectUnsupported(obj) {
			return !publicationDateFields(obj).depublication
		},

		/**
		 * Tooltip text explaining why an unsupported item is greyed out.
		 *
		 * @return {string} The reason.
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		unsupportedReason() {
			return t(
				'opencatalogi',
				'This schema does not support depublishing. Ask your IT manager for help.',
			)
		},

		/**
		 * Predicate for NcDateTimePicker's :disabled-date prop. Returns true for any
		 * date strictly before `minDepublishDate` so the picker greys them out.
		 *
		 * @param {Date} date - A day passed by the picker
		 * @return {boolean} true if the date should be unselectable
		 */
		/**
		 * @param date
		 * @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2
		 */
		isDateBeforeMin(date) {
			if (!(date instanceof Date) || Number.isNaN(date.getTime())) return false
			const d = new Date(date)
			d.setHours(0, 0, 0, 0)
			return d.getTime() < this.minDepublishDate.getTime()
		},

		/**
		 * @param value
		 * @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2
		 */
		handleDateInput(value) {
			if (!value) {
				this.depublishDate = null
				return
			}
			const date = value instanceof Date ? value : new Date(value)
			if (Number.isNaN(date.getTime())) {
				this.depublishDate = null
				return
			}
			// Active guard: reject any date before the minimum regardless of what
			// the picker allowed through. submitDisabled then stays true because
			// depublishDate remains null.
			const dayStart = new Date(date)
			dayStart.setHours(0, 0, 0, 0)
			if (dayStart.getTime() < this.minDepublishDate.getTime()) {
				this.depublishDate = null
				return
			}
			const year = date.getFullYear()
			const month = String(date.getMonth() + 1).padStart(2, '0')
			const day = String(date.getDate()).padStart(2, '0')
			this.depublishDate = `${year}-${month}-${day}`
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-2 */
		async depublishObjects() {
			this.loading = true
			this.error = false

			const objectsToProcess = [...this.selectedObjects]
			const successful = []
			const failed = []

			for (const obj of objectsToProcess) {
				try {
					// Unsupported, concept and depublished items are left alone.
					const patch = depublishPatch(obj, this.targetDate, this.now)
					if (patch === null) {
						continue
					}

					const clone = Object.assign(
						JSON.parse(JSON.stringify(obj)),
						patch,
					)

					const register = clone['@self']?.register ?? clone.register
					const schema = clone['@self']?.schema ?? clone.schema

					await objectStore.saveObject(clone, { register, schema })
					successful.push(obj)
				} catch (err) {
					console.error('Error depublishing object:', err)
					failed.push({ object: obj, error: err })
				}
			}

			this.finishMassAction({ successful, failed }, (count) =>
				n(
					'opencatalogi',
					'Failed to depublish {count} object',
					'Failed to depublish {count} objects',
					count,
					{
						count,
					},
				),
			)

			this.loading = false
		},
	},
}
</script>

<style scoped>
.depublish-step {
	padding: 0;
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.mode-row {
	display: flex;
	align-items: flex-end;
	gap: 12px;
	flex-wrap: wrap;
}

.mode-row__mode {
	display: inline-grid;
	flex: 0 0 auto;
	min-width: 170px;
}

.mode-row__mode-sizer {
	grid-area: 1 / 1;
	visibility: hidden;
	pointer-events: none;
	white-space: nowrap;
	padding: 0 40px 0 8px;
	height: 0;
	overflow: hidden;
}

.mode-row__mode :deep(.v-select) {
	grid-area: 1 / 1;
	width: 100%;
}

.mode-row__date {
	flex: 0 0 auto;
}
</style>
