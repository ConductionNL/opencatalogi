<script setup>
import { EventBus } from '../../eventBus.js'
import { catalogStore, navigationStore, objectStore } from '../../store/store.js'
</script>

<!-- @dialog-shell exclude: still renders NcDialog/NcModal itself; moves to CnDialog after the release freeze (openspec dialogs-move-to-cndialog). -->
<template>
	<NcDialog
		v-if="navigationStore.modal === 'viewObject'"
		:name="getModalTitle()"
		size="large"
		:canClose="!isLocked"
		@update:open="handleDialogClose">
		<template #name>
			<div class="dialog__name">
				<PublishedIcon
					v-if="shouldShowPublishedIcon"
					:object="currentObject"
					:size="30"
					class="status-icon draft-icon" />
				<Pencil v-else :size="30" class="status-icon draft-icon" />
				<span>{{ getModalTitle() }}</span>
			</div>
		</template>
		<!-- While a save runs, and until the dialog closes after it, nothing in the body can be changed. -->
		<div
			class="formContainer viewObjectDialog"
			:class="{ 'viewObjectDialog--locked': isLocked }"
			:inert="isLocked || null"
			:aria-busy="isLocked ? 'true' : 'false'">
			<!-- Display Object -->
			<div v-if="objectStore.getActiveObject('publication') || isNewObject">
				<!-- For new objects, show catalog/register/schema selection first -->
				<div
					v-if="isNewObject && !hasSelectedSchema"
					class="selectionContainer">
					<NcEmptyContent
						v-if="catalogOptions.length === 0"
						:name="t('opencatalogi', 'No catalogs available')"
						:description="
							t(
								'opencatalogi',
								'You need at least one catalog before you can create a publication. Create a catalog from the catalogs page first.',
							)
						">
						<template #icon>
							<FolderOutline :size="64" />
						</template>
					</NcEmptyContent>
					<!-- Single catalog auto-selected but no register/schema reachable — this
					     happens when the catalog has no `registers`/`schemas` configured,
					     which otherwise leaves the modal body completely blank. -->
					<NcEmptyContent
						v-else-if="selectionStalled"
						:name="
							t(
								'opencatalogi',
								'Catalog is not configured for publications',
							)
						"
						:description="selectionStalledReason">
						<template #icon>
							<FolderOutline :size="64" />
						</template>
					</NcEmptyContent>
					<div
						v-if="catalogOptions.length > 1 && !isLockedCatalog"
						class="selectionStep">
						<h3>{{ t('opencatalogi', 'Select Catalog') }}</h3>
						<p>
							{{
								t(
									'opencatalogi',
									'Choose the catalog where this publication will be stored.',
								)
							}}
						</p>
						<NcSelect
							v-model="selectedCatalog"
							:options="catalogOptions"
							:inputLabel="t('opencatalogi', 'Catalog')"
							:placeholder="t('opencatalogi', 'Select a catalog...')"
							:disabled="catalogStore.isLoading" />
					</div>

					<div
						v-if="selectedCatalog && registerOptions.length > 1"
						class="selectionStep">
						<h3>{{ t('opencatalogi', 'Select Register') }}</h3>
						<p>
							{{
								t(
									'opencatalogi',
									'Choose the register that will store this publication.',
								)
							}}
						</p>
						<NcSelect
							v-model="selectedRegister"
							:options="registerOptions"
							:inputLabel="t('opencatalogi', 'Register')"
							:placeholder="t('opencatalogi', 'Select a register...')"
							:disabled="catalogStore.isLoading" />
					</div>

					<div
						v-if="selectedRegister && schemaOptions.length > 1"
						class="selectionStep">
						<h3>{{ t('opencatalogi', 'Select Schema') }}</h3>
						<p>
							{{
								t(
									'opencatalogi',
									'Choose the schema that defines the structure of this publication.',
								)
							}}
						</p>
						<NcSelect
							v-model="selectedSchema"
							:options="schemaOptions"
							:inputLabel="t('opencatalogi', 'Schema')"
							:placeholder="t('opencatalogi', 'Select a schema...')"
							:disabled="catalogStore.isLoading" />
					</div>

					<div
						v-if="hasSelectedSchema && !allSelectionsComplete"
						class="selectionStep">
						<NcButton variant="primary" @click="proceedToProperties">
							<template #icon>
								<ArrowRight :size="20" />
							</template>
							{{ t('opencatalogi', 'Continue to Properties') }}
						</NcButton>
					</div>
				</div>

				<!-- For new objects with schema selected, show properties table -->
				<template
					v-else-if="
						isNewObject && (hasSelectedSchema || allSelectionsComplete)
					">
					<NcNoteCard
						v-if="showRequiredFieldError && hasMissingRequired"
						type="error"
						class="required-field-error">
						{{
							t(
								'opencatalogi',
								'Please fill in the required fields: {fields}.',
								{ fields: missingRequiredLabels.join(', ') },
							)
						}}
					</NcNoteCard>
					<NcNoteCard
						v-if="showRequiredFieldError && hasFieldErrors"
						type="error"
						class="required-field-error">
						<p>
							{{
								t('opencatalogi', 'Some fields have invalid values:')
							}}
						</p>
						<ul>
							<li v-for="err in fieldErrors" :key="err.key">
								<strong>{{ err.label }}:</strong> {{ err.error }}
							</li>
						</ul>
					</NcNoteCard>
					<PropertiesPanel
						v-bind="propertiesPanelBindings"
						@update:selectedProperty="selectedProperty = $event"
						@update:propertyValue="onPropertyValueUpdate"
						@dropProperty="dropProperty" />
				</template>

				<!-- For existing objects, show tabs -->
				<div v-else class="tabContainer">
					<AppTabs v-model="activeTab" contentClass="mt-3" justified>
						<AppTab :title="t('opencatalogi', 'Properties')" active>
							<PropertiesPanel
								v-bind="propertiesPanelBindings"
								@update:selectedProperty="selectedProperty = $event"
								@update:propertyValue="onPropertyValueUpdate"
								@dropProperty="dropProperty" />
						</AppTab>
						<AppTab :title="t('opencatalogi', 'Metadata')">
							<CnMetadataTab
								:item="currentObject"
								:replaceRows="true"
								:extraRows="metadataExtraRows" />
						</AppTab>
						<AppTab>
							<template #title>
								<div class="tab-title">
									<span>{{ t('opencatalogi', 'Files') }}</span>
									<NcLoadingIcon
										v-if="
											currentObject
											&& objectStore.isLoading(
												`publication_${currentObject.id}_files`,
											)
										"
										:size="16" />
									<NcCounterBubble
										v-else
										:count="filesTotalItems" />
								</div>
							</template>
							<!-- Info box for new objects -->
							<NcNoteCard
								v-if="isNewObject"
								type="info"
								class="files-info-card">
								<p>
									<strong>{{
										t(
											'opencatalogi',
											'Files can be added after the publication is created.',
										)
									}}</strong>
								</p>
								<p>
									{{
										t(
											'opencatalogi',
											"Save the publication first, then you'll be able to upload and manage files.",
										)
									}}
								</p>
							</NcNoteCard>

							<NcEmptyContent
								v-if="
									currentObject
									&& objectStore.isLoading(
										`publication_${currentObject.id}_files`,
									)
								"
								:title="t('opencatalogi', 'Loading files...')"
								:description="
									t(
										'opencatalogi',
										'Loading files for this publication...',
									)
								">
								<template #icon>
									<NcLoadingIcon :size="64" />
								</template>
							</NcEmptyContent>
							<template v-else-if="paginatedFiles.length > 0">
								<div class="multi-actions-container">
									<NcActions
										:forceName="true"
										:disabled="selectedAttachments.length === 0"
										:title="
											selectedAttachments.length === 0
												? t(
														'opencatalogi',
														'Select one or more files to use mass actions',
													)
												: t(
														'opencatalogi',
														'Mass actions ({count} selected)',
														{
															count: selectedAttachments.length,
														},
													)
										"
										:menuName="
											t(
												'opencatalogi',
												'Mass Actions ({count})',
												{
													count: selectedAttachments.length,
												},
											)
										">
										<template #icon>
											<FormatListChecks :size="20" />
										</template>
										<NcActionButton
											:disabled="
												publishLoading.length > 0
												|| publishableCount === 0
											"
											closeAfterClick
											@click="publishSelectedFiles">
											<template #icon>
												<NcLoadingIcon
													v-if="publishLoading.length > 0"
													:size="20" />
												<Publish v-else :size="20" />
											</template>
											{{
												publishableCount === 1
													? t(
															'opencatalogi',
															'Publish {count} attachment',
															{
																count: publishableCount,
															},
														)
													: t(
															'opencatalogi',
															'Publish {count} attachments',
															{
																count: publishableCount,
															},
														)
											}}
										</NcActionButton>
										<NcActionButton
											:disabled="
												depublishLoading.length > 0
												|| depublishableCount === 0
											"
											closeAfterClick
											@click="depublishSelectedFiles">
											<template #icon>
												<NcLoadingIcon
													v-if="
														depublishLoading.length > 0
													"
													:size="20" />
												<PublishOff v-else :size="20" />
											</template>
											{{
												depublishableCount === 1
													? t(
															'opencatalogi',
															'Depublish {count} attachment',
															{
																count: depublishableCount,
															},
														)
													: t(
															'opencatalogi',
															'Depublish {count} attachments',
															{
																count: depublishableCount,
															},
														)
											}}
										</NcActionButton>
										<NcActionButton
											:disabled="
												fileIdsLoading.length > 0
												|| selectedAttachments.length === 0
											"
											closeAfterClick
											@click="deleteSelectedFiles">
											<template #icon>
												<NcLoadingIcon
													v-if="fileIdsLoading.length > 0"
													:size="20" />
												<Delete v-else :size="20" />
											</template>
											{{
												selectedAttachments.length === 1
													? t(
															'opencatalogi',
															'Delete {count} attachment',
															{
																count: selectedAttachments.length,
															},
														)
													: t(
															'opencatalogi',
															'Delete {count} attachments',
															{
																count: selectedAttachments.length,
															},
														)
											}}
										</NcActionButton>
									</NcActions>
								</div>
								<div
									class="viewTableContainer files-table"
									:aria-busy="filesAnnouncing ? 'true' : null">
									<table class="viewTable">
										<thead>
											<tr class="viewTableRow">
												<th
													scope="col"
													class="tableColumnCheckbox">
													<NcCheckboxRadioSwitch
														:aria-label="
															t(
																'opencatalogi',
																'Select all files on this page',
															)
														"
														:modelValue="
															allFilesSelected
														"
														:indeterminate="
															someFilesSelected
														"
														@update:modelValue="
															toggleSelectAllFiles
														" />
												</th>
												<th
													scope="col"
													class="tableColumnExpanded table-row-title">
													{{ t('opencatalogi', 'Name') }}
												</th>
												<th
													scope="col"
													class="tableColumnConstrained short-column">
													{{ t('opencatalogi', 'Size') }}
												</th>
												<th
													scope="col"
													class="tableColumnConstrained table-row-type">
													{{ t('opencatalogi', 'Type') }}
												</th>
												<th
													scope="col"
													:class="`tableColumnConstrained ${editingTags ? 'table-row-labels' : 'labels-column'}`">
													{{ t('opencatalogi', 'Labels') }}
												</th>
												<th
													scope="col"
													class="table-row-actions">
													<span class="hidden-visually">{{
														t('opencatalogi', 'Actions')
													}}</span>
												</th>
											</tr>
										</thead>
										<tbody>
											<tr
												v-for="(
													attachment, i
												) in paginatedFiles"
												:key="`${attachment.id}${i}`"
												:class="{
													active:
														activeAttachment
														=== attachment.id,
												}"
												class="viewTableRow"
												@click="
													() => {
														if (
															activeAttachment
															=== attachment.id
														)
															activeAttachment = null
														else
															activeAttachment =
																attachment.id
													}
												">
												<td class="tableColumnCheckbox">
													<!-- v9 NcCheckboxRadioSwitch has no `checked` prop and emits no
													     `update:checked`; both are `modelValue`. -->
													<NcCheckboxRadioSwitch
														:aria-label="
															t(
																'opencatalogi',
																'Select file {name}',
																{
																	name:
																		attachment.name
																		?? attachment?.title
																		?? attachment.id,
																},
															)
														"
														:modelValue="
															objectStore.selectedAttachments.includes(
																attachment.id,
															)
														"
														@update:modelValue="
															(checked) =>
																toggleFileSelection(
																	attachment.id,
																	checked,
																)
														" />
												</td>
												<td
													class="tableColumnExpanded table-row-title">
													<div class="file-name-container">
														<div
															class="file-status-icons">
															<!-- Show warning icon if file is not shared -->
															<!-- `v-tooltip` no longer exists in @nextcloud/vue@9
															     (the only directives shipped are Focus and Linkify),
															     so an unregistered directive would silently no-op in
															     production. Bound `title` keeps the hint. -->
															<ExclamationThick
																v-if="
																	!attachment.accessUrl
																	&& !attachment.downloadUrl
																"
																:title="
																	t(
																		'opencatalogi',
																		'Not shared',
																	)
																"
																class="warningIcon"
																:size="20" />
															<!-- Show published icon if file is shared -->
															<FileOutline
																v-else
																class="publishedIcon"
																:size="20" />
														</div>
														<span class="file-name">{{
															attachment.name
															?? attachment?.title
														}}</span>
													</div>
												</td>
												<td
													class="tableColumnConstrained short-column">
													{{
														formatFileSize(
															attachment?.size,
														)
													}}
												</td>
												<td
													class="tableColumnConstrained table-row-type">
													{{
														attachment?.type
														|| t(
															'opencatalogi',
															'No type',
														)
													}}
												</td>
												<td
													class="tableColumnConstrained td-labels">
													<div class="fileLabelsContainer">
														<span
															v-if="
																editingTags
																!== attachment.id
															"
															class="files-list__row-action--inline files-list__row-action-system-tags">
															<ul
																v-if="
																	attachment.labels
																	&& attachment
																		.labels
																		.length > 0
																"
																class="files-list__system-tags"
																:aria-label="
																	t(
																		'opencatalogi',
																		'Assigned collaborative tags',
																	)
																">
																<li
																	v-for="label of attachment.labels"
																	:key="label"
																	class="files-list__system-tag"
																	:title="label">
																	{{ label }}
																</li>
															</ul>
															<span
																v-if="
																	!attachment.labels
																	|| attachment
																		.labels
																		.length === 0
																">
																{{
																	t(
																		'opencatalogi',
																		'No labels',
																	)
																}}
															</span>
														</span>
														<div
															v-if="
																editingTags
																=== attachment.id
															"
															class="label-edit-container">
															<NcSelect
																v-model="editedTags"
																:disabled="
																	tagsLoading
																"
																:loading="
																	tagsLoading
																"
																:taggable="true"
																:multiple="true"
																:aria-label-combobox="
																	labelOptionsEdit.inputLabel
																"
																:options="
																	labelOptionsEdit.options
																"
																@tag="addNewTag" />
															<NcButton
																:title="
																	t(
																		'opencatalogi',
																		'Save labels',
																	)
																"
																variant="primary"
																size="small"
																:aria-label="
																	t(
																		'opencatalogi',
																		'Save labels for {name}',
																		{
																			name:
																				attachment.name
																				?? attachment?.title
																				?? 'file',
																		},
																	)
																"
																class="editTagsButton"
																@click="
																	saveTags(
																		attachment,
																		editedTags,
																	)
																">
																<template #icon>
																	<ContentSaveOutline
																		:size="20" />
																</template>
															</NcButton>
															<NcButton
																:aria-label="
																	t(
																		'opencatalogi',
																		'Cancel',
																	)
																"
																:title="
																	t(
																		'opencatalogi',
																		'Cancel',
																	)
																"
																variant="secondary"
																size="small"
																@click="
																	cancelFileLabelEditing
																">
																<template #icon>
																	<Cancel
																		:size="20" />
																</template>
															</NcButton>
														</div>
													</div>
												</td>
												<td class="table-row-actions">
													<NcActions
														v-if="
															editingTags
															!== attachment.id
														"
														:aria-label="
															t(
																'opencatalogi',
																'Actions for {name}',
																{
																	name:
																		attachment.name
																		?? attachment?.title
																		?? 'file',
																},
															)
														">
														<NcActionButton
															@click="
																openFile(attachment)
															">
															<template #icon>
																<OpenInNew
																	:size="20" />
															</template>
															{{
																t(
																	'opencatalogi',
																	'View',
																)
															}}
														</NcActionButton>
														<NcActionButton
															:disabled="
																(editingTags
																	&& editingTags
																		!== attachment.id)
																|| tagsLoading
															"
															@click="
																editFileLabels(
																	attachment,
																)
															">
															<template #icon>
																<Tag :size="20" />
															</template>
															{{
																t(
																	'opencatalogi',
																	'Edit Labels',
																)
															}}
														</NcActionButton>
														<NcActionButton
															v-if="
																!attachment.accessUrl
																&& !attachment.downloadUrl
															"
															:disabled="
																publishLoading.includes(
																	attachment.id,
																)
															"
															@click="
																publishFile(
																	attachment,
																)
															">
															<template #icon>
																<NcLoadingIcon
																	v-if="
																		publishLoading.includes(
																			attachment.id,
																		)
																	"
																	:size="20" />
																<Publish
																	v-else
																	:size="20" />
															</template>
															{{
																t(
																	'opencatalogi',
																	'Publish',
																)
															}}
														</NcActionButton>
														<NcActionButton
															v-else
															:disabled="
																depublishLoading.includes(
																	attachment.id,
																)
															"
															@click="
																depublishFile(
																	attachment,
																)
															">
															<template #icon>
																<NcLoadingIcon
																	v-if="
																		depublishLoading.includes(
																			attachment.id,
																		)
																	"
																	:size="20" />
																<PublishOff
																	v-else
																	:size="20" />
															</template>
															{{
																t(
																	'opencatalogi',
																	'Depublish',
																)
															}}
														</NcActionButton>
														<NcActionButton
															:disabled="
																fileIdsLoading.includes(
																	attachment.id,
																)
															"
															@click="
																deleteFile(
																	attachment,
																)
															">
															<template #icon>
																<NcLoadingIcon
																	v-if="
																		fileIdsLoading.includes(
																			attachment.id,
																		)
																	"
																	:size="20" />
																<Delete
																	v-else
																	:size="20" />
															</template>
															{{
																t(
																	'opencatalogi',
																	'Delete',
																)
															}}
														</NcActionButton>
													</NcActions>
												</td>
											</tr>
										</tbody>
									</table>
								</div>
							</template>
							<NcEmptyContent
								v-else-if="!isNewObject"
								:name="t('opencatalogi', 'No files attached')"
								:description="
									t(
										'opencatalogi',
										'No files have been attached to this object',
									)
								">
								<template #icon>
									<FileOutline :size="64" />
								</template>
							</NcEmptyContent>

							<!-- Files Pagination -->
							<PaginationComponent
								v-if="filesTotalItems > 10"
								:currentPage="
									objectStore.getPagination('publication_files')
										.page
								"
								:totalPages="filesTotalPages"
								:totalItems="filesTotalItems"
								:currentPageSize="filesCurrentPageSize"
								:pageSizeOptions="pageSizeOptions"
								:minItemsToShow="5"
								@pageChanged="onFilesPageChanged"
								@pageSizeChanged="onFilesPageSizeChanged" />
						</AppTab>
					</AppTabs>
				</div>
			</div>
		</div>

		<template #actions>
			<!-- Closed while a save runs, its close timer would close whatever dialog is open by then. -->
			<NcButton :disabled="isLocked" @click="closeModal">
				<template #icon>
					<Cancel :size="20" />
				</template>
				{{ t('opencatalogi', 'Close') }}
			</NcButton>
			<NcButton v-if="!isNewObject" :disabled="isLocked" @click="uploadFiles">
				<template #icon>
					<Upload :size="20" />
				</template>
				{{ t('opencatalogi', 'Add File') }}
			</NcButton>
			<NcButton
				v-if="shouldShowPublishAction(currentObject)"
				:disabled="isLocked"
				@click="singlePublishObject">
				<template #icon>
					<Publish :size="20" />
				</template>
				{{ t('opencatalogi', 'Publish') }}
			</NcButton>
			<NcButton
				v-if="shouldShowDepublishAction(currentObject)"
				:disabled="isLocked"
				@click="singleDepublishObject">
				<template #icon>
					<PublishOff :size="20" />
				</template>
				{{ t('opencatalogi', 'Depublish') }}
			</NcButton>
			<NcButton
				v-if="!isNewObject"
				variant="error"
				:disabled="isLocked"
				@click="singleDeleteObject">
				<template #icon>
					<Delete :size="20" />
				</template>
				{{ t('opencatalogi', 'Delete') }}
			</NcButton>
			<NcButton
				variant="primary"
				:title="saveButtonTooltip"
				:disabled="isLocked || !canSave"
				@click="saveObject">
				<template #icon>
					<NcLoadingIcon v-if="isSaving" :size="20" />
					<ContentSave v-else :size="20" />
				</template>
				{{
					isSaving
						? isNewObject
							? t('opencatalogi', 'Creating...')
							: t('opencatalogi', 'Saving...')
						: isNewObject
							? t('opencatalogi', 'Create')
							: t('opencatalogi', 'Save')
				}}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import {
	CnMetadataTab,
	dispatchObjectsChanged,
	validateValue,
} from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import {
	NcActionButton,
	NcActions,
	NcButton,
	NcCheckboxRadioSwitch,
	NcCounterBubble,
	NcDialog,
	NcEmptyContent,
	NcLoadingIcon,
	NcNoteCard,
	NcSelect,
} from '@nextcloud/vue'
import ArrowRight from 'vue-material-design-icons/ArrowRight.vue'
import Cancel from 'vue-material-design-icons/Cancel.vue'
import ContentSave from 'vue-material-design-icons/ContentSave.vue'
import ContentSaveOutline from 'vue-material-design-icons/ContentSaveOutline.vue'
import Delete from 'vue-material-design-icons/Delete.vue'
import ExclamationThick from 'vue-material-design-icons/ExclamationThick.vue'
import FileOutline from 'vue-material-design-icons/FileOutline.vue'
import FolderOutline from 'vue-material-design-icons/FolderOutline.vue'
import FormatListChecks from 'vue-material-design-icons/FormatListChecks.vue'
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import Pencil from 'vue-material-design-icons/Pencil.vue'
import Publish from 'vue-material-design-icons/Publish.vue'
import PublishOff from 'vue-material-design-icons/PublishOff.vue'
import Tag from 'vue-material-design-icons/Tag.vue'
import Upload from 'vue-material-design-icons/Upload.vue'
import PaginationComponent from '../../components/PaginationComponent.vue'
import PropertiesPanel from '../../components/PropertiesPanel.vue'
import PublishedIcon from '../../components/PublishedIcon.vue'
import AppTab from '../../components/tabs/AppTab.vue'
import AppTabs from '../../components/tabs/AppTabs.vue'
import { runSingleFileAction } from '../../services/fileBatchAction.js'
import { formValue } from '../../services/formValue.js'
import { sortOptionsByLabel } from '../../services/sortOptionsByLabel.js'

import '@toast-ui/editor/dist/toastui-editor.css'

/** The index of the Files tab. */
const FILES_TAB_INDEX = 2
/** How often the open Files tab checks for changes by others (ms), as the publications list does. */
const FILES_POLL_MS = 30000
/** How long the files stay dimmed before a change by someone else is shown (ms), as on the publications list. */
const FILES_CHANGE_HOLD_MS = 1000

/**
 * @spec openspec/specs/generic-object-modals/spec.md
 */
export default {
	name: 'ViewObject',
	components: {
		NcDialog,
		NcButton,
		NcNoteCard,
		NcCounterBubble,
		NcCheckboxRadioSwitch,
		NcLoadingIcon,
		NcActions,
		NcActionButton,
		NcEmptyContent,
		NcSelect,
		CnMetadataTab,
		AppTabs,
		AppTab,
		Cancel,
		FileOutline,
		FolderOutline,
		OpenInNew,
		Delete,
		Upload,
		ContentSave,
		ContentSaveOutline,
		Tag,
		FormatListChecks,
		Publish,
		PublishOff,
		Pencil,
		ExclamationThick,
		ArrowRight,
		PaginationComponent,
		PublishedIcon,
		PropertiesPanel,
	},

	data() {
		return {
			activeTab: 0,
			formData: {}, // Ensure this is always an object, never an array
			selectedProperty: null,
			isSaving: false,
			// A saved edit closes the dialog a moment later; until then it stays locked.
			closingAfterSave: false,

			// Markdown editors instances
			markdownEditors: {},

			// Files tab properties
			activeAttachment: null,
			publishLoading: [],
			depublishLoading: [],
			fileIdsLoading: [],
			filesCurrentPage: 1,
			filesPerPage: 500,
			// Page size options matching PaginationComponent
			pageSizeOptions: [
				{ value: 10, label: '10' },
				{ value: 20, label: '20' },
				{ value: 50, label: '50' },
				{ value: 100, label: '100' },
				{ value: 250, label: '250' },
				{ value: 500, label: '500' },
				{ value: 1000, label: '1000' },
			],

			// Selection flow properties
			selectedCatalog: null,
			selectedRegister: null,
			selectedSchema: null,
			showProperties: false,
			currentUserGroups: null,

			// Validation: turned on after the user tries to save with missing required fields
			showRequiredFieldError: false,

			// Label editing properties (from UploadFiles.vue)
			editingTags: null,
			editedTags: [],
			labelOptionsEdit: {
				inputLabel: 'Labels',
				multiple: true,
				options: [],
			},

			tagsLoading: false,
			// The files table is dimmed while a change by someone else is about to be shown.
			filesAnnouncing: false,
			filesPollTimer: null,
			filesPolling: false,
		}
	},

	computed: {
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		currentObject() {
			return objectStore.getActiveObject('publication')
		},

		/**
		 * Whether the files are checked for changes by others: the dialog is open on the Files tab of a saved object.
		 *
		 * @return {boolean} True while the Files tab is on screen.
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		filesPollActive() {
			return (
				navigationStore.modal === 'viewObject'
				&& this.activeTab === FILES_TAB_INDEX
				&& !this.isNewObject
			)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		isNewObject() {
			const obj = objectStore.getActiveObject('publication')
			return !obj || !obj?.['@self']?.id
		},

		/**
		 * Full JSON schema selected for the current/new object. Sourced from objectStore.availableSchemas.
		 * Returns null when no schema is resolvable yet.
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		resolvedSchema() {
			if (this.isNewObject && this.selectedSchema) {
				return (
					objectStore.availableSchemas.find(
						(schema) => schema.id === this.selectedSchema.id,
					) || null
				)
			}
			const schemaRef = this.currentObject?.['@self']?.schema
			if (!schemaRef) return null

			// `@self.schema` is the full embedded schema object when the API
			// extends it; prefer it directly so we keep `properties`.
			if (typeof schemaRef === 'object' && schemaRef.properties) {
				return schemaRef
			}

			// Fall back to looking up by id/uuid in availableSchemas. The id
			// in @self.schema arrives as a string (e.g. "1") while
			// availableSchemas[i].id is a number — match on both id and uuid
			// using loose comparison, plus slug as a last resort.
			const schemaId =
				typeof schemaRef === 'object'
					? (schemaRef.id ?? schemaRef.uuid ?? schemaRef.slug)
					: schemaRef
			if (schemaId === null || schemaId === undefined || schemaId === '')
				return null
			const idStr = String(schemaId)
			return (
				objectStore.availableSchemas.find(
					(schema) =>
						String(schema.id) === idStr
						|| String(schema.uuid) === idStr
						|| String(schema.slug) === idStr,
				) || null
			)
		},

		/**
		 * Per-property cell-config overrides forwarded into CnPropertiesTab → CnPropertyValueCell.
		 * Only properties that need runtime-driven options (e.g. `themes` from objectStore) need entries here.
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		propertyOverrides() {
			return {
				themes: {
					widget: 'select',
					selectOptions: this.themeOptions,
					selectMultiple: true,
				},
			}
		},

		/**
		 * Publication-specific metadata rows for CnMetadataTab.
		 * Includes the standard ID/Created/Updated rows plus version/register/schema/locked/published/depublished.
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		metadataExtraRows() {
			if (!this.currentObject) return []
			const obj = this.currentObject

			const register = obj['@self']?.register
			let registerDisplay = 'Not set'
			if (register) {
				if (typeof register === 'object') {
					registerDisplay =
						register.title || register.name || register.id || register
				} else {
					const availableRegister = objectStore.availableRegisters.find(
						(r) => r.id === register,
					)
					registerDisplay = availableRegister?.title || register
				}
			}

			const schema = obj['@self']?.schema
			let schemaDisplay = 'Not set'
			if (schema) {
				if (typeof schema === 'object') {
					schemaDisplay =
						schema.title || schema.name || schema.id || schema
				} else {
					const availableSchema = objectStore.availableSchemas.find(
						(s) => s.id === schema,
					)
					schemaDisplay = availableSchema?.title || schema
				}
			}

			const locked = obj['@self']?.locked
			let lockedDisplay = 'Not locked'
			if (locked) {
				if (typeof locked === 'object') {
					const lockedBy = locked.lockedBy || 'Unknown user'
					const lockedAt = locked.lockedAt
						? new Date(locked.lockedAt).toLocaleString()
						: 'Unknown time'
					const proc = locked.process ? ` (${locked.process})` : ''
					lockedDisplay = `Locked by ${lockedBy} at ${lockedAt}${proc}`
				} else {
					lockedDisplay = 'Locked'
				}
			}

			const fmtDate = (v, fallback) =>
				v ? new Date(v).toLocaleString() : fallback

			return [
				['ID', obj.id || 'Not set'],
				['Version', obj['@self']?.version || 'Not set'],
				['Register', registerDisplay],
				['Schema', schemaDisplay],
				['Locked', lockedDisplay],
				['Created', fmtDate(obj['@self']?.created, 'Not set')],
				['Updated', fmtDate(obj['@self']?.updated, 'Not set')],
				['Published', fmtDate(obj['@self']?.published, 'Not published')],
				[
					'Depublished',
					fmtDate(obj['@self']?.depublished, 'Not depublished'),
				],
			]
		},

		// Files tab computed properties
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		paginatedFiles() {
			const filesData = objectStore.getRelatedData('publication', 'files')
			const files = filesData?.results || []
			// Ensure files is an array
			if (!Array.isArray(files)) {
				console.warn('Files data is not an array:', files)
				return []
			}
			return files
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		selectedAttachments() {
			return objectStore.selectedAttachments
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		filesTotalPages() {
			const filesPagination = objectStore.getPagination('publication_files')
			return filesPagination.pages
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		filesTotalItems() {
			const filesPagination = objectStore.getPagination('publication_files')
			return filesPagination.total
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		filesCurrentPageSize() {
			const filesPagination = objectStore.getPagination('publication_files')
			return filesPagination.limit
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		allFilesSelected() {
			return (
				this.paginatedFiles.length > 0
				&& this.paginatedFiles.every((file) =>
					objectStore.selectedAttachments.includes(file.id),
				)
			)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		someFilesSelected() {
			return (
				objectStore.selectedAttachments.length > 0 && !this.allFilesSelected
			)
		},

		isLockedCatalog() {
			return !!this.$route?.params?.catalogSlug
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		catalogOptions() {
			return objectStore.getCollection('catalog').results.map((catalog) => ({
				id: catalog.id,
				label: catalog.title,
			}))
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		registerOptions() {
			if (!this.selectedCatalog) {
				return []
			}

			const fullCatalog = objectStore
				.getCollection('catalog')
				.results.find(
					(catalog) =>
						String(catalog.id) === String(this.selectedCatalog.id),
				)
			if (!fullCatalog) {
				return []
			}

			// Catalog.registers arrives as a string array (`["1"]`) while
			// `register.id` from OpenRegister is numeric — `.includes` uses
			// strict equality so the raw check would drop every match and
			// leave the modal stalled on the empty-state (WOO-527 followup).
			const selectedCatalogRegisterIds = (fullCatalog.registers || []).map(
				String,
			)

			return objectStore.availableRegisters
				.filter((register) =>
					selectedCatalogRegisterIds.includes(String(register.id)),
				)
				.map((register) => ({
					id: register.id,
					label: register.title,
				}))
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		schemaOptions() {
			if (!this.selectedRegister || !this.selectedCatalog) {
				return []
			}

			const register = objectStore.availableRegisters.find(
				(register) =>
					String(register.id) === String(this.selectedRegister.id),
			)
			const catalog = objectStore
				.getCollection('catalog')
				.results.find(
					(catalog) =>
						String(catalog.id) === String(this.selectedCatalog.id),
				)

			if (!register || !catalog) {
				return []
			}

			// Same numeric/string-id mismatch guard as registerOptions above:
			// register.schemas[].id is int, catalog.schemas is string[].
			const registerSchemaIds = (register.schemas || []).map((schema) =>
				String(schema.id),
			)
			const catalogSchemaIds = (catalog.schemas || []).map(String)

			// only get schema ids where the id is in both registerSchemaIds and catalogSchemaIds
			const validSchemaIds = registerSchemaIds.filter((id) =>
				catalogSchemaIds.includes(id),
			)

			// `objectStore.availableSchemas` is a `.flatMap()` across every
			// register in settings — the SAME schema id appears once per
			// register it is attached to. Without a dedupe step the dropdown
			// renders duplicate entries for schemas that live in multiple
			// registers (WOO-529: on a fresh install `Publication` showed up
			// twice because schema #1 is bound to both the `publication`
			// register AND the `opencatalogi` magic-mapper register). Keep
			// the first match per id.
			const seenIds = new Set()
			return sortOptionsByLabel(
				objectStore.availableSchemas
					.filter((schema) => validSchemaIds.includes(String(schema.id)))
					.filter((schema) => this.hasSchemaReadRight(schema))
					.filter((schema) => {
						const key = String(schema.id)
						if (seenIds.has(key)) return false
						seenIds.add(key)
						return true
					})
					.map((schema) => ({
						id: schema.id,
						label: schema.title,
					})),
			)
		},

		hasSelectedSchema() {
			return this.selectedSchema !== null && this.showProperties
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		allSelectionsComplete() {
			return (
				this.selectedCatalog && this.selectedRegister && this.selectedSchema
			)
		},

		/**
		 * True when we cannot progress past the selection stage: a catalog is
		 * available and (auto-)selected, but the derived register / schema
		 * options are empty. Without this guard the template renders nothing
		 * because every selection block is gated on `.length > 1` (the auto-
		 * select case hides the widget) — the observable result is a blank
		 * modal body (WOO-527).
		 *
		 * @spec openspec/specs/retrofit-2026-05-26-object-modals/spec.md#requirement-object-view-edit-modal-req-objm-001
		 */
		selectionStalled() {
			if (this.isLockedCatalog) return false
			if (this.catalogOptions.length === 0) return false
			if (!this.isNewObject) return false
			if (this.hasSelectedSchema || this.allSelectionsComplete) return false
			// One catalog auto-selected but no compatible register.
			if (this.selectedCatalog && this.registerOptions.length === 0)
				return true
			// Register selected but no schema in scope.
			if (this.selectedRegister && this.schemaOptions.length === 0) return true
			return false
		},

		/**
		 * Human-readable reason for the stalled state — surfaced in the empty-content card.
		 *
		 * @spec openspec/specs/retrofit-2026-05-26-object-modals/spec.md#requirement-object-view-edit-modal-req-objm-001
		 */
		selectionStalledReason() {
			if (this.selectedCatalog && this.registerOptions.length === 0) {
				return t(
					'opencatalogi',
					'This catalog has no registers configured. Ask an administrator to attach a register that contains a publication schema to it.',
				)
			}
			if (this.selectedRegister && this.schemaOptions.length === 0) {
				return t(
					'opencatalogi',
					'The selected register does not expose any schema you can create in this catalog.',
				)
			}
			return ''
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		shouldShowPublishedIcon() {
			return this.currentObject && this.currentObject['@self']
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		themeOptions() {
			const themes = objectStore.getCollection('theme').results || []
			return themes.map((theme) => ({
				id: theme.id,
				label: theme.title || `#${theme.id}`,
			}))
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		publishableCount() {
			const selected = objectStore.selectedAttachments || []
			if (selected.length === 0) return 0
			const files = this.paginatedFiles || []
			return files
				.filter((f) => selected.includes(f.id))
				.filter((f) => !f.accessUrl && !f.downloadUrl).length
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		depublishableCount() {
			const selected = objectStore.selectedAttachments || []
			if (selected.length === 0) return 0
			const files = this.paginatedFiles || []
			return files
				.filter((f) => selected.includes(f.id))
				.filter((f) => f.accessUrl || f.downloadUrl).length
		},

		/**
		 * Whether the dialog is locked: a save is running, or a saved edit is about to close the dialog.
		 *
		 * @return {boolean} True while nothing may be changed.
		 * @spec openspec/changes/object-modal-locks-while-saving/specs/generic-object-modals/spec.md#requirement-the-object-dialog-locks-while-it-saves-gom-006
		 */
		isLocked() {
			return this.isSaving || this.closingAfterSave
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		propertiesPanelBindings() {
			return {
				resolvedSchema: this.resolvedSchema,
				currentObject: this.currentObject,
				formData: this.formData,
				selectedProperty: this.selectedProperty,
				propertyOverrides: this.propertyOverrides,
				canDropProperty: this.canDropProperty,
				getDropPropertyTooltip: this.getDropPropertyTooltip,
				isNew: this.isNewObject,
			}
		},

		/**
		 * Keys of all schema-required properties (top-level `required` array
		 * plus per-property `required: true`), excluding metadata keys.
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		requiredPropertyKeys() {
			const schema = this.resolvedSchema
			if (!schema) return []
			const props = schema.properties || {}
			const set = new Set(schema.required || [])
			for (const [key, prop] of Object.entries(props)) {
				if (prop && prop.required === true) set.add(key)
			}
			set.delete('@self')
			set.delete('id')
			return [...set]
		},

		/**
		 * Required keys whose effective value (formData override or current object value)
		 * is empty. Used to disable Save and surface an inline error.
		 */
		/** @spec openspec/specs/retrofit-2026-05-26-object-modals/spec.md#requirement-schema-driven-form-editing-req-objm-002 */
		missingRequiredKeys() {
			const result = []
			for (const key of this.requiredPropertyKeys) {
				const value = formValue(this.formData, this.currentObject, key)
				if (value === null || value === undefined || value === '') {
					result.push(key)
					continue
				}
				if (Array.isArray(value) && value.length === 0) {
					result.push(key)
				}
			}
			return result
		},

		/** Human-readable labels for the missing required keys. */
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		missingRequiredLabels() {
			const props = this.resolvedSchema?.properties || {}
			return this.missingRequiredKeys.map((key) => props[key]?.title || key)
		},

		hasMissingRequired() {
			return this.missingRequiredKeys.length > 0
		},

		/**
		 * Per-property validation errors (type, length, format, range, pattern, ...)
		 * for any property that has a non-empty value. Required-emptiness is tracked
		 * separately by `missingRequiredKeys`.
		 *
		 * @return {Array<{ key: string, label: string, error: string }>}
		 */
		/** @spec openspec/specs/retrofit-2026-05-26-object-modals/spec.md#requirement-schema-driven-form-editing-req-objm-002 */
		fieldErrors() {
			const schema = this.resolvedSchema
			if (!schema) return []
			const props = schema.properties || {}
			const errors = []
			for (const [key, prop] of Object.entries(props)) {
				if (!prop || prop.hideOnForm === true) continue
				if (key === '@self' || key === 'id') continue
				const value = formValue(this.formData, this.currentObject, key)
				if (value === null || value === undefined || value === '') continue
				const err = validateValue(value, prop)
				if (err) {
					errors.push({
						key,
						label: prop.title || key,
						error: err,
					})
				}
			}
			return errors
		},

		hasFieldErrors() {
			return this.fieldErrors.length > 0
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		canSave() {
			return !this.hasMissingRequired && !this.hasFieldErrors
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		saveButtonTooltip() {
			if (this.hasMissingRequired) {
				return `Required fields missing: ${this.missingRequiredLabels.join(', ')}`
			}
			if (this.hasFieldErrors) {
				return `Invalid fields: ${this.fieldErrors.map((e) => e.label).join(', ')}`
			}
			return ''
		},
	},

	watch: {
		filesPollActive: {
			immediate: true,
			/**
			 * Check the files for changes by others while the Files tab is on screen, and stop when it is not.
			 *
			 * @param {boolean} active Whether the Files tab is on screen.
			 * @spec openspec/specs/generic-object-modals/spec.md
			 */
			handler(active) {
				clearInterval(this.filesPollTimer)
				this.filesPollTimer = active
					? setInterval(() => this.pollFiles(), FILES_POLL_MS)
					: null
			},
		},

		currentObject: {
			/**
			 * @param newValue
			 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
			 */
			handler(newValue) {
				if (newValue) {
					this.initializeData()
				}
			},

			deep: true,
		},

		selectedCatalog: {
			/**
			 * @param newCatalog
			 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
			 */
			handler(newCatalog) {
				// Auto-select register if there's only one
				if (newCatalog && this.registerOptions.length === 1) {
					this.selectedRegister = this.registerOptions[0]
				} else if (!newCatalog) {
					this.selectedRegister = null
					this.selectedSchema = null
					this.showProperties = false
				}
			},
		},

		selectedRegister: {
			/**
			 * @param newRegister
			 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
			 */
			handler(newRegister) {
				// Auto-select schema if there's only one
				if (newRegister && this.schemaOptions.length === 1) {
					this.selectedSchema = this.schemaOptions[0]
				} else if (!newRegister) {
					this.selectedSchema = null
					this.showProperties = false
				}
			},
		},

		schemaOptions: {
			/**
			 * @param newOptions
			 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
			 */
			handler(newOptions) {
				// Auto-select schema when rights filtering reduces the options to exactly one
				if (
					this.selectedRegister
					&& newOptions.length === 1
					&& !this.selectedSchema
				) {
					this.selectedSchema = newOptions[0]
				}
			},
		},

		catalogOptions: {
			/**
			 * The catalog collection loads asynchronously via
			 * `objectStore.preloadCollections()` in App.vue's `created()`. If
			 * that promise has not resolved when the modal opens, the initial
			 * `initializeData()` runs against an empty list and never
			 * auto-selects the sole catalog — leaving the modal blank until
			 * the user closes and re-opens it. Re-run the seed step as soon
			 * as catalogs arrive (WOO-527).
			 *
			 * @param newOptions
			 * @spec openspec/specs/retrofit-2026-05-26-object-modals/spec.md#requirement-object-view-edit-modal-req-objm-001
			 */
			handler(newOptions) {
				if (!this.isNewObject) return
				if (this.selectedCatalog) return
				if (newOptions.length === 0) return
				this.initializeData()
			},
		},

		selectedSchema: {
			/**
			 * @param newSchema
			 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
			 */
			handler(newSchema) {
				if (!newSchema) {
					this.showProperties = false
					return
				}
				if (this.allSelectionsComplete) {
					this.showProperties = true
				}
				// Seed formData with schema-declared defaults / consts so the user
				// sees pre-filled values when creating a new object.
				if (this.isNewObject) {
					this.applySchemaDefaults(newSchema)
				}
			},
		},

		/**
		 * @param ok
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		canSave(ok) {
			if (ok) this.showRequiredFieldError = false
		},
	},

	/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
	mounted() {
		this.initializeData()
		this.applyInitialTabFromTransferData()
		// Fetch themes for the theme options dropdown
		objectStore.fetchCollection('theme')
		// Fetch tags for the label options dropdown
		this.getAllTags()
		// Listen to tags updates from UploadFiles modal
		EventBus.$on('upload-files:tags-updated', this.onUploadFilesTagsUpdated)
		EventBus.$on('upload-files:closed', this.onUploadFilesClosed)
		EventBus.$on('upload-files:uploaded', this.onUploadFilesUploaded)
		// Fetch current user's groups for schema rights filtering.
		// Only apply filtering when we receive real group data; keep null on any failure so all schemas remain visible.
		fetch('/ocs/v1.php/cloud/user?format=json', {
			headers: { 'OCS-APIREQUEST': 'true' },
		})
			.then((r) => r.json())
			.then((data) => {
				const groups = data?.ocs?.data?.groups
				if (Array.isArray(groups)) {
					this.currentUserGroups = groups
				}
			})
			.catch(() => {
				/* keep null — no filtering on error */
			})
	},

	/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
	unmounted() {
		clearInterval(this.filesPollTimer)
		try {
			EventBus.$off('upload-files:tags-updated', this.onUploadFilesTagsUpdated)
			EventBus.$off('upload-files:closed', this.onUploadFilesClosed)
			EventBus.$off('upload-files:uploaded', this.onUploadFilesUploaded)
		} catch (e) {
			// ignore
		}
	},

	methods: {
		/**
		 * @param payload
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		onUploadFilesTagsUpdated(payload) {
			try {
				const tags = Array.isArray(payload && payload.tags)
					? payload.tags
					: []
				const newTags = Array.isArray(payload && payload.newTags)
					? payload.newTags
					: []
				console.info(
					'>>> [VIEWOBJECT] RECEIVED TAGS-UPDATED FROM UPLOADFILES',
					{
						total: tags.length,
						newTags,
					},
				)
				if (!this.labelOptionsEdit) {
					this.labelOptionsEdit = {
						inputLabel: 'Labels',
						multiple: true,
						options: [],
					}
				}
				this.labelOptionsEdit.options = [...tags]
			} catch (e) {
				console.error('Failed to apply updated tags from UploadFiles', e)
			}
		},

		/**
		 * @param payload
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		onUploadFilesUploaded(payload) {
			if (!this.currentObject) return
			if (
				payload?.publicationId
				&& payload.publicationId !== this.currentObject.id
			)
				return
			this.refreshFiles({
				_page: this.filesCurrentPage,
				_limit: this.filesCurrentPageSize,
			})
		},

		/**
		 * @param payload
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		onUploadFilesClosed(payload) {
			try {
				// prefer payload tags
				const tagsFromPayload = Array.isArray(payload && payload.tags)
					? payload.tags
					: null
				if (tagsFromPayload) {
					if (!this.labelOptionsEdit) {
						this.labelOptionsEdit = {
							inputLabel: 'Labels',
							multiple: true,
							options: [],
						}
					}
					this.labelOptionsEdit.options = [...tagsFromPayload]
					return
				}
				// fallback: from store or re-fetch
				const stored = objectStore.getCollection('tags')
				if (Array.isArray(stored)) {
					if (!this.labelOptionsEdit) {
						this.labelOptionsEdit = {
							inputLabel: 'Labels',
							multiple: true,
							options: [],
						}
					}
					this.labelOptionsEdit.options = [...stored]
				} else {
					this.getAllTags()
				}
			} catch (e) {
				console.error('Failed to handle UploadFiles closed', e)
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		getModalTitle() {
			// For new objects, show "Create Publication"
			if (this.isNewObject) {
				return t('opencatalogi', 'Create Publication')
			}

			if (!this.currentObject) return t('opencatalogi', 'View Object')

			const name =
				this.currentObject['@self']?.name
				|| this.currentObject.name
				|| this.currentObject.title
				|| this.currentObject.id
				|| 'Untitled'

			// Try to get schema name from the object itself
			let schemaName = 'Publication'
			const rawSchema =
				this.currentObject.schema ?? this.currentObject['@self']?.schema

			if (rawSchema && typeof rawSchema === 'object') {
				schemaName =
					rawSchema.title
					|| rawSchema.name
					|| rawSchema.id
					|| 'Publication'
			} else if (rawSchema != null && rawSchema !== '') {
				const match = objectStore.availableSchemas.find(
					(s) => Number(s.id) === Number(rawSchema),
				)
				schemaName = match?.title || match?.name || String(rawSchema)
			}

			return `${name} (${schemaName})`
		},

		/**
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 * @spec openspec/changes/object-modal-locks-while-saving/specs/generic-object-modals/spec.md#requirement-the-object-dialog-locks-while-it-saves-gom-006
		 */
		closeModal() {
			// Clear state first
			this.activeTab = 0
			this.selectedProperty = null
			this.closingAfterSave = false

			// Clear Files tab state
			this.activeAttachment = null
			objectStore.selectedAttachments = []
			this.publishLoading = []
			this.depublishLoading = []
			this.fileIdsLoading = []

			// Clear selection flow state
			this.selectedCatalog = null
			this.selectedRegister = null
			this.selectedSchema = null
			this.showProperties = false

			// Clear label editing state
			this.editingTags = null
			this.editedTags = []

			// Close modal
			navigationStore.setModal(null)
		},

		/**
		 * Close the dialog when it asks to be closed, unless it is locked: a save that is running would then set the object, lock and close timer of the next dialog opened.
		 *
		 * @param {boolean} isOpen Whether the dialog stays open.
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 * @spec openspec/changes/object-modal-locks-while-saving/specs/generic-object-modals/spec.md#requirement-the-object-dialog-locks-while-it-saves-gom-006
		 */
		handleDialogClose(isOpen) {
			if (!isOpen && !this.isLocked) {
				this.closeModal()
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		proceedToProperties() {
			this.showProperties = true
		},

		/**
		 * @param schema
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		hasSchemaReadRight(schema) {
			// While user groups are still loading, show all schemas
			if (this.currentUserGroups === null) {
				return true
			}
			const auth = schema.authorization
			// No authorization rules means everyone has access
			if (
				!auth
				|| !auth.read
				|| !Array.isArray(auth.read)
				|| auth.read.length === 0
			) {
				return true
			}
			// Admin group always has full access
			if (this.currentUserGroups.includes('admin')) {
				return true
			}
			// Check if user belongs to any group that has read permission
			return auth.read.some((entry) => {
				if (typeof entry === 'string') {
					return this.currentUserGroups.includes(entry)
				}
				// Complex entry with match conditions — check group membership only
				if (entry && typeof entry === 'object' && entry.group) {
					return this.currentUserGroups.includes(entry.group)
				}
				return true
			})
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		applyInitialTabFromTransferData() {
			const data = navigationStore.getTransferData()
			if (data && typeof data === 'object' && data.initialTab === 'files') {
				// Defer until AppTabs has finished its own mount-time activation,
				// otherwise the `active` attribute on the Properties tab wins.
				this.$nextTick(() => {
					this.activeTab = 2
				})
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		async initializeData() {
			if (!this.currentObject) {
				// For new objects, initialize with empty form data and auto-select if possible
				this.formData = {}

				const catalogs = objectStore.getCollection('catalog').results

				// Check if we have a catalogSlug route param
				const catalogSlug = this.$route.params.catalogSlug
				if (catalogSlug) {
					// Find catalog by slug
					const matchingCatalog = catalogs.find(
						(catalog) => catalog.slug === catalogSlug,
					)
					if (matchingCatalog) {
						this.selectedCatalog = {
							id: matchingCatalog.id,
							label: matchingCatalog.title,
						}
					}
				} else if (catalogs.length === 1) {
					// If no catalog found by slug and only one catalog exists, auto-select it
					this.selectedCatalog = {
						id: catalogs[0].id,
						label: catalogs[0].title,
					}
				}

				// Auto-select register and schema if only one option exists.
				// Existing watchers on selectedCatalog/selectedRegister handle
				// the cascading updates, so a single tick is sufficient.
				await this.$nextTick()
				if (this.registerOptions.length === 1) {
					this.selectedRegister = this.registerOptions[0]
					await this.$nextTick()
					if (this.schemaOptions.length === 1) {
						this.selectedSchema = this.schemaOptions[0]
					}
				}

				return
			}

			const initial = this.currentObject
			const filtered = {}
			for (const key in initial) {
				if (key !== '@self' && key !== 'id') {
					// Ensure we have a safe copy of the value
					try {
						filtered[key] = JSON.parse(JSON.stringify(initial[key]))
					} catch (e) {
						// If JSON serialization fails, use the original value
						filtered[key] = initial[key]
					}
				}
			}

			// Ensure formData is always an object, never an array
			this.formData = {}
			// Create a safe copy for formData
			try {
				const parsedData = JSON.parse(JSON.stringify(filtered))
				// Explicitly ensure it's an object
				if (typeof parsedData === 'object' && !Array.isArray(parsedData)) {
					this.formData = parsedData
				} else {
					this.formData = { ...filtered }
				}
			} catch (e) {
				// Fallback if JSON serialization fails
				this.formData = { ...filtered }
			}

			// Ensure themes are properly initialized as an array of IDs
			if (this.formData.themes && Array.isArray(this.formData.themes)) {
				// Convert any theme objects back to IDs if needed
				this.formData.themes = this.formData.themes.map((theme) =>
					typeof theme === 'object' ? theme.id : theme,
				)
			}
		},

		/**
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 * @spec openspec/changes/object-modal-locks-while-saving/specs/generic-object-modals/spec.md#requirement-the-object-dialog-locks-while-it-saves-gom-006
		 */
		async saveObject() {
			// Block saving while required schema fields are still empty,
			// or any populated field has an active validation error.
			if (!this.canSave) {
				this.showRequiredFieldError = true
				return
			}

			this.isSaving = true

			try {
				const isCreating = this.isNewObject

				// For new objects, validate we have the required selections
				if (
					isCreating
					&& (!this.selectedSchema
						|| !this.selectedRegister
						|| !this.selectedCatalog)
				) {
					return
				}

				let objectData
				let endpoint
				let method

				if (isCreating) {
					// Create a new object using openregister API
					// For new objects, build complete object with all schema properties
					objectData = this.buildCompleteObjectData()
					endpoint = `/index.php/apps/openregister/api/objects/${this.selectedRegister.id}/${this.selectedSchema.id}`
					method = 'POST'
				} else {
					// Update existing object using openregister API
					// For existing objects, merge current object with all schema properties
					objectData = this.buildCompleteObjectData()
					// Get register and schema info from the current object
					const { registerId, schemaId } = this.getRegisterSchemaIds(
						this.currentObject,
					)
					const objectId =
						this.currentObject['@self']?.id || this.currentObject.id
					endpoint = `/index.php/apps/openregister/api/objects/${registerId}/${schemaId}/${objectId}`
					method = 'PUT'
				}

				const response = await fetch(endpoint, {
					method,
					headers: {
						'Content-Type': 'application/json',
					},
					body: JSON.stringify(objectData),
				})

				if (!response.ok) {
					const errorText = await response.text()
					throw new Error(
						`Failed to ${isCreating ? 'create' : 'update'} publication: ${response.status} ${response.statusText} - ${errorText}`,
					)
				}

				const result = await response.json()
				const schema = objectStore.availableSchemas.find(
					(schema) => schema.id === Number(result['@self'].schema),
				)
				// Set the newly created/updated object as active in the object store
				objectStore.setActiveObject('publication', {
					...result,
					'@self': { ...result['@self'], schema },
				})

				// Clear form data since we now have the saved object
				this.formData = {}

				// Refresh the publications list
				catalogStore.fetchPublications()
				dispatchObjectsChanged({
					register: result['@self'].register,
					schema: result['@self'].schema,
					id: result['@self'].id,
				})

				// This save bypasses the library's object store, which is what
				// normally tells the walkthrough an object was created.
				if (isCreating) {
					window.dispatchEvent(
						new CustomEvent('cn-walkthrough:object-created', {
							detail: {
								register: this.selectedRegister.slug,
								schema: this.selectedSchema.slug,
								object: result,
							},
						}),
					)
				}

				// Close modal for edit mode, keep open for create mode (which transitions to edit mode)
				if (!isCreating) {
					this.closingAfterSave = true
					setTimeout(() => {
						this.closeModal()
					}, 1000)
				}
			} catch (e) {
				console.error('Save error:', e)
			} finally {
				this.isSaving = false
			}
		},

		// Property validation and editing methods
		/**
		 * @param key
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		getPropertyDisplayName(key) {
			// Ensure we always have a valid key
			if (!key || typeof key !== 'string') {
				console.warn('Invalid key passed to getPropertyDisplayName:', key)
				return 'Unknown Property'
			}

			const schemaProperties = this.getSchemaProperties()
			const schemaProperty = schemaProperties[key]

			// Return the title if it exists and is not empty or just "new" (placeholder)
			const title = schemaProperty?.title
			if (
				title
				&& typeof title === 'string'
				&& title.trim() !== ''
				&& title.trim().toLowerCase() !== 'new'
			) {
				return title
			}

			return key
		},

		/**
		 * @param key
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		getMarkdownEditorOptions(key) {
			return {
				placeholder: this.getPropertyDisplayName(key),
				minHeight: '200px',
				language: 'en-US',
				hideModeSwitch: true, // Hide the markdown/wysiwyg mode switch
				toolbarItems: [
					['heading', 'bold', 'italic', 'strike'],
					['hr', 'quote'],
					['ul', 'ol', 'task', 'indent', 'outdent'],
					['table', 'image', 'link'],
					['code', 'codeblock'],
				],

				viewer: true, // Enable WYSIWYG mode
				initialEditType: 'wysiwyg', // Start in WYSIWYG mode
				// Hook into the editor events to remove borders after initialization
				hooks: {
					addImageBlobHook: () => false, // Disable image uploads
				},

				events: {
					load: (editor) => {
						// Remove borders after the editor is fully loaded
						this.$nextTick(() => {
							this.removeBordersFromEditor(editor)
						})
					},

					changeMode: (editor) => {
						// Remove borders when mode changes
						this.$nextTick(() => {
							this.removeBordersFromEditor(editor)
						})
					},
				},
			}
		},

		/**
		 * @param editor
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		removeBordersFromEditor(editor) {
			try {
				// Get the editor container
				const editorEl = editor.getEl()
				if (editorEl) {
					// Remove borders from all nested elements
					const allElements = editorEl.querySelectorAll('*')
					allElements.forEach((el) => {
						el.style.border = 'none'
						el.style.borderWidth = '0'
						el.style.borderStyle = 'none'
						el.style.borderColor = 'transparent'
						el.style.outline = 'none'
						el.style.boxShadow = 'none'
					})

					// Also remove from the container itself
					editorEl.style.border = 'none'
					editorEl.style.borderWidth = '0'
					editorEl.style.borderStyle = 'none'
					editorEl.style.borderColor = 'transparent'
					editorEl.style.outline = 'none'
					editorEl.style.boxShadow = 'none'
				}
			} catch (error) {
				console.warn('Could not remove borders from editor:', error)
			}
		},

		// Files tab methods
		/**
		 * Open a file in the Nextcloud Files app
		 *
		 * @param {object} file - The file object to open
		 */
		/**
		 * @param file
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		openFile(file) {
			const dirPath = file.path.substring(0, file.path.lastIndexOf('/'))
			const cleanPath = dirPath.replace(/^\/admin\/files\//, '/')
			const filesAppUrl = `/index.php/apps/files/files/${file.id}?dir=${encodeURIComponent(cleanPath)}&openfile=true`
			window.open(filesAppUrl, '_blank')
		},

		/**
		 * Format file size for display
		 *
		 * @param {number} bytes - The file size in bytes
		 * @return {string} The formatted file size
		 */
		/**
		 * @param bytes
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		formatFileSize(bytes) {
			const sizes = ['Bytes', 'KB', 'MB', 'GB', 'TB']
			if (bytes === 0) return 'n/a'
			const i = parseInt(Math.floor(Math.log(bytes) / Math.log(1024)))
			if (i === 0 && sizes[i] === 'Bytes') return '< 1 KB'
			if (i === 0) return bytes + ' ' + sizes[i]
			return (bytes / Math.pow(1024, i)).toFixed(1) + ' ' + sizes[i]
		},

		/**
		 * @param checked
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		toggleSelectAllFiles(checked) {
			if (checked) {
				// Add all current page files to selection
				this.paginatedFiles.forEach((file) => {
					if (!objectStore.selectedAttachments.includes(file.id)) {
						objectStore.selectedAttachments.push(file.id)
					}
				})
			} else {
				// Remove all current page files from selection
				const currentPageIds = this.paginatedFiles.map((file) => file.id)
				objectStore.selectedAttachments =
					objectStore.selectedAttachments.filter(
						(id) => !currentPageIds.includes(id),
					)
			}
		},

		/**
		 * @param fileId
		 * @param checked
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		toggleFileSelection(fileId, checked) {
			if (checked) {
				if (!objectStore.selectedAttachments.includes(fileId)) {
					objectStore.selectedAttachments.push(fileId)
				}
			} else {
				objectStore.selectedAttachments =
					objectStore.selectedAttachments.filter((id) => id !== fileId)
			}
		},

		/**
		 * @param page
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		onFilesPageChanged(page) {
			if (!this.currentObject) return
			return this.refreshFiles({
				_page: page,
				_limit: this.filesCurrentPageSize,
			})
		},

		/**
		 * @param pageSize
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		onFilesPageSizeChanged(pageSize) {
			if (!this.currentObject) return
			return this.refreshFiles({ _page: 1, _limit: pageSize })
		},

		/**
		 * @param params
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		async refreshFiles(params = {}) {
			const { registerId, schemaId } = this.getRegisterSchemaIds(
				this.currentObject,
			)
			await objectStore.fetchRelatedData(
				'publication',
				this.currentObject.id,
				'files',
				params,
				{
					source: 'openregister',
					schema: schemaId,
					register: registerId,
				},
			)
		},

		/**
		 * @param operation
		 * @param predicate
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		massSelectedFiles(operation, predicate) {
			const selected = objectStore.selectedAttachments || []
			if (selected.length === 0) return
			const ids = (this.paginatedFiles || [])
				.filter((f) => selected.includes(f.id) && predicate(f))
				.map((f) => f.id)
			if (ids.length === 0) return
			navigationStore.setDialog('massAttachment', {
				operation,
				attachments: ids,
			})
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		publishSelectedFiles() {
			this.massSelectedFiles('publish', (f) => !f.accessUrl && !f.downloadUrl)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		depublishSelectedFiles() {
			this.massSelectedFiles('depublish', (f) => f.accessUrl || f.downloadUrl)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		async deleteSelectedFiles() {
			if (objectStore.selectedAttachments.length === 0) return

			let changed = null
			try {
				this.fileIdsLoading = [...objectStore.selectedAttachments]

				const selectedFiles = this.paginatedFiles.filter((item) =>
					objectStore.selectedAttachments.includes(item.id),
				)
				const { registerId, schemaId } = this.getRegisterSchemaIds(
					this.currentObject,
				)

				for (const file of selectedFiles) {
					const endpoint = generateUrl(
						'/apps/openregister/api/objects/{registerId}/{schemaId}/{objectId}/files/{fileId}',
						{
							registerId,
							schemaId,
							objectId: this.currentObject.id,
							fileId: file.id,
						},
					)
					const response = await fetch(endpoint, { method: 'DELETE' })
					if (!response.ok) {
						throw new Error(
							`Failed to delete file ${file.title || file.name}: ${response.statusText}`,
						)
					}
					changed = {
						register: registerId,
						schema: schemaId,
						id: this.currentObject.id,
					}
				}

				await this.refreshFiles()
				catalogStore.fetchPublications()
				objectStore.selectedAttachments = []
			} catch (error) {
				console.error('Failed to delete selected files:', error)
			} finally {
				this.fileIdsLoading = []
				// A partial delete still changes the file count.
				if (changed) {
					dispatchObjectsChanged(changed)
				}
			}
		},

		/**
		 * Dim the files a moment before a change by someone else is shown, so the user sees that more happened.
		 * The caller ends the dimming once the change is on screen.
		 *
		 * @return {Promise<void>} Resolves when the change may be shown.
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		announceFilesChange() {
			this.filesAnnouncing = true
			return new Promise((resolve) =>
				setTimeout(resolve, FILES_CHANGE_HOLD_MS),
			)
		},

		/**
		 * Check the files on screen for changes by others. Skipped while the tab is hidden, while labels are being
		 * edited, while a file action runs, or while a check still runs, so a change never lands under the user's hands.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/generic-object-modals/spec.md
		 */
		async pollFiles() {
			const busy =
				this.filesPolling
				|| this.editingTags !== null
				|| this.publishLoading.length > 0
				|| this.depublishLoading.length > 0
				|| this.fileIdsLoading.length > 0
			if (busy || document.visibilityState === 'hidden') {
				return
			}
			this.filesPolling = true
			try {
				await objectStore.refreshFilesInPlace([], {
					hold: this.announceFilesChange,
				})
			} finally {
				this.filesAnnouncing = false
				this.filesPolling = false
			}
		},

		// action: 'publish' | 'depublish' | 'delete'
		/**
		 * @param file
		 * @param action
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		async runFileAction(file, action) {
			const loadingList =
				action === 'delete' ? 'fileIdsLoading' : `${action}Loading`
			try {
				this[loadingList].push(file.id)
				const { registerId, schemaId } = this.getRegisterSchemaIds(
					this.currentObject,
				)
				if (action === 'delete') {
					const endpoint = generateUrl(
						'/apps/openregister/api/objects/{registerId}/{schemaId}/{objectId}/files/{fileId}',
						{
							registerId,
							schemaId,
							objectId: this.currentObject.id,
							fileId: file.id,
						},
					)
					const response = await fetch(endpoint, { method: 'DELETE' })
					if (!response.ok) {
						throw new Error(
							`Failed to ${action} file: ${response.statusText}`,
						)
					}
				} else {
					// OpenRegister retired the per-file publish routes; the batch endpoint, with this file only, replaces them.
					await runSingleFileAction(
						{
							registerId,
							schemaId,
							objectId: this.currentObject.id,
							fileId: file.id,
						},
						action,
					)
				}
				if (action === 'delete') {
					dispatchObjectsChanged({
						register: registerId,
						schema: schemaId,
						id: this.currentObject.id,
					})
					await this.refreshFiles()
					catalogStore.fetchPublications()
				} else {
					// Only this file's row changes: re-read it in the background, without the loading screen. When
					// someone else changed files meanwhile, the table dims a moment before showing it all.
					try {
						await objectStore.refreshFilesInPlace([file.id], {
							hold: this.announceFilesChange,
						})
					} finally {
						this.filesAnnouncing = false
					}
				}
			} catch (error) {
				console.error(`Failed to ${action} file:`, error)
			} finally {
				this[loadingList] = this[loadingList].filter((id) => id !== file.id)
			}
		},

		/**
		 * @param file
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		publishFile(file) {
			return this.runFileAction(file, 'publish')
		},

		/**
		 * @param file
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		depublishFile(file) {
			return this.runFileAction(file, 'depublish')
		},

		/**
		 * @param file
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		deleteFile(file) {
			return this.runFileAction(file, 'delete')
		},

		/**
		 * @param file
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		editFileLabels(file) {
			this.editingTags = file.id
			this.editedTags = file.labels || []
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		cancelFileLabelEditing() {
			this.editingTags = null
			this.editedTags = []
		},

		/**
		 * @param newTag
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		addNewTag(newTag) {
			if (!newTag) return
			if (
				!this.labelOptionsEdit.options
				|| !Array.isArray(this.labelOptionsEdit.options)
			) {
				this.labelOptionsEdit.options = []
			}
			if (!this.labelOptionsEdit.options.includes(newTag)) {
				this.labelOptionsEdit.options = [
					...this.labelOptionsEdit.options,
					newTag,
				]
			}
			if (!this.editedTags || !Array.isArray(this.editedTags)) {
				this.editedTags = []
			}
			if (!this.editedTags.includes(newTag)) {
				this.editedTags = [...this.editedTags, newTag]
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		async getAllTags() {
			this.tagsLoading = true
			try {
				const response = await fetch(
					'/index.php/apps/openregister/api/tags',
					{ method: 'get' },
				)
				const data = await response.json()

				const newLabelOptionsEdit = []
				const tags = data.map((tag) => tag)
				newLabelOptionsEdit.push(...tags)

				this.labelOptionsEdit.options = newLabelOptionsEdit
			} catch (error) {
				console.error('Error fetching tags:', error)
			} finally {
				this.tagsLoading = false
			}
		},

		/**
		 * @param file
		 * @param editedTags
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		async saveTags(file, editedTags) {
			try {
				const publication = this.currentObject
				const { registerId, schemaId } =
					this.getRegisterSchemaIds(publication)

				// Update file tags using the same approach as PublicationDetail.vue
				const endpoint = `/index.php/apps/openregister/api/objects/${registerId}/${schemaId}/${publication.id}/files/${file.id}`

				const response = await fetch(endpoint, {
					method: 'PUT',
					headers: {
						'Content-Type': 'application/json',
					},
					body: JSON.stringify({
						tags: editedTags,
					}),
				})

				if (!response.ok) {
					throw new Error(
						`Failed to update file tags: ${response.statusText}`,
					)
				}

				// Refresh files list with publication data
				const publicationData = {
					source: 'openregister',
					schema: schemaId,
					register: registerId,
				}
				await objectStore.fetchRelatedData(
					'publication',
					this.currentObject.id,
					'files',
					{},
					publicationData,
				)

				this.editingTags = null
				this.editedTags = []
			} catch (error) {
				console.error('Error saving tags:', error)
			}
		},

		// Utility method to get register and schema IDs from publication object
		/**
		 * @param publication
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		getRegisterSchemaIds(publication) {
			const registerId =
				typeof publication['@self'].register === 'object'
					? publication['@self'].register?.id
						|| publication['@self'].register?.uuid
					: publication['@self'].register
			const schemaId =
				typeof publication['@self'].schema === 'object'
					? publication['@self'].schema?.id
						|| publication['@self'].schema?.uuid
					: publication['@self'].schema
			return { registerId, schemaId }
		},

		// Action button methods
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		uploadFiles() {
			// Open the upload files modal (same as in PublicationDetail.vue)
			navigationStore.setDialog('uploadFiles')
		},

		/**
		 * @param object
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		shouldShowPublishAction(object) {
			if (!object) return false
			const now = new Date()
			const published = object.publicationDate
				? new Date(object.publicationDate)
				: null
			const depublished = object.depublicationDate
				? new Date(object.depublicationDate)
				: null

			if (depublished && depublished < now) return true // currently depublished
			if (!published && !depublished) return true // never published
			if (!depublished && published && published > now) return true // scheduled but not yet live
			return false
		},

		/**
		 * @param object
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		shouldShowDepublishAction(object) {
			if (!object) return false
			const now = new Date()
			const published = object.publicationDate
				? new Date(object.publicationDate)
				: null
			const depublished = object.depublicationDate
				? new Date(object.depublicationDate)
				: null

			// Currently live: published in the past and not yet depublished
			return !!(
				published
				&& published <= now
				&& (!depublished || depublished > now)
			)
		},

		/**
		 * @param dialog
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		openSingleObjectDialog(dialog) {
			if (!this.currentObject) return
			objectStore.setSelectedObjects([
				{
					...this.currentObject,
					id: this.currentObject['@self']?.id || this.currentObject.id,
				},
			])
			navigationStore.setDialog(dialog)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		singlePublishObject() {
			this.openSingleObjectDialog('massPublishObjects')
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		singleDepublishObject() {
			this.openSingleObjectDialog('massDepublishObjects')
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		singleDeleteObject() {
			this.openSingleObjectDialog('massDeleteObject')
		},

		// Schema handling methods
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		getSchemaProperties() {
			let properties = {}

			const findSchema = (schemaId) =>
				objectStore.availableSchemas.find(
					(schema) =>
						String(schema.id) === String(schemaId)
						|| schema.uuid === schemaId
						|| schema.slug === schemaId,
				)

			// For new objects, use the selected schema
			if (this.isNewObject && this.selectedSchema) {
				const fullSchema = findSchema(this.selectedSchema.id)
				properties = fullSchema?.properties || {}
			} else if (this.currentObject && this.currentObject['@self']?.schema) {
				// For existing objects, try to get schema from the object's schema reference
				const schemaRef = this.currentObject['@self'].schema

				// If schema is already an extended object, use its properties directly
				if (
					typeof schemaRef === 'object'
					&& schemaRef !== null
					&& schemaRef.properties
				) {
					return schemaRef.properties
				}

				// Handle both object and string schema references
				// @self.schema can be a UUID string, numeric ID, or slug — match against all
				const schemaId =
					typeof schemaRef === 'object' && schemaRef !== null
						? schemaRef.id || schemaRef.uuid
						: schemaRef

				if (schemaId) {
					const fullSchema = findSchema(schemaId)
					if (fullSchema?.properties) {
						properties = fullSchema.properties
					}
				}
			}

			return properties
		},

		// Helper method to rebuild object with schema properties after API operations
		/**
		 * @param apiResult
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		rebuildObjectWithSchemaProperties(apiResult) {
			// Start with the API result merged with current object
			const mergedObject = {
				...this.currentObject,
				...apiResult,
				'@self': {
					...this.currentObject['@self'],
					...apiResult['@self'],
				},
			}

			// Get schema properties to ensure we don't lose any
			const schemaProperties = this.getSchemaProperties()

			// Add missing schema properties with default values
			for (const [key, schemaProperty] of Object.entries(schemaProperties)) {
				if (!Object.hasOwn(mergedObject, key)) {
					// Add with appropriate default value based on type
					let defaultValue = ''
					switch (schemaProperty.type) {
						case 'string':
							defaultValue = schemaProperty.const || ''
							break
						case 'number':
						case 'integer':
							defaultValue = 0
							break
						case 'boolean':
							defaultValue = false
							break
						case 'array':
							defaultValue = []
							break
						case 'object':
							defaultValue = {}
							break
						default:
							defaultValue = ''
					}
					mergedObject[key] = defaultValue
				}
			}

			return mergedObject
		},

		/**
		 * Clean formData to ensure it's a proper object with correct property keys
		 *
		 * @return {object} Cleaned form data object
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		cleanFormData() {
			const cleaned = {}

			// If formData is somehow an array, convert it properly
			if (Array.isArray(this.formData)) {
				// This should never happen, but just in case
				return {}
			}

			// Copy all valid properties from formData
			for (const [key, value] of Object.entries(this.formData || {})) {
				// Only include valid property names:
				// - Must be a string
				// - Must not be empty
				// - Must not be purely numeric (array indices)
				// - Must not be special Vue/internal keys
				if (
					typeof key === 'string'
					&& key.length > 0
					&& !/^\d+$/.test(key)
					&& !key.startsWith('_')
					&& !key.startsWith('$')
				) {
					cleaned[key] = value
				}
			}

			return cleaned
		},

		/**
		 * Build complete object data including all schema properties
		 *
		 * @return {object} Complete object with all properties from schema and current object
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		buildCompleteObjectData() {
			const schemaProperties = this.getSchemaProperties()
			const cleanedFormData = this.cleanFormData()
			const currentObjectData = this.currentObject || {}

			// Start with current object data (excluding id but keeping @self for updates)
			const objectData = {}
			for (const [key, value] of Object.entries(currentObjectData)) {
				if (key !== 'id') {
					objectData[key] = value
				}
			}

			// Add all schema properties with appropriate values
			for (const [propertyKey, schemaProperty] of Object.entries(
				schemaProperties,
			)) {
				if (Object.hasOwn(cleanedFormData, propertyKey)) {
					// Check if property was marked for deletion (undefined)
					if (cleanedFormData[propertyKey] === undefined) {
						// For schema properties, don't include undefined values - let backend handle defaults
						// This effectively removes the property from the payload
						delete objectData[propertyKey]
					} else {
						// Use edited value from formData; normalize arrays if schema type is array
						const formValue = cleanedFormData[propertyKey]
						if (schemaProperty.type === 'array') {
							let normalized
							if (Array.isArray(formValue)) {
								normalized = formValue
							} else if (typeof formValue === 'string') {
								normalized = formValue
									.split(/ *, */g)
									.filter(Boolean)
							} else if (formValue === null) {
								normalized = null
							} else if (formValue === false) {
								// Edge case: some inputs may pass boolean false; treat as empty array
								normalized = []
							} else {
								normalized = [String(formValue)].filter(Boolean)
							}
							objectData[propertyKey] = normalized
						} else {
							objectData[propertyKey] = formValue
						}
					}
				} else if (Object.hasOwn(currentObjectData, propertyKey)) {
					// Keep existing value from current object
					objectData[propertyKey] = currentObjectData[propertyKey]
				} else {
					// Property doesn't exist, set appropriate default or null
					let defaultValue = null

					// Only set non-null defaults for specific cases
					switch (schemaProperty.type) {
						case 'string':
							defaultValue = schemaProperty.const || null
							break
						case 'number':
						case 'integer':
							defaultValue = null // Let backend handle defaults
							break
						case 'boolean':
							defaultValue = null // Let backend handle defaults
							break
						case 'array':
							defaultValue = null // Let backend handle defaults
							break
						case 'object':
							defaultValue = null // Let backend handle defaults
							break
						default:
							defaultValue = null
					}

					objectData[propertyKey] = defaultValue
				}
			}

			// Also include any edited properties that might not be in the schema
			// But only include valid property names (not numeric indices) and not undefined values
			for (const [key, value] of Object.entries(cleanedFormData)) {
				if (
					!Object.hasOwn(schemaProperties, key)
					&& typeof key === 'string'
					&& key.length > 0
					&& !/^\d+$/.test(key)
					&& value !== undefined
				) {
					// Don't include properties marked for deletion
					objectData[key] = value
				}
			}

			return objectData
		},

		// Property dropping methods
		/**
		 * @param key
		 * @param value
		 * @spec openspec/specs/retrofit-2026-05-26-object-modals/spec.md#requirement-schema-driven-form-editing-req-objm-002
		 */
		canDropProperty(key, value) {
			// Don't show drop button for metadata properties
			if (key === '@self' || key === 'id') {
				return false
			}

			// Don't show drop button for const or immutable properties
			if (this.isConstantOrImmutable(key)) {
				return false
			}

			// Hide the X when there's effectively nothing to clear. Use the
			// resolved value (formData override falls back to the persisted
			// object value) so a property cleared in the form drops the X.
			const resolved = formValue(this.formData, this.currentObject, key)
			if (resolved === null || resolved === undefined || resolved === '')
				return false
			if (Array.isArray(resolved) && resolved.length === 0) return false
			if (typeof resolved === 'object' && Object.keys(resolved).length === 0)
				return false
			return true
		},

		/**
		 * Check if a property is constant or immutable
		 *
		 * @param {string} key - Property key
		 * @return {boolean} True if property is constant or immutable
		 */
		/**
		 * @param key
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		isConstantOrImmutable(key) {
			const schemaProperties = this.getSchemaProperties()
			const schemaProperty = schemaProperties[key]

			// Check by property name patterns (case insensitive)
			const immutablePatterns = ['immutable', 'readonly', 'constant']
			const isImmutableByName = immutablePatterns.some((pattern) =>
				key.toLowerCase().includes(pattern),
			)

			if (schemaProperty) {
				const isConstant = schemaProperty.const !== undefined
				const isImmutable =
					schemaProperty.readOnly === true
					|| schemaProperty.immutable === true

				// Debug: Log all detection methods
				if (process.env.NODE_ENV === 'development') {
					// eslint-disable-next-line no-console
					console.log(`Property ${key} detection:`, {
						isConstant,
						isImmutable,
						isImmutableByName,
						schemaProperty,
					})
				}

				return isConstant || isImmutable || isImmutableByName
			}

			return isImmutableByName
		},

		/**
		 * @param key
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		getDropPropertyTooltip(key) {
			const schemaProperties = this.getSchemaProperties()
			const isSchemaProperty = Object.hasOwn(schemaProperties, key)

			if (isSchemaProperty) {
				return `Reset '${this.getPropertyDisplayName(key)}' to empty value`
			} else {
				return `Remove '${this.getPropertyDisplayName(key)}' property completely`
			}
		},

		/**
		 * @param key
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		dropProperty(key) {
			const schemaProperties = this.getSchemaProperties()
			const isSchemaProperty = Object.hasOwn(schemaProperties, key)

			if (isSchemaProperty) {
				// Clear the value: null for primitives, empty container for
				// arrays/objects. `null`/`''` is what the validator and the
				// display logic both treat as empty, so the X-button gate
				// (canDropProperty) hides itself afterward.
				const schemaProperty = schemaProperties[key]
				let cleared = null
				switch (schemaProperty.type) {
					case 'array':
						cleared = []
						break
					case 'object':
						cleared = {}
						break
					default:
						cleared = null
				}
				this.formData[key] = cleared
			} else {
				// For non-schema properties, remove completely from formData
				if (this.formData[key] !== undefined) {
					delete this.formData[key]
				}

				// If it was in the original object, we need to track its removal
				// We'll set it to a special marker that indicates deletion
				if (this.currentObject && Object.hasOwn(this.currentObject, key)) {
					this.formData[key] = undefined
				}
			}

			// Clear selection if this property was selected
			if (this.selectedProperty === key) {
				this.selectedProperty = null
			}
		},

		// Property-cell helpers used by CnPropertiesTab template

		/**
		 * Bridge between CnPropertiesTab's `update:property-value` event and `formData`.
		 *
		 * @param {{ key: string, value: * }} payload - The property key and its new value.
		 */
		/**
		 * @param root0
		 * @param root0.key
		 * @param root0.value
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		onPropertyValueUpdate({ key, value }) {
			if (!this.formData || Array.isArray(this.formData)) {
				this.formData = {}
			}
			this.formData[key] = value
		},

		/**
		 * Pre-fill formData with schema `default` / `const` values for properties
		 * the user hasn't already touched. Called when a schema is selected for
		 * a new object so visible inputs aren't empty.
		 *
		 * @param {object} schema - The schema whose properties to seed from.
		 */
		/**
		 * @param schema
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		applySchemaDefaults(schema) {
			const props = schema?.properties || {}
			for (const [key, prop] of Object.entries(props)) {
				if (!prop) continue
				if (prop.hideOnForm === true) continue
				if (Object.hasOwn(this.formData, key)) continue
				if (prop.default !== undefined) {
					this.formData[key] = prop.default
				} else if (prop.const !== undefined) {
					this.formData[key] = prop.const
				}
			}
		},

		/**
		 * @param root0
		 * @param root0.propertyKey
		 * @param root0.editor
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		onEditorLoad({ propertyKey, editor }) {
			this.markdownEditors[propertyKey] = editor
		},

		/**
		 * @param root0
		 * @param root0.propertyKey
		 * @param root0.onUpdate
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		onEditorBlur({ propertyKey, onUpdate }) {
			onUpdate(this.getMarkdownContent(this.markdownEditors[propertyKey]))
		},

		/**
		 * Whether a schema property should render with the Toast UI markdown editor.
		 *
		 * @param {object} schemaProp - The JSON-schema entry for the property.
		 * @return {boolean}
		 */
		isMarkdownProperty(schemaProp) {
			return !!(
				schemaProp
				&& schemaProp.type === 'string'
				&& schemaProp.format === 'markdown'
			)
		},

		/**
		 * Extract the current content from a Toast UI Editor instance, preferring markdown.
		 *
		 * @param {object} editorInstance - The Toast UI Editor instance from `@load`.
		 * @return {string}
		 */
		/**
		 * @param editorInstance
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		getMarkdownContent(editorInstance) {
			try {
				if (
					editorInstance
					&& typeof editorInstance.getMarkdown === 'function'
				) {
					return editorInstance.getMarkdown()
				}
				if (editorInstance && typeof editorInstance.getHTML === 'function') {
					return editorInstance.getHTML()
				}
				return typeof editorInstance === 'string' ? editorInstance : ''
			} catch (error) {
				console.warn('Error getting content from markdown editor:', error)
				return ''
			}
		},
	},
}
</script>

<style scoped>
/* ViewObject-specific overrides only */

.multi-actions-container {
	display: flex;
	justify-content: flex-end;
	margin-bottom: 10px;
}

/* Actions header cell styling for toggle button */
.actions-header-cell {
	text-align: end !important;
	vertical-align: middle !important;
	padding-inline-end: 8px !important;
}

/* Toggle button styling */
.eye-toggle-btn {
	float: inline-end;
	margin: 0;
}

/* Inline editing styles */
.viewTableRow {
	cursor: pointer;
	transition: background-color 0.2s ease;
}

.viewTableRow:hover {
	background-color: var(--color-background-hover);
}

.viewTableRow.selected-row {
	background-color: var(--color-primary-light);
}

.viewTableRow.edited-row {
	background-color: var(--color-success-light);
	border-inline-start: 3px solid var(--color-success);
}

.viewTableRow.edited-row.selected-row {
	background-color: var(--color-primary-light);
	border-inline-start: 3px solid var(--color-success);
}

.viewTableRow.property-invalid {
	background-color: var(--color-error-light);
	border-inline-start: 4px solid var(--color-error);
}

.viewTableRow.property-warning {
	background-color: var(--color-warning-light);
	border-inline-start: 4px solid var(--color-warning);
}

.viewTableRow.property-new {
	background-color: var(--color-primary-element-light);
	border-inline-start: 4px solid var(--color-primary-element);
}

.viewTableRow.property-valid {
	border-inline-start: 4px solid var(--color-success);
}

.prop-cell-content {
	display: flex;
	align-items: center;
	gap: 8px;
	text-align: start;
}

.value-cell-content {
	display: flex;
	align-items: center;
	justify-content: space-between;
	text-align: start;
	width: 100%;
	flex-wrap: wrap;
}

.value-input-container {
	flex: 1;
	text-align: start;
	padding: 0;
	margin: 0;
	width: 100%;
}

.drop-property-btn {
	opacity: 0.3 !important;
	transition: 0.2s ease !important;
	margin-inline-start: auto;
	flex-shrink: 0;
}

.drop-property-btn:hover {
	opacity: 1 !important;
	background-color: var(--color-error-hover) !important;
	color: white !important;
}

.validation-icon {
	flex-shrink: 0;
}

.error-icon {
	color: var(--color-element-error);
}

.warning-icon {
	color: var(--color-element-warning);
}

.lock-icon {
	color: var(--color-text-lighter);
}

.new-icon {
	color: var(--color-primary-element);
}

.viewTableRow.non-editable-row {
	background-color: var(--color-background-dark);
	cursor: not-allowed;
	opacity: 0.7;
}

.viewTableRow.non-editable-row:hover {
	background-color: var(--color-background-dark);
}

.value-cell {
	position: relative;
	text-align: start;
}

.value-input-container .text-field {
	margin: 0;
	padding: 0;
}

/* Ensure proper alignment for table cells */
.tableColumnConstrained {
	text-align: start;
	align-items: center;
}

.tableColumnExpanded {
	text-align: start;
	align-items: center;
	white-space: normal;
	overflow-wrap: break-word;
}

.json-value {
	max-height: 200px;
	overflow-y: auto;
	white-space: pre-wrap;
	font-family: monospace;
	font-size: 12px;
	background: var(--color-background-dark);
	padding: 8px;
	border-radius: 4px;
	margin: 0;
}

/* File name and status icons layout */
.file-name-container {
	display: flex;
	align-items: center;
	width: 100%;
	gap: 8px;
}

.file-name {
	flex: 1;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.file-status-icons {
	flex-shrink: 0;
}

.warningIcon {
	color: var(--color-element-warning);
}

.publishedIcon {
	color: var(--color-element-success);
}

.tab-title {
	display: flex;
	justify-content: center;
	align-items: center;
	gap: 0.5rem;
}

/* Selection flow styles */
.selectionContainer {
	padding: 2rem;
	display: flex;
	flex-direction: column;
	gap: 2rem;
	max-width: 600px;
	margin: 0 auto;
}

.selectionStep {
	display: flex;
	flex-direction: column;
	gap: 1rem;
	padding: 1.5rem;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	background-color: var(--color-main-background);
}

.selectionStep h3 {
	margin: 0;
	font-size: 1.2rem;
	color: var(--color-main-text);
}

.selectionStep p {
	margin: 0;
	color: var(--color-text-lighter);
	font-size: 0.9rem;
}

.selectionStep:last-child {
	text-align: center;
}

/* Modal header styles */
.modal-header {
	display: flex;
	align-items: center;
	gap: 0.5rem;
}

.modal-title {
	font-weight: 600;
	color: var(--color-main-text);
}

.status-icon {
	flex-shrink: 0;
}

.published-icon {
	color: var(--color-element-success);
}

.draft-icon {
	color: var(--color-element-warning);
}

.depublished-icon {
	color: var(--color-element-error);
}

/* Files info card */
.files-info-card {
	margin-bottom: 1rem;
}

.files-info-card p {
	margin: 0.5rem 0;
}

.files-info-card p:first-child {
	margin-top: 0;
}

.files-info-card p:last-child {
	margin-bottom: 0;
}

/* Modal header styling */
.dialog__name {
	display: flex !important;
	align-items: center !important;
	justify-content: center !important;
	gap: 0.75rem !important;
	margin: 0 !important;
	font-size: 1.25rem !important;
	font-weight: 600 !important;
	text-align: center !important;
}

.dialog__name .status-icon {
	flex-shrink: 0;
}

/* Textarea and Rich content editor specific styles */
.value-input-container .nc-textarea,
.value-input-container .rich-contenteditable {
	width: 100%;
	margin: 0;
}

.value-input-container .rich-contenteditable {
	min-height: 100px;
}

/* Ensure proper spacing for multi-line inputs */
.value-input-container .nc-textarea textarea {
	min-height: 100px;
	resize: vertical;
	white-space: pre-wrap;
	overflow-wrap: break-word;
	overflow-wrap: anywhere;
}

/* Toast UI Editor - Basic Nextcloud Integration */
.value-input-container .toastui-editor-defaultUI {
	font-family: var(--font-face) !important;
	font-size: var(--default-font-size) !important;
	background-color: var(--color-main-background) !important;
	width: 100% !important;
}

/* Toolbar styling */
.value-input-container .toastui-editor-toolbar {
	background-color: var(--color-background-hover) !important;
	border-bottom: 1px solid var(--color-border-dark) !important;
	padding: 8px !important;
}

.value-input-container .toastui-editor-toolbar-icons button {
	color: var(--color-main-text) !important;
	background-color: transparent !important;
	border: none !important;
	border-radius: var(--border-radius) !important;
	padding: 6px !important;
	margin: 2px !important;
}

.value-input-container .toastui-editor-toolbar-icons button:hover {
	background-color: var(--color-background-dark) !important;
}

.value-input-container .toastui-editor-toolbar-icons button.active {
	background-color: var(--color-primary-element) !important;
	color: var(--color-primary-element-text) !important;
}

/* Hide mode switch for WYSIWYG-only */
.value-input-container .toastui-editor-mode-switch {
	display: none !important;
}

/* Editor content styling */
.value-input-container .toastui-editor-contents {
	color: var(--color-main-text) !important;
	font-family: var(--font-face) !important;
}

.value-input-container .ProseMirror {
	background-color: var(--color-main-background) !important;
	color: var(--color-main-text) !important;
	font-family: var(--font-face) !important;
	font-size: var(--default-font-size) !important;
	padding: 12px !important;
	min-height: 200px !important;
}

.input-with-icon {
	display: flex;
	align-items: center;
	gap: 8px;
}

.view-object-datepicker {
	z-index: 12000 !important;
}

/* Label editing styles (from UploadFiles.vue) */
.files-list__row-action-system-tags {
	margin-inline-end: 7px;
	display: flex;
}

.files-list__system-tags {
	--min-size: 32px;
	display: flex;
	flex-wrap: wrap;
	justify-content: flex-start;
	align-items: flex-start;
	gap: 5px;
	min-width: calc(var(--min-size) * 2);
	max-width: 100%;
	list-style: none;
	margin: 0;
	padding: 0;
}

.files-list__system-tag {
	padding: 5px 10px;
	border: 1px solid;
	border-radius: var(--border-radius-pill);
	border-color: var(--color-border);
	color: var(--color-text-maxcontrast);
	min-height: var(--min-size);
	display: inline-block;
	line-height: 1.3;
	text-align: center;
	box-sizing: border-box;
}

.files-list__system-tag:not(:first-child) {
	margin-inline-start: 5px;
}

.editTagsButton {
	margin-inline-end: 3px;
	margin-inline-start: 3px;
}

.fileLabelsContainer {
	display: flex;
	justify-content: space-between;
	text-align: unset;
	align-items: center;
	box-sizing: border-box;
}

.inline-actions {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	margin-inline-end: 8px;
}

.label-edit-container {
	display: flex;
	align-items: center;
	gap: 6px;
	width: 100%;
	max-width: 280px;
}

.label-edit-container .nc-select {
	flex: 1;
	min-width: 120px;
	max-width: 160px;
}

.label-edit-container .editTagsButton {
	flex-shrink: 0;
	margin-inline-start: 2px;
}

.viewObjectDialog--locked {
	opacity: 0.6;
}

.viewObjectDialog .viewTable {
	table-layout: fixed;
}

.viewObjectDialog .viewTable th,
.viewObjectDialog .viewTable td {
	white-space: normal;
	overflow-wrap: break-word;
}

.viewObjectDialog .viewTable td.td-labels {
	white-space: nowrap;
	word-break: unset;
}

.viewObjectDialog .viewTable td.table-row-type {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
	word-break: unset !important;
}

.viewObjectDialog .viewTable td.short-column {
	width: 100px;
}

.viewObjectDialog .viewTable td.table-row-title {
	flex: 1;
	white-space: normal;
	overflow-wrap: break-word;
}

.short-column {
	width: 100px;
	max-width: 100px;
	overflow: hidden;
	text-align: center;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.table-row-title {
	width: 100%;
	max-width: initial;
	white-space: normal;
	overflow-wrap: break-word;
}

.table-row-type {
	width: 120px;
	max-width: 120px;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
	word-break: unset !important;
}

/* The actions button plus the cell's padding on both sides; at 35px the button stuck out past the table's edge. */
.table-row-actions {
	width: calc(var(--default-clickable-area) + 6 * var(--default-grid-baseline));
	text-align: center;
}

.table-row-labels {
	width: 315px;
	max-width: 315px;
}

/* Wide enough for a Woo label such as "Correspondentie"; a longer one is cut off with an ellipsis inside its chip. */
.labels-column {
	width: 180px;
	max-width: 180px;
}

.td-labels {
	width: 180px;
	max-width: 180px;
	flex-wrap: wrap;
}

.td-labels .files-list__row-action-system-tags {
	min-width: 0;
	max-width: 100%;
}

.td-labels .files-list__system-tag {
	max-width: 100%;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.viewObjectDialog .viewTable th.table-row-title,
.viewObjectDialog .viewTable td.table-row-title {
	width: 100%;
}

/*
 * A change by someone else is about to be shown: the files dim, after a moment, and take no clicks, as the rows of
 * the publications list do. Back at once when the change is on screen.
 */
.files-table[aria-busy='true'] tbody {
	opacity: 0.5;
	pointer-events: none;
	transition:
		opacity 150ms ease 200ms,
		pointer-events 0s 200ms;
	transition-behavior: allow-discrete;
}
/* WCAG 2.3.3. Both transitions in this component are decorative hover feedback
   (row highlight, and the drop-property button fading from 0.3 to 1 opacity).
   The end states still apply, so no affordance is lost.

   This block sits at the END of the stylesheet on purpose. `.drop-property-btn`
   declares its transition with `!important`; the fallback here has the same
   specificity and is `!important` too, so the cascade is decided by source
   order alone — and a fallback written ABOVE the rule it must override loses.
   That is exactly what gate-45 (prefers-reduced-motion) measures since its
   cascade-model fix of 2026-09-21 (.github@0c1c449a). */
@media (prefers-reduced-motion: reduce) {
	.viewTableRow,
	.drop-property-btn {
		transition: none !important;
	}

	.files-table[aria-busy='true'] tbody {
		transition-duration: 0s;
	}
}
</style>

<style>
/*
 * NcDialog renders the title itself, centred across the whole header, and leaves room for its close button only on
 * narrow screens: a long publication title ran under the close button. Unscoped because the heading is NcDialog's;
 * `:has()` keeps it to this dialog. Padded on both sides so the title stays centred.
 */
.modal-container__content:has(.viewObjectDialog) > .dialog__name {
	padding-inline: var(--default-clickable-area);
}
</style>
