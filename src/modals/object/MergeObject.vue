<!--
  - SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<script setup>
import { navigationStore, objectStore } from '../../store/store.js'

import '../../css/json-highlight.css'
</script>

<template>
	<CnDialog
		:name="t('opencatalogi', 'Merge Objects')"
		size="large"
		@closing="closeModal">
		<!-- Register and Schema Information -->
		<div class="detail-grid">
			<div class="detail-item">
				<span class="detail-label">{{
					t('opencatalogi', 'Register:')
				}}</span>
				<span class="detail-value">{{ registerLabel }}</span>
			</div>
			<div class="detail-item">
				<span class="detail-label">{{ t('opencatalogi', 'Schema:') }}</span>
				<span class="detail-value">{{ schemaLabel }}</span>
			</div>
		</div>

		<!-- Information about merge restrictions (only show if not completed) -->
		<NcNoteCard v-if="step !== 3" type="info">
			{{
				t(
					'opencatalogi',
					'Objects can only be merged if they belong to the same register and schema. If you want to merge objects from different schemas or registers, you need to migrate them first.',
				)
			}}
		</NcNoteCard>

		<!-- Step 1: Select Target Object -->
		<div v-if="step === 1" class="merge-step step-1">
			<h3 class="step-title">
				{{ t('opencatalogi', 'Select Target Object') }}
			</h3>
			<p>
				{{
					t('opencatalogi', 'Select the object to merge {name} into:', {
						name:
							sourceObject?.['@self']?.name
							|| sourceObject?.name
							|| sourceObject?.['@self']?.title
							|| sourceObject?.['@self']?.id,
					})
				}}
			</p>

			<div class="search-container">
				<NcTextField
					v-model="searchTerm"
					:label="t('opencatalogi', 'Search objects')"
					:placeholder="t('opencatalogi', 'Type to search for objects...')"
					@update:modelValue="searchObjects" />
			</div>

			<div v-if="loading" class="loading-container">
				<NcLoadingIcon :size="32" />
				<p>{{ t('opencatalogi', 'Loading objects...') }}</p>
			</div>

			<div v-else-if="availableObjects.length" class="object-list">
				<div
					v-for="obj in availableObjects"
					:key="obj['@self'].id"
					class="object-item table-row-selectable"
					:class="{
						'table-row-selected':
							selectedTargetObject?.['@self']?.id === obj['@self'].id,
					}"
					role="button"
					tabindex="0"
					:aria-pressed="
						selectedTargetObject?.['@self']?.id === obj['@self'].id
					"
					@click="selectTargetObject(obj)"
					@keydown.enter="selectTargetObject(obj)"
					@keydown.space.prevent="selectTargetObject(obj)">
					<div class="object-info">
						<strong>{{
							obj['@self']?.name
							|| obj.name
							|| obj.title
							|| obj['@self']?.title
							|| obj['@self']?.id
						}}</strong>
						<p class="object-id">ID: {{ obj['@self'].id }}</p>
					</div>
				</div>
			</div>

			<NcEmptyContent
				v-else-if="!loading"
				:name="t('opencatalogi', 'No objects found')">
				<template #description>
					{{
						searchTerm
							? t(
									'opencatalogi',
									'No objects match your search criteria',
								)
							: t('opencatalogi', 'No objects available for merging')
					}}
				</template>
			</NcEmptyContent>
		</div>

		<!-- Step 2: Merge Configuration -->
		<div v-if="step === 2" class="merge-step">
			<h3>{{ t('opencatalogi', 'Configure Merge') }}</h3>
			<p>
				{{
					t('opencatalogi', 'Merging {source} into {target}', {
						source:
							sourceObject?.['@self']?.name
							|| sourceObject?.name
							|| sourceObject?.['@self']?.title
							|| sourceObject?.['@self']?.id,
						target:
							selectedTargetObject?.['@self']?.name
							|| selectedTargetObject?.name
							|| selectedTargetObject?.['@self']?.title
							|| selectedTargetObject?.['@self']?.id,
					})
				}}
			</p>

			<!-- Property Comparison Table -->
			<div class="merge-table-container">
				<table class="merge-table">
					<thead>
						<tr>
							<th scope="col">{{ t('opencatalogi', 'Property') }}</th>
							<th scope="col">{{ t('opencatalogi', 'Source') }}</th>
							<th scope="col">{{ t('opencatalogi', 'Target') }}</th>
							<th scope="col">
								{{ t('opencatalogi', 'Result Value') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="property in mergeableProperties" :key="property">
							<td class="property-name">
								{{ property }}
							</td>
							<td
								class="source-value"
								:title="displayValue(sourceObject[property], 1000)">
								{{ displayValue(sourceObject[property], 40) }}
							</td>
							<td
								class="target-value"
								:title="
									displayValue(
										selectedTargetObject[property],
										1000,
									)
								">
								{{
									displayValue(selectedTargetObject[property], 40)
								}}
							</td>
							<td class="merge-target">
								<template v-if="property === 'id'">
									<span class="fixed-value"
										>{{ selectedTargetObject[property] }}
										{{ t('opencatalogi', '(Target ID)') }}</span
									>
								</template>
								<template v-else>
									<NcSelect
										v-model="propertySelections[property]"
										:options="getMergeOptions(property)"
										label="label"
										trackBy="value"
										:inputLabel="
											t('opencatalogi', 'Merge value')
										"
										:placeholder="
											t(
												'opencatalogi',
												'Choose value for {property}',
												{ property },
											)
										"
										@update:modelValue="
											onPropertySelectionChange(
												property,
												$event,
											)
										" />
									<NcTextField
										v-if="mergedData[property] === 'custom'"
										v-model="customValues[property]"
										:label="
											t(
												'opencatalogi',
												'Custom value for {property}',
												{ property },
											)
										"
										:placeholder="
											t(
												'opencatalogi',
												'Enter custom value for {property}',
												{ property },
											)
										"
										class="custom-input" />
								</template>
							</td>
						</tr>
					</tbody>
				</table>
			</div>

			<!-- File Handling Options -->
			<div class="options-section">
				<h4>
					{{
						t(
							'opencatalogi',
							'Files attached to source object: ({count})',
							{ count: sourceFiles.length },
						)
					}}
				</h4>

				<div class="radio-options">
					<NcCheckboxRadioSwitch
						v-model="fileAction"
						value="transfer"
						name="fileAction"
						type="radio">
						{{ t('opencatalogi', "Transfer to target object's folder") }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						v-model="fileAction"
						value="delete"
						name="fileAction"
						type="radio">
						{{ t('opencatalogi', 'Delete files') }}
					</NcCheckboxRadioSwitch>
				</div>

				<div class="table-toggle">
					<NcButton variant="tertiary" @click="toggleFileList">
						{{
							showFileList
								? t('opencatalogi', 'Hide Files')
								: t('opencatalogi', 'View Files')
						}}
						<template #icon>
							<ChevronUp v-if="showFileList" :size="20" />
							<ChevronDown v-else :size="20" />
						</template>
					</NcButton>
				</div>

				<div v-if="showFileList && sourceFiles.length" class="file-list">
					<table class="file-table">
						<thead>
							<tr>
								<th scope="col">
									{{ t('opencatalogi', 'Filename') }}
								</th>
								<th scope="col">{{ t('opencatalogi', 'Size') }}</th>
								<th scope="col">{{ t('opencatalogi', 'Type') }}</th>
							</tr>
						</thead>
						<tbody>
							<tr
								v-for="file in sourceFiles"
								:key="file.name || file.filename">
								<td :title="file.name || file.filename">
									{{
										truncateText(file.name || file.filename, 40)
									}}
								</td>
								<td>{{ formatFileSize(file.size) }}</td>
								<td>
									{{ getFileType(file.name || file.filename) }}
								</td>
							</tr>
						</tbody>
					</table>
				</div>

				<div
					v-else-if="showFileList && !sourceFiles.length"
					class="no-files">
					<p>
						{{ t('opencatalogi', 'No files attached to source object') }}
					</p>
				</div>
			</div>

			<!-- Relation Handling Options -->
			<div class="options-section">
				<h4>
					{{
						t('opencatalogi', 'Relations to source object: ({count})', {
							count: sourceRelations.length,
						})
					}}
				</h4>

				<div class="radio-options">
					<NcCheckboxRadioSwitch
						v-model="relationAction"
						value="transfer"
						name="relationAction"
						type="radio">
						{{ t('opencatalogi', 'Transfer to target object') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						v-model="relationAction"
						value="drop"
						name="relationAction"
						type="radio">
						{{ t('opencatalogi', 'Drop relations') }}
					</NcCheckboxRadioSwitch>
				</div>

				<div class="table-toggle">
					<NcButton variant="tertiary" @click="toggleRelationList">
						{{
							showRelationList
								? t('opencatalogi', 'Hide Relations')
								: t('opencatalogi', 'View Relations')
						}}
						<template #icon>
							<ChevronUp v-if="showRelationList" :size="20" />
							<ChevronDown v-else :size="20" />
						</template>
					</NcButton>
				</div>

				<div
					v-if="showRelationList && sourceRelations.length"
					class="relation-list">
					<table class="relation-table">
						<thead>
							<tr>
								<th scope="col">
									{{ t('opencatalogi', 'Related Object') }}
								</th>
								<th scope="col">
									{{ t('opencatalogi', 'Relation Type') }}
								</th>
								<th scope="col">
									{{ t('opencatalogi', 'Register/Schema') }}
								</th>
							</tr>
						</thead>
						<tbody>
							<tr
								v-for="relation in sourceRelations"
								:key="relation.id">
								<td
									:title="
										relation.title
										|| relation.name
										|| relation.id
									">
									{{
										truncateText(
											relation.title
												|| relation.name
												|| relation.id,
											40,
										)
									}}
								</td>
								<td>
									{{
										relation.relationType
										|| t('opencatalogi', 'Related')
									}}
								</td>
								<td
									:title="
										(relation.register || 'N/A')
										+ ' / '
										+ (relation.schema || 'N/A')
									">
									{{
										truncateText(
											(relation.register || 'N/A')
												+ ' / '
												+ (relation.schema || 'N/A'),
											30,
										)
									}}
								</td>
							</tr>
						</tbody>
					</table>
				</div>

				<div
					v-else-if="showRelationList && !sourceRelations.length"
					class="no-relations">
					<p>{{ t('opencatalogi', 'No relations to source object') }}</p>
				</div>
			</div>
		</div>

		<!-- Step 3: Merge Report -->
		<div v-if="step === 3" class="merge-step">
			<h3 class="report-title">
				{{ t('opencatalogi', 'Merge Report') }}
			</h3>

			<NcNoteCard v-if="mergeResult?.success" type="success">
				<p>{{ t('opencatalogi', 'Objects successfully merged!') }}</p>
			</NcNoteCard>
			<NcNoteCard v-if="mergeResult && !mergeResult.success" type="error">
				<p>
					{{
						t(
							'opencatalogi',
							'Merge failed. Please check the details below.',
						)
					}}
				</p>
			</NcNoteCard>

			<div v-if="mergeResult" class="merge-report">
				<!-- Object Information -->
				<div class="report-section">
					<h4>{{ t('opencatalogi', 'Merge Summary') }}</h4>
					<div class="object-info">
						<div class="object-detail">
							<strong>{{
								t('opencatalogi', 'Target Object (Result):')
							}}</strong>
							<div class="object-meta">
								<span class="object-id"
									>ID:
									{{
										selectedTargetObject?.['@self']?.id
										|| selectedTargetObject?.id
									}}</span
								>
								<span class="object-title">{{
									selectedTargetObject?.['@self']?.name
									|| selectedTargetObject?.name
									|| selectedTargetObject?.['@self']?.title
									|| selectedTargetObject?.title
									|| t('opencatalogi', 'Untitled')
								}}</span>
							</div>
						</div>
						<div class="object-detail">
							<strong>{{
								t('opencatalogi', 'Source Object:')
							}}</strong>
							<div class="object-meta">
								<span class="object-id"
									>ID:
									{{
										sourceObject?.['@self']?.id
										|| sourceObject?.id
									}}</span
								>
								<span class="object-title">{{
									sourceObject?.['@self']?.name
									|| sourceObject?.name
									|| sourceObject?.['@self']?.title
									|| sourceObject?.title
									|| t('opencatalogi', 'Untitled')
								}}</span>
								<span class="object-status deleted">{{
									t('opencatalogi', 'Status: Deleted')
								}}</span>
							</div>
						</div>
					</div>
				</div>
				<!-- Statistics -->
				<div class="report-section">
					<h4>{{ t('opencatalogi', 'Statistics') }}</h4>
					<ul>
						<li
							v-for="(line, index) in mergeStatisticLines"
							:key="index">
							{{ line }}
						</li>
					</ul>
				</div>

				<!-- Changed Properties -->
				<div
					v-if="mergeResult.actions?.properties?.length"
					class="report-section">
					<h4>{{ t('opencatalogi', 'Changed Properties') }}</h4>
					<table class="report-table">
						<thead>
							<tr>
								<th scope="col">
									{{ t('opencatalogi', 'Property') }}
								</th>
								<th scope="col">
									{{ t('opencatalogi', 'Old Value') }}
								</th>
								<th scope="col">
									{{ t('opencatalogi', 'New Value') }}
								</th>
							</tr>
						</thead>
						<tbody>
							<tr
								v-for="change in mergeResult.actions.properties"
								:key="change.property">
								<td>{{ change.property }}</td>
								<td>{{ displayValue(change.oldValue) }}</td>
								<td>{{ displayValue(change.newValue) }}</td>
							</tr>
						</tbody>
					</table>
				</div>

				<!-- File Actions -->
				<div
					v-if="mergeResult.actions?.files?.length"
					class="report-section">
					<h4>{{ t('opencatalogi', 'File Actions') }}</h4>
					<ul>
						<li
							v-for="fileActionItem in mergeResult.actions.files"
							:key="fileActionItem.name">
							{{ fileActionItem.name }}: {{ fileActionItem.action }}
							<span v-if="!fileActionItem.success" class="error-text">
								{{
									t('opencatalogi', '(Failed: {error})', {
										error: fileActionItem.error,
									})
								}}</span
							>
						</li>
					</ul>
				</div>

				<!-- Warnings -->
				<div v-if="mergeResult.warnings?.length" class="report-section">
					<h4>{{ t('opencatalogi', 'Warnings') }}</h4>
					<ul>
						<li
							v-for="warning in mergeResult.warnings"
							:key="warning"
							class="warning-text">
							{{ warning }}
						</li>
					</ul>
				</div>

				<!-- Errors -->
				<div v-if="mergeResult.errors?.length" class="report-section">
					<h4>{{ t('opencatalogi', 'Errors') }}</h4>
					<ul>
						<li
							v-for="error in mergeResult.errors"
							:key="error"
							class="error-text">
							{{ error }}
						</li>
					</ul>
				</div>
			</div>
		</div>

		<template #actions>
			<NcButton @click="closeModal">
				<template #icon>
					<Cancel :size="20" />
				</template>
				{{
					step === 3
						? t('opencatalogi', 'Close')
						: t('opencatalogi', 'Cancel')
				}}
			</NcButton>

			<NcButton
				v-if="step === 3 && mergeResult?.success"
				variant="secondary"
				@click="viewMergedObject">
				<template #icon>
					<Eye :size="20" />
				</template>
				{{ t('opencatalogi', 'View Object') }}
			</NcButton>

			<NcButton
				v-if="step === 1"
				:disabled="!selectedTargetObject"
				variant="primary"
				@click="nextStep">
				<template #icon>
					<ArrowRight :size="20" />
				</template>
				{{ t('opencatalogi', 'Next') }}
			</NcButton>

			<NcButton v-if="step === 2" variant="secondary" @click="previousStep">
				<template #icon>
					<ArrowLeft :size="20" />
				</template>
				{{ t('opencatalogi', 'Back') }}
			</NcButton>

			<NcButton
				v-if="step === 2"
				:disabled="loading || !canMerge"
				variant="primary"
				@click="performMerge">
				<template #icon>
					<NcLoadingIcon v-if="loading" :size="20" />
					<Merge v-else :size="20" />
				</template>
				{{ t('opencatalogi', 'Merge Objects') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcEmptyContent,
	NcLoadingIcon,
	NcNoteCard,
	NcSelect,
	NcTextField,
} from '@nextcloud/vue'
import ArrowLeft from 'vue-material-design-icons/ArrowLeft.vue'
import ArrowRight from 'vue-material-design-icons/ArrowRight.vue'
// Icons
import Cancel from 'vue-material-design-icons/Cancel.vue'
import ChevronDown from 'vue-material-design-icons/ChevronDown.vue'
import ChevronUp from 'vue-material-design-icons/ChevronUp.vue'
import Eye from 'vue-material-design-icons/Eye.vue'
import Merge from 'vue-material-design-icons/Merge.vue'

/**
 * Whether a merge side holds a value: not undefined, null or empty.
 *
 * @param {*} value - The value
 * @return {boolean} True when it holds a value
 */
function hasMergeValue(value) {
	return value !== undefined && value !== null && value !== ''
}

/**
 * Whether a chosen value is a dropdown option object with a value.
 *
 * @param {*} value - The chosen value
 * @return {boolean} True for an option object
 */
function isOptionObject(value) {
	return Boolean(value && typeof value === 'object' && value.value !== undefined)
}

/**
 * The default merge value of a property: the target's value when it has
 * one, else the source's, else undefined (the caller picks 'custom').
 *
 * @param {*} targetValue - The target's value
 * @param {*} sourceValue - The source's value
 * @return {*} The default value
 */
function defaultMergeValue(targetValue, sourceValue) {
	// Always store the actual value, never the option object
	if (hasMergeValue(targetValue)) return targetValue
	if (hasMergeValue(sourceValue)) return sourceValue
	return undefined
}

/**
 * @spec openspec/specs/generic-object-modals/spec.md
 */
export default {
	name: 'MergeObject',
	components: {
		NcButton,
		CnDialog,
		NcTextField,
		NcCheckboxRadioSwitch,
		NcEmptyContent,
		NcLoadingIcon,
		NcNoteCard,
		NcSelect,
		Cancel,
		ArrowRight,
		ArrowLeft,
		Merge,
		Eye,
		ChevronDown,
		ChevronUp,
	},

	data() {
		return {
			step: 1, // 1: select target, 2: configure merge, 3: report
			/** The source handed over by the list's Merge action. */
			mergeSource: null,
			loading: false,
			searchTerm: '',
			availableObjects: [],
			selectedTargetObject: null,
			mergedData: {},
			customValues: {},
			propertySelections: {}, // Intermediate values for NcSelect v-model
			fileAction: 'transfer',
			relationAction: 'transfer',
			mergeResult: null,
			showFileList: true,
			showRelationList: true,
			sourceFiles: [],
			sourceRelations: [],
		}
	},

	computed: {
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6 */
		sourceObject() {
			return this.mergeSource ?? objectStore.objectItem ?? null
		},

		/**
		 * The Statistics lines of the merge report; a counter the result
		 * leaves out counts as 0.
		 *
		 * @return {Array<string>} The lines.
		 */
		mergeStatisticLines() {
			const count = (key) => this.mergeResult.statistics?.[key] || 0
			return [
				t('opencatalogi', 'Properties changed: {count}', {
					count: count('propertiesChanged'),
				}),
				t('opencatalogi', 'Files transferred: {count}', {
					count: count('filesTransferred'),
				}),
				t('opencatalogi', 'Files deleted: {count}', {
					count: count('filesDeleted'),
				}),
				t('opencatalogi', 'Relations transferred: {count}', {
					count: count('relationsTransferred'),
				}),
				t('opencatalogi', 'Relations dropped: {count}', {
					count: count('relationsDropped'),
				}),
				t('opencatalogi', 'References updated: {count}', {
					count: count('referencesUpdated'),
				}),
			]
		},

		/**
		 * The source's register and schema ids, the pair both objects share.
		 *
		 * @spec openspec/changes/archive/2026-11-24-publications-merge-and-migrate/specs/publication-merge-and-migration/spec.md#requirement-two-selected-publications-can-be-merged-from-the-list-req-pmm-001
		 */
		sourcePair() {
			const self = this.sourceObject?.['@self'] || {}
			const id = (value) =>
				value && typeof value === 'object' ? value.id : value
			return { register: id(self.register), schema: id(self.schema) }
		},

		/** @spec openspec/changes/archive/2026-11-24-publications-merge-and-migrate/specs/publication-merge-and-migration/spec.md#requirement-two-selected-publications-can-be-merged-from-the-list-req-pmm-001 */
		registerLabel() {
			const { register } = this.sourcePair
			const known = (objectStore.availableRegisters || []).find(
				(item) => String(item.id) === String(register),
			)
			return known?.title || register || ''
		},

		/** @spec openspec/changes/archive/2026-11-24-publications-merge-and-migrate/specs/publication-merge-and-migration/spec.md#requirement-two-selected-publications-can-be-merged-from-the-list-req-pmm-001 */
		schemaLabel() {
			const { schema } = this.sourcePair
			const known = (objectStore.availableSchemas || []).find(
				(item) => String(item.id) === String(schema),
			)
			return known?.title || schema || ''
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6 */
		mergeableProperties() {
			if (!this.sourceObject || !this.selectedTargetObject) {
				return []
			}

			const sourceProps = Object.keys(this.sourceObject).filter(
				(key) => !key.startsWith('@') && !key.startsWith('_'),
			)
			const targetProps = Object.keys(this.selectedTargetObject).filter(
				(key) => !key.startsWith('@') && !key.startsWith('_'),
			)

			return [...new Set([...sourceProps, ...targetProps])]
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6 */
		canMerge() {
			return Object.keys(this.mergedData).length > 0
		},
	},

	mounted() {
		this.initializeMerge()
	},

	methods: {
		/**
		 * Read what the list handed over: the source, and the target with the
		 * step to start at. Without a target the dialog starts at step 1.
		 *
		 * @spec openspec/changes/archive/2026-11-24-publications-merge-and-migrate/specs/publication-merge-and-migration/spec.md#requirement-two-selected-publications-can-be-merged-from-the-list-req-pmm-001
		 */
		initializeMerge() {
			const transfer = navigationStore.getTransferData?.() || {}
			this.mergeSource = transfer.mergeSource ?? null
			if (!this.sourceObject) {
				this.closeModal()
				return
			}
			this.loadSourceData()
			if (transfer.mergeTarget) {
				this.takeHandedOverTarget(transfer)
			}
			this.searchObjects()
		},

		/**
		 * Select the handed-over target, and go straight to "Configure merge"
		 * when the list asked for step 2.
		 *
		 * @param {{mergeTarget: object, startStep?: number}} transfer What the list handed over.
		 * @return {void}
		 */
		takeHandedOverTarget(transfer) {
			this.selectedTargetObject = transfer.mergeTarget
			if (transfer.startStep === 2) {
				this.step = 2
				this.initializeMergeData()
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6 */
		async searchObjects() {
			const { register, schema } = this.sourcePair
			if (!register || !schema) {
				return
			}

			this.loading = true
			try {
				this.availableObjects = await this.fetchMergeCandidates({
					register,
					schema,
				})
			} catch (error) {
				console.error('Error searching objects:', error)
				this.availableObjects = []
			} finally {
				this.loading = false
			}
		},

		/**
		 * The objects of the source's register and schema that match the search
		 * term, the source itself left out.
		 *
		 * @param {{register: string|number, schema: string|number}} pair The register and schema.
		 * @return {Promise<Array<object>>} The candidate targets.
		 */
		async fetchMergeCandidates(pair) {
			const { data } = await axios.get(
				generateUrl(
					'/apps/openregister/api/objects/{register}/{schema}',
					pair,
				),
				{ params: { _search: this.searchTerm } },
			)

			// Filter out the source object
			return data.results.filter(
				(obj) => obj['@self'].id !== this.sourceObject['@self'].id,
			)
		},

		/**
		 * @param obj
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6
		 */
		selectTargetObject(obj) {
			this.selectedTargetObject = obj
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6 */
		nextStep() {
			if (this.step === 1 && this.selectedTargetObject) {
				this.step = 2
				this.initializeMergeData()
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6 */
		previousStep() {
			if (this.step === 2) {
				this.step = 1
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6 */
		initializeMergeData() {
			// Initialize merge data with default values
			this.mergedData = {}
			this.customValues = {}
			this.propertySelections = {}

			this.mergeableProperties.forEach((property) => {
				this.initializeMergeProperty(property)
			})

			// eslint-disable-next-line no-console
			console.log('Initial mergedData after setup:', this.mergedData)
			// eslint-disable-next-line no-console
			console.log(
				'Initial propertySelections after setup:',
				this.propertySelections,
			)
		},

		/**
		 * Set one property's default merge value and dropdown selection. The
		 * id always takes the target's value.
		 *
		 * @param {string} property - The property
		 * @return {void}
		 */
		initializeMergeProperty(property) {
			if (property === 'id') {
				// ID always uses target value
				this.mergedData[property] = this.selectedTargetObject[property]
				return
			}

			let selectedValue = defaultMergeValue(
				this.selectedTargetObject[property],
				this.sourceObject[property],
			)
			if (selectedValue === undefined) {
				selectedValue = 'custom'
				this.customValues[property] = ''
			}

			this.mergedData[property] = selectedValue

			// Set up the selection object for the dropdown
			const options = this.getMergeOptions(property)
			this.propertySelections[property] =
				options.find((opt) => opt.value === selectedValue) || null
		},

		/**
		 * @param property
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6
		 */
		getMergeOptions(property) {
			const options = []
			const sourceValue = this.sourceObject[property]
			const targetValue = this.selectedTargetObject[property]

			if (hasMergeValue(sourceValue)) {
				options.push({
					label: `From Source: ${this.displayValue(sourceValue)}`,
					value: sourceValue,
				})
			}

			if (hasMergeValue(targetValue)) {
				options.push({
					label: `From Target: ${this.displayValue(targetValue)}`,
					value: targetValue,
				})
			}

			// Always add the custom option
			options.push({
				label: 'Other/Custom',
				value: 'custom',
			})

			return options
		},

		/**
		 * @param property
		 * @param selectedOption
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6
		 */
		onPropertySelectionChange(property, selectedOption) {
			// eslint-disable-next-line no-console
			console.log('Property selection change:', property, selectedOption)
			if (selectedOption && selectedOption.value !== undefined) {
				// Always store the actual value, never the option object
				this.mergedData[property] = selectedOption.value
				this.propertySelections[property] = selectedOption
				// eslint-disable-next-line no-console
				console.log(
					'Set mergedData[' + property + '] to:',
					selectedOption.value,
				)

				// Clear custom value if switching away from custom
				if (selectedOption.value !== 'custom') {
					this.customValues[property] = ''
				}
			}
		},

		/**
		 * @param value
		 * @param maxLength
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6
		 */
		displayValue(value, maxLength = 100) {
			if (value === null || value === undefined) {
				return 'N/A'
			}

			const displayText = this.toDisplayText(value)

			// Truncate if too long
			if (displayText.length > maxLength) {
				return displayText.substring(0, maxLength) + '...'
			}

			return displayText
		},

		/**
		 * A merge value as text: objects as indented JSON, anything else as a string.
		 *
		 * @param {unknown} value The value, not null or undefined.
		 * @return {string} The text.
		 */
		toDisplayText(value) {
			if (typeof value === 'object') {
				return JSON.stringify(value, null, 2)
			}
			return String(value)
		},

		/**
		 * @param text
		 * @param maxLength
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6
		 */
		truncateText(text, maxLength) {
			if (!text) return ''
			if (text.length <= maxLength) return text
			return text.substring(0, maxLength) + '...'
		},

		/** @spec openspec/changes/archive/2026-11-24-publications-merge-and-migrate/specs/publication-merge-and-migration/spec.md#requirement-two-selected-publications-can-be-merged-from-the-list-req-pmm-001 */
		async performMerge() {
			if (!this.canMerge) {
				return
			}

			this.loading = true
			try {
				const finalMergedData = this.resolvedMergedData()
				const result = await this.postMerge(finalMergedData)

				this.mergeResult = result.data
				this.step = 3
			} catch (error) {
				console.error('Error performing merge:', error)
				this.mergeResult = {
					success: false,
					errors: [error.message || 'An error occurred during merge'],
				}
				this.step = 3
			} finally {
				this.loading = false
			}
		},

		/**
		 * The merged data to send: every chosen value with custom values
		 * filled in and option objects unwrapped, without any id.
		 *
		 * @return {object} The merged data
		 */
		resolvedMergedData() {
			const finalMergedData = {}
			// eslint-disable-next-line no-console
			console.log('Raw mergedData before processing:', this.mergedData)

			Object.keys(this.mergedData).forEach((property) => {
				// Skip any ID-related properties
				if (property === 'id' || property === '@self') {
					return
				}
				finalMergedData[property] = this.resolvedMergeValue(property)
			})

			// eslint-disable-next-line no-console
			console.log('Final merged data to send:', finalMergedData)
			return finalMergedData
		},

		/**
		 * One property's value to send: the custom value, the value of an
		 * option object, or the chosen value itself.
		 *
		 * @param {string} property - The property
		 * @return {*} The value
		 */
		resolvedMergeValue(property) {
			if (this.mergedData[property] === 'custom') {
				return this.customValues[property] || ''
			}

			// Ensure we extract the actual value if it's an object with label/value structure
			const value = this.mergedData[property]
			if (isOptionObject(value)) {
				// eslint-disable-next-line no-console
				console.log(
					'Extracting value from object for',
					property,
					':',
					value.value,
				)
				return value.value
			}
			return value
		},

		/**
		 * POST the merge of the source into the selected target.
		 *
		 * @param {object} finalMergedData - The merged data
		 * @return {Promise<object>} The response
		 */
		postMerge(finalMergedData) {
			const { register, schema } = this.sourcePair
			return axios.post(
				generateUrl(
					'/apps/openregister/api/objects/{register}/{schema}/{id}/merge',
					{ register, schema, id: this.sourceObject['@self'].id },
				),
				{
					target: this.selectedTargetObject['@self'].id,
					object: finalMergedData,
					fileAction: this.fileAction,
					relationAction: this.relationAction,
				},
			)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6 */
		viewMergedObject() {
			// Navigate to the merged object in view mode
			if (this.selectedTargetObject) {
				objectStore.setObjectItem(this.selectedTargetObject)
				navigationStore.setModal('viewObject')
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6 */
		toggleFileList() {
			this.showFileList = !this.showFileList
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6 */
		toggleRelationList() {
			this.showRelationList = !this.showRelationList
		},

		/**
		 * @param bytes
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6
		 */
		formatFileSize(bytes) {
			if (!bytes) return 'N/A'
			const sizes = ['Bytes', 'KB', 'MB', 'GB']
			const i = Math.floor(Math.log(bytes) / Math.log(1024))
			return (
				Math.round((bytes / Math.pow(1024, i)) * 100) / 100 + ' ' + sizes[i]
			)
		},

		/**
		 * @param filename
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6
		 */
		getFileType(filename) {
			if (!filename) return 'Unknown'
			const ext = filename.split('.').pop()?.toLowerCase()
			return knownFileType(ext) || ext?.toUpperCase() || 'Unknown'
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6 */
		async loadSourceData() {
			// Load files and relations for the source object
			if (!this.sourceObject) return

			try {
				// Load files - check if sourceObject has attachments property
				this.sourceFiles = attachmentsOf(this.sourceObject)

				// Load relations - this would need to be implemented based on your API
				// For now, we'll use a placeholder
				this.sourceRelations = []
			} catch (error) {
				console.error('Error loading source data:', error)
				this.sourceFiles = []
				this.sourceRelations = []
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-6 */
		closeModal() {
			navigationStore.setModal(false)
		},
	},
}

/**
 * The label of a known file extension.
 *
 * @param {string|undefined} ext The lower-case extension.
 * @return {string|undefined} The label, when the extension is known.
 */
function knownFileType(ext) {
	return {
		pdf: 'PDF',
		doc: 'Word',
		docx: 'Word',
		xls: 'Excel',
		xlsx: 'Excel',
		ppt: 'PowerPoint',
		pptx: 'PowerPoint',
		txt: 'Text',
		jpg: 'Image',
		jpeg: 'Image',
		png: 'Image',
		gif: 'Image',
		zip: 'Archive',
		rar: 'Archive',
	}[ext]
}

/**
 * An object's attachments when it has a list of them, else none.
 *
 * @param {object} object The object.
 * @return {Array<object>} The attachments.
 */
function attachmentsOf(object) {
	return object.attachments && Array.isArray(object.attachments)
		? object.attachments
		: []
}
</script>

<style scoped>
.merge-step {
	padding: 0;
}

.step-1 {
	padding-top: 0 !important;
}

.step-title {
	margin-top: 0 !important;
	margin-bottom: 16px;
	color: var(--color-main-text);
}

.report-title {
	margin-top: 0 !important;
	margin-bottom: 16px;
	color: var(--color-main-text);
}

.merge-step h3 {
	margin-bottom: 16px;
	color: var(--color-main-text);
}

.search-container {
	margin-bottom: 20px;
}

.loading-container {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 16px;
	padding: 40px;
}

.object-list {
	max-height: 400px;
	overflow-y: auto;
	border: 1px solid var(--color-border);
	border-radius: 4px;
}

.object-item {
	padding: 12px;
	border-bottom: 1px solid var(--color-border);
	cursor: pointer;
	transition: background-color 0.2s;
}

/* WCAG 2.3.3. This transition is purely decorative hover feedback — the
   selected state is also carried by .table-row-selected and aria-pressed, so
   removing the animation loses no information. */
@media (prefers-reduced-motion: reduce) {
	.object-item {
		transition: none;
	}
}

.object-item:last-child {
	border-bottom: none;
}

.object-info strong {
	display: block;
	margin-bottom: 4px;
	color: var(--color-main-text);
}

.object-id {
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
	font-family: monospace;
	margin: 0;
}

.merge-table-container {
	margin: 20px 0;
	border: 1px solid var(--color-border);
	border-radius: 4px;
	overflow-x: auto;
}

.merge-table {
	width: 100%;
	border-collapse: collapse;
	table-layout: fixed;
}

.merge-table th,
.merge-table td {
	padding: 12px;
	text-align: start;
	border-bottom: 1px solid var(--color-border);
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.merge-table th {
	background-color: var(--color-background-dark);
	font-weight: bold;
	color: var(--color-main-text);
}

.property-name {
	font-weight: bold;
	color: var(--color-main-text);
	width: 15%;
	min-width: 120px;
}

.source-value,
.target-value {
	background-color: var(--color-background-hover);
	font-family: monospace;
	font-size: 0.9em;
	width: 25%;
	max-width: 200px;
	cursor: help;
}

.merge-target {
	width: 35%;
	min-width: 200px;
}

.fixed-value {
	color: var(--color-text-maxcontrast);
	font-style: italic;
}

.custom-input {
	margin-top: 8px;
}

.options-section {
	margin: 20px 0;
	padding: 16px;
	background-color: var(--color-background-hover);
	border-radius: 4px;
}

.options-section h4 {
	margin-bottom: 12px;
	color: var(--color-main-text);
}

.radio-options {
	margin-bottom: 16px;
}

.table-toggle {
	margin-bottom: 12px;
	display: flex;
	justify-content: flex-start;
}

.file-list,
.relation-list {
	margin: 12px 0;
	max-height: 300px;
	overflow-y: auto;
	border: 1px solid var(--color-border);
	border-radius: 4px;
}

.file-table,
.relation-table {
	width: 100%;
	border-collapse: collapse;
	table-layout: fixed;
}

.file-table th,
.file-table td,
.relation-table th,
.relation-table td {
	padding: 8px 12px;
	text-align: start;
	border-bottom: 1px solid var(--color-border);
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.file-table th:nth-child(1),
.file-table td:nth-child(1) {
	width: 60%;
}

.file-table th:nth-child(2),
.file-table td:nth-child(2) {
	width: 20%;
}

.file-table th:nth-child(3),
.file-table td:nth-child(3) {
	width: 20%;
}

.relation-table th:nth-child(1),
.relation-table td:nth-child(1) {
	width: 50%;
}

.relation-table th:nth-child(2),
.relation-table td:nth-child(2) {
	width: 25%;
}

.relation-table th:nth-child(3),
.relation-table td:nth-child(3) {
	width: 25%;
}

.file-table th,
.relation-table th {
	background-color: var(--color-background-dark);
	font-weight: bold;
	position: sticky;
	top: 0;
	z-index: 1;
}

.file-table tbody tr:hover,
.relation-table tbody tr:hover {
	background-color: var(--color-background-hover);
}

.no-files,
.no-relations {
	padding: 20px;
	text-align: center;
	color: var(--color-text-maxcontrast);
	font-style: italic;
}

.merge-report {
	margin-top: 16px;
}

.report-section {
	margin-bottom: 20px;
	padding: 16px;
	background-color: var(--color-background-hover);
	border-radius: 4px;
}

.object-info {
	display: flex;
	flex-direction: column;
	gap: 16px;
}

.object-detail {
	padding: 12px;
	background-color: var(--color-background-dark);
	border-radius: 4px;
}

.object-meta {
	display: flex;
	flex-direction: column;
	gap: 4px;
	margin-top: 8px;
}

.object-title {
	color: var(--color-main-text);
	font-weight: 500;
}

.object-status {
	font-size: 0.9em;
	font-weight: bold;
}

.object-status.deleted {
	color: var(--color-error);
}

.report-section h4 {
	margin-bottom: 12px;
	color: var(--color-main-text);
}

.report-section ul {
	margin: 0;
	padding-inline-start: 20px;
}

.report-section li {
	margin-bottom: 4px;
}

.report-table {
	width: 100%;
	border-collapse: collapse;
	margin-top: 8px;
}

.report-table th,
.report-table td {
	padding: 8px 12px;
	text-align: start;
	border-bottom: 1px solid var(--color-border);
}

.report-table th {
	background-color: var(--color-background-dark);
	font-weight: bold;
}

.error-text {
	color: var(--color-error);
}

.warning-text {
	color: var(--color-warning);
}

/* CodeMirror JSON token/selection colors — see src/css/json-highlight.css (imported in <script setup>). */
</style>
