<!--
  - SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<script setup>
import { EventBus } from '../../eventBus.js'
import { catalogStore, navigationStore, objectStore } from '../../store/store.js'
</script>

<template>
	<CnDialog
		v-if="navigationStore.modal === 'viewObject'"
		:name="getModalTitle()"
		size="large"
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
		<div class="formContainer viewObjectDialog">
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
							<TranslationLanguageSwitch
								v-if="translatable"
								:languages="editLanguages"
								:modelValue="editLanguage"
								:outdated="editLanguageOutdated"
								:disabled="isSaving"
								@update:modelValue="setEditLanguage" />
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
												<FileOutline v-else :size="20" />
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
												<LockOutline v-else :size="20" />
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
								<div class="viewTableContainer">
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
													:class="`tableColumnConstrained ${editingTags ? 'table-row-labels' : 'short-column'}`">
													{{ t('opencatalogi', 'Labels') }}
												</th>
												<th
													scope="col"
													class="tableColumnConstrained table-row-text">
													{{ t('opencatalogi', 'Text') }}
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
												<td
													class="tableColumnConstrained table-row-text"
													:title="
														attachmentTextReason(
															attachment,
														)
													">
													{{ attachmentText(attachment) }}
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
															v-if="
																canReadAttachmentAgain(
																	attachment,
																)
															"
															@click="
																readAttachmentAgain(
																	attachment,
																)
															">
															<template #icon>
																<TextRecognition
																	:size="20" />
															</template>
															{{
																t(
																	'opencatalogi',
																	'Read again',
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
																<FileOutline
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
																<LockOutline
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
			<NcButton @click="closeModal">
				<template #icon>
					<Cancel :size="20" />
				</template>
				{{ t('opencatalogi', 'Close') }}
			</NcButton>
			<NcButton v-if="!isNewObject" @click="uploadFiles">
				<template #icon>
					<Upload :size="20" />
				</template>
				{{ t('opencatalogi', 'Add File') }}
			</NcButton>
			<NcButton
				v-if="shouldShowPublishAction(currentObject)"
				@click="singlePublishObject">
				<template #icon>
					<Publish :size="20" />
				</template>
				{{ t('opencatalogi', 'Publish') }}
			</NcButton>
			<NcButton
				v-if="shouldShowDepublishAction(currentObject)"
				@click="singleDepublishObject">
				<template #icon>
					<PublishOff :size="20" />
				</template>
				{{ t('opencatalogi', 'Depublish') }}
			</NcButton>
			<NcButton
				v-if="!isNewObject"
				variant="error"
				@click="singleDeleteObject">
				<template #icon>
					<Delete :size="20" />
				</template>
				{{ t('opencatalogi', 'Delete') }}
			</NcButton>
			<NcButton
				variant="primary"
				:title="saveButtonTooltip"
				:disabled="isSaving || !canSave"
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
	</CnDialog>
</template>

<script>
import {
	CnDialog,
	CnMetadataTab,
	dispatchObjectsChanged,
	validateValue,
} from '@conduction/nextcloud-vue'
import { getRequestToken } from '@nextcloud/auth'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import {
	NcActionButton,
	NcActions,
	NcButton,
	NcCheckboxRadioSwitch,
	NcCounterBubble,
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
import LockOutline from 'vue-material-design-icons/LockOutline.vue'
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import Pencil from 'vue-material-design-icons/Pencil.vue'
import Publish from 'vue-material-design-icons/Publish.vue'
import PublishOff from 'vue-material-design-icons/PublishOff.vue'
import Tag from 'vue-material-design-icons/Tag.vue'
import TextRecognition from 'vue-material-design-icons/TextRecognition.vue'
import Upload from 'vue-material-design-icons/Upload.vue'
import PaginationComponent from '../../components/PaginationComponent.vue'
import PropertiesPanel from '../../components/PropertiesPanel.vue'
import PublishedIcon from '../../components/PublishedIcon.vue'
import AppTab from '../../components/tabs/AppTab.vue'
import AppTabs from '../../components/tabs/AppTabs.vue'
import TranslationLanguageSwitch from '../../components/TranslationLanguageSwitch.vue'
import {
	fetchAttachmentReadings,
	readingLabel,
	readingReason,
	requestReadAgain,
} from '../../services/attachmentReading.js'
import { fileSizeLabel } from '../../services/fileSizeLabel.js'
import { focusFirstTab } from '../../services/focusAfterCreate.js'
import { formValue } from '../../services/formValue.js'
import { fetchPublicationOrganisations } from '../../services/publicationOrganisations.js'
import {
	hasTranslatableFields,
	outdatedFields,
	publicationLanguagesFrom,
	SOURCE_LANGUAGE,
	takeRequestedEditorLanguage,
	translationItem,
	translationPayload,
	translationSaveOptions,
	translationSchema,
} from '../../services/publicationTranslations.js'
import { registerSchemaIdsOf } from '../../services/registerSchemaIds.js'
import { sortOptionsByLabel } from '../../services/sortOptionsByLabel.js'
import { announceObjectCreated } from '../../services/walkthroughSignals.js'
import { editableFormData, initialCatalog } from './objectFormCopy.js'
import {
	findSchemaByAnyId,
	metadataRows,
	objectDisplayName,
	objectSchemaName,
	referencedSchema,
	referencedSchemaProperties,
} from './objectMetadata.js'
import {
	buildObjectPayload,
	cleanFormValues,
	isEmptyValue,
	offersPublishAction,
	propertyErrors,
	withSchemaFillValues,
} from './objectPayload.js'
import { relationFieldOverrides } from './relationFields.js'

import '@toast-ui/editor/dist/toastui-editor.css'

/**
 * A list from an upload dialog event, or an empty list when it has none.
 *
 * @param {object|null} payload - The event payload
 * @param {string} key - The list's key
 * @return {Array} The list
 */
function payloadList(payload, key) {
	return Array.isArray(payload && payload[key]) ? payload[key] : []
}

/**
 * A tag list with the tag added once; a missing list starts empty.
 *
 * @param {Array<string>|*} list - The tag list
 * @param {string} tag - The tag
 * @return {Array<string>} The list with the tag
 */
function withTag(list, tag) {
	const current = Array.isArray(list) ? list : []
	return current.includes(tag) ? current : [...current, tag]
}

/**
 * The cleared value of a schema property: an empty array or object for
 * containers, null otherwise.
 *
 * @param {object} schemaProperty - The schema property
 * @return {Array|object|null} The cleared value
 */
function clearedValue(schemaProperty) {
	if (schemaProperty.type === 'array') return []
	if (schemaProperty.type === 'object') return {}
	return null
}

/**
 * Add the properties flagged `required: true` to the required keys.
 *
 * @param {Set<string>} set - The required keys, changed in place
 * @param {object} props - The schema properties
 * @return {void}
 */
function addFlaggedRequired(set, props) {
	for (const [key, prop] of Object.entries(props)) {
		if (prop && prop.required === true) set.add(key)
	}
}

/**
 * Whether a required value is missing: blank or an empty array.
 *
 * @param {*} value - The value
 * @return {boolean} True when missing
 */
function isMissingValue(value) {
	if (value === null || value === undefined || value === '') return true
	return Array.isArray(value) && value.length === 0
}

/**
 * A filter that keeps the first schema per id.
 *
 * @return {Function} The filter
 */
function firstPerId() {
	const seenIds = new Set()
	return (schema) => {
		const key = String(schema.id)
		if (seenIds.has(key)) return false
		seenIds.add(key)
		return true
	}
}

/**
 * Whether a property name marks it as immutable, readonly or constant
 * (case insensitive).
 *
 * @param {string} key - The property key
 * @return {boolean} True when the name says so
 */
function hasImmutableName(key) {
	const immutablePatterns = ['immutable', 'readonly', 'constant']
	return immutablePatterns.some((pattern) => key.toLowerCase().includes(pattern))
}

/**
 * Whether a schema property is flagged read-only or immutable.
 *
 * @param {object} schemaProperty - The schema property
 * @return {boolean} True when flagged
 */
function isReadOnlyProperty(schemaProperty) {
	return schemaProperty.readOnly === true || schemaProperty.immutable === true
}

/**
 * The fetch options of a save: a translation of one language through
 * OpenRegister's target-language header, else the object as JSON.
 *
 * @param {{objectData: object, method: string, language?: string}} request - The request
 * @return {object} The fetch options
 */
function saveOptions({ objectData, method, language }) {
	if (language) {
		return translationSaveOptions(objectData, language, getRequestToken())
	}
	return {
		method,
		headers: {
			'Content-Type': 'application/json',
			requesttoken: getRequestToken(),
		},
		body: JSON.stringify(objectData),
	}
}

/**
 * Whether a schema title can be shown: a non-blank string that is not the
 * "new" placeholder.
 *
 * @param {unknown} title - The title
 * @return {boolean} True when usable
 */
function isUsableTitle(title) {
	return Boolean(
		title
		&& typeof title === 'string'
		&& title.trim() !== ''
		&& title.trim().toLowerCase() !== 'new',
	)
}

/**
 * Whether an editor instance offers a method.
 *
 * @param {object|null|undefined} editorInstance - The editor
 * @param {string} name - The method name
 * @return {boolean} True when it does
 */
function hasEditorMethod(editorInstance, name) {
	return Boolean(editorInstance) && typeof editorInstance[name] === 'function'
}

/**
 * The content of a markdown editor: its markdown, else its HTML, else the
 * value itself when it is text.
 *
 * @param {object|string|null|undefined} editorInstance - The editor or a text value
 * @return {string} The content
 */
function editorContent(editorInstance) {
	if (hasEditorMethod(editorInstance, 'getMarkdown')) {
		return editorInstance.getMarkdown()
	}
	if (hasEditorMethod(editorInstance, 'getHTML')) {
		return editorInstance.getHTML()
	}
	return typeof editorInstance === 'string' ? editorInstance : ''
}

/**
 * A date value as a Date, or null when there is none.
 *
 * @param {string|null|undefined} value - The date
 * @return {Date|null} The date
 */
function optionalDate(value) {
	return value ? new Date(value) : null
}

/**
 * Whether an object is live: published by now and not depublished yet.
 *
 * @param {object} object - The object
 * @param {Date} now - The current time
 * @return {boolean} True when live
 */
function isLiveNow(object, now) {
	const published = optionalDate(object.publicationDate)
	const depublished = optionalDate(object.depublicationDate)

	// Currently live: published in the past and not yet depublished
	return !!(published && published <= now && (!depublished || depublished > now))
}

/**
 * @spec openspec/specs/generic-object-modals/spec.md
 */
export default {
	name: 'ViewObject',
	components: {
		TranslationLanguageSwitch,
		CnDialog,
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
		LockOutline,
		Tag,
		TextRecognition,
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
			// publication-translations REQ-PTR-003: the language being edited,
			// the languages offered, the object with every translation and the
			// object's translation status rows.
			editLanguage: 'nl',
			editLanguages: ['nl'],
			allTranslations: null,
			translationStatus: null,
			selectedProperty: null,
			isSaving: false,

			// Markdown editors instances
			markdownEditors: {},

			// Files tab properties
			activeAttachment: null,
			publishLoading: [],
			depublishLoading: [],
			fileIdsLoading: [],
			// scanned-attachments-become-searchable REQ-SOCR-004: whether search
			// can read each attachment, by file id, and whether the editor may
			// ask for a new reading.
			attachmentReadings: {},
			canReadAgain: false,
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

			// The Organisation picker: the user's own organisations, or all of
			// them for an administrator (REQ-SHO-102). Null until loaded, so the
			// picker keeps its default options rather than offering none.
			organisationOptions: null,
		}
	},

	computed: {
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		currentObject() {
			return objectStore.getActiveObject('publication')
		},

		/**
		 * Whether this edit can switch language: an existing object whose
		 * schema declares translatable fields (REQ-PTR-003).
		 *
		 * @return {boolean}
		 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-an-editor-writes-a-translation-on-the-edit-page-req-ptr-003
		 */
		translatable() {
			return !this.isNewObject && hasTranslatableFields(this.resolvedSchema)
		},

		/**
		 * The translatable fields whose Dutch changed since they were
		 * translated into the language being edited.
		 *
		 * @return {Array<string>}
		 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-an-editor-writes-a-translation-on-the-edit-page-req-ptr-003
		 */
		editLanguageOutdated() {
			return outdatedFields(this.translationStatus, this.editLanguage)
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
			return referencedSchema(schemaRef, objectStore.availableSchemas)
		},

		/**
		 * Per-property cell-config overrides forwarded into CnPropertiesTab → CnPropertyValueCell.
		 * Only properties that need runtime-driven options (e.g. `themes` from objectStore) need entries here.
		 * Relation properties to the object's own schema (`replaces`, `amends`, ...) become pickers over
		 * the objects of the same register and schema.
		 */
		/**
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 * @spec openspec/changes/publication-relations-place-and-source-ids/tasks.md#task-1.4
		 */
		propertyOverrides() {
			const register = this.isNewObject
				? (this.selectedRegister?.id ?? null)
				: (this.currentObject?.['@self']?.register ?? null)
			const overrides = {
				...relationFieldOverrides(this.resolvedSchema, register),
				themes: {
					widget: 'select',
					selectOptions: this.themeOptions,
					selectMultiple: true,
				},
			}
			// The Organisation picker offers the user's own organisations, all
			// of them for an administrator (REQ-SHO-102); until they are read
			// the field keeps its default options.
			if (Array.isArray(this.organisationOptions)) {
				overrides.organization = {
					widget: 'select',
					selectOptions: this.organisationOptions,
					selectMultiple: false,
				}
			}
			return overrides
		},

		/**
		 * Publication-specific metadata rows for CnMetadataTab.
		 * Includes the standard ID/Created/Updated rows plus version/register/schema/locked/published/depublished.
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		metadataExtraRows() {
			if (!this.currentObject) return []
			return metadataRows(this.currentObject, {
				registers: objectStore.availableRegisters,
				schemas: objectStore.availableSchemas,
			})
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

			const fullCatalog = findCatalog(this.selectedCatalog.id)
			if (!fullCatalog) {
				return []
			}

			const selectedCatalogRegisterIds = registerIdsOf(fullCatalog)

			return objectStore.availableRegisters
				.filter((register) =>
					selectedCatalogRegisterIds.includes(String(register.id)),
				)
				.map(toRegisterOption)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		schemaOptions() {
			const validSchemaIds = this.selectableSchemaIds
			if (!validSchemaIds) {
				return []
			}

			// `objectStore.availableSchemas` is a `.flatMap()` across every
			// register in settings — the SAME schema id appears once per
			// register it is attached to. Without a dedupe step the dropdown
			// renders duplicate entries for schemas that live in multiple
			// registers (WOO-529: on a fresh install `Publication` showed up
			// twice because schema #1 is bound to both the `publication`
			// register AND the `opencatalogi` magic-mapper register). Keep
			// the first match per id.
			return sortOptionsByLabel(
				objectStore.availableSchemas
					.filter((schema) => validSchemaIds.includes(String(schema.id)))
					.filter((schema) => this.hasSchemaReadRight(schema))
					.filter(firstPerId())
					.map((schema) => ({
						id: schema.id,
						label: schema.title,
					})),
			)
		},

		/** @return {Array<string>|null} The ids of the schemas both the selected register and the selected catalog hold, null without both */
		selectableSchemaIds() {
			if (!this.selectedRegister || !this.selectedCatalog) {
				return null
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
				return null
			}

			// Same numeric/string-id mismatch guard as registerOptions above:
			// register.schemas[].id is int, catalog.schemas is string[].
			const registerSchemaIds = (register.schemas || []).map((schema) =>
				String(schema.id),
			)
			const catalogSchemaIds = (catalog.schemas || []).map(String)

			// only get schema ids where the id is in both registerSchemaIds and catalogSchemaIds
			return registerSchemaIds.filter((id) => catalogSchemaIds.includes(id))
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
			if (this.selectionNeedsNoNotice) return false
			// One catalog auto-selected but no compatible register.
			if (this.selectedCatalog && this.registerOptions.length === 0)
				return true
			// Register selected but no schema in scope.
			if (this.selectedRegister && this.schemaOptions.length === 0) return true
			return false
		},

		/** @return {boolean} True when the selection cannot be stalled: locked, without catalogs, editing, or done */
		selectionNeedsNoNotice() {
			if (this.isLockedCatalog) return true
			if (this.catalogOptions.length === 0) return true
			if (!this.isNewObject) return true
			return Boolean(this.hasSelectedSchema || this.allSelectionsComplete)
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

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		propertiesPanelBindings() {
			return {
				resolvedSchema: translationSchema(
					this.resolvedSchema,
					this.editLanguage,
				),

				currentObject: translationItem(
					this.currentObject,
					this.allTranslations,
					this.editLanguage,
				),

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
			const set = new Set(schema.required || [])
			addFlaggedRequired(set, schema.properties || {})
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
			return this.requiredPropertyKeys.filter((key) =>
				isMissingValue(formValue(this.formData, this.currentObject, key)),
			)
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
			return propertyErrors(schema.properties || {}, {
				valueOf: (key) => formValue(this.formData, this.currentObject, key),
				validate: validateValue,
			})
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
		// The form reads the schema's properties: load the full schemas (the page boot reads summaries).
		objectStore.ensureFullSchemas?.()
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
			// The Organisation picker offers the user's own organisations, all of them for an administrator
			.finally(() => this.loadOrganisationOptions())
	},

	/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
	unmounted() {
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
		 * Load the Organisation picker's options: the organisations the user
		 * is a member of, or every organisation for an administrator (read
		 * from the groups the mount fetched into `currentUserGroups`).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-12-07-publications-reference-the-shared-organisation/tasks.md#task-6.2
		 */
		async loadOrganisationOptions() {
			const isAdmin =
				Array.isArray(this.currentUserGroups)
				&& this.currentUserGroups.includes('admin')
			this.organisationOptions = await fetchPublicationOrganisations(isAdmin)
		},

		/**
		 * @param payload
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		onUploadFilesTagsUpdated(payload) {
			try {
				const tags = payloadList(payload, 'tags')
				const newTags = payloadList(payload, 'newTags')
				console.info(
					'>>> [VIEWOBJECT] RECEIVED TAGS-UPDATED FROM UPLOADFILES',
					{
						total: tags.length,
						newTags,
					},
				)
				this.setEditTagOptions(tags)
			} catch (e) {
				console.error('Failed to apply updated tags from UploadFiles', e)
			}
		},

		/**
		 * Show these tags as the label edit options, creating the options
		 * settings when there are none yet.
		 *
		 * @param {Array<string>} tags - The tags
		 * @return {void}
		 */
		setEditTagOptions(tags) {
			if (!this.labelOptionsEdit) {
				this.labelOptionsEdit = {
					inputLabel: 'Labels',
					multiple: true,
					options: [],
				}
			}
			this.labelOptionsEdit.options = [...tags]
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
					this.setEditTagOptions(tagsFromPayload)
					return
				}
				// fallback: from store or re-fetch
				const stored = objectStore.getCollection('tags')
				if (Array.isArray(stored)) {
					this.setEditTagOptions(stored)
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

			const name = objectDisplayName(this.currentObject)
			const schemaName = objectSchemaName(
				this.currentObject,
				objectStore.availableSchemas,
			)
			return `${name} (${schemaName})`
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		closeModal() {
			// Clear state first
			this.activeTab = 0
			this.selectedProperty = null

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
		 * @param isOpen
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		handleDialogClose(isOpen) {
			if (!isOpen) {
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
			if (!hasReadRules(auth)) {
				return true
			}
			// Admin group always has full access
			if (this.currentUserGroups.includes('admin')) {
				return true
			}
			// Check if user belongs to any group that has read permission
			return auth.read.some((entry) =>
				readEntryAllows(entry, this.currentUserGroups),
			)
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
				await this.initializeNewObject()
				return
			}

			// Ensure formData is always an object, never an array
			this.formData = {}
			this.formData = editableFormData(this.currentObject)
			this.editLanguage = SOURCE_LANGUAGE
			this.allTranslations = null
			await Promise.all([
				this.loadTranslationContext(takeRequestedEditorLanguage()),
				this.loadAttachmentReadings(),
			])
		},

		/**
		 * Read the languages offered and the object's translation status, then
		 * open the language asked for (REQ-PTR-003). Without translatable
		 * fields, or when a read fails, the form stays in Dutch.
		 *
		 * @param {string} language The language to open in.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-an-editor-writes-a-translation-on-the-edit-page-req-ptr-003
		 */
		async loadTranslationContext(language) {
			if (!this.translatable) {
				return
			}
			try {
				const settings = await (
					await fetch(generateUrl('/apps/opencatalogi/api/settings'))
				).json()
				this.editLanguages = publicationLanguagesFrom(
					settings?.configuration?.publication_languages,
				)
			} catch {
				this.editLanguages = [SOURCE_LANGUAGE]
			}
			try {
				const { schemaId } = this.getRegisterSchemaIds(this.currentObject)
				const id = this.currentObject['@self']?.id || this.currentObject.id
				const url =
					generateUrl('/apps/openregister/api/translations/object/{id}', {
						id,
					})
					+ '?schema='
					+ encodeURIComponent(schemaId)
				this.translationStatus = await (await fetch(url)).json()
			} catch {
				this.translationStatus = null
			}
			if (
				language !== SOURCE_LANGUAGE
				&& this.editLanguages.includes(language)
			) {
				await this.setEditLanguage(language)
			}
		},

		/**
		 * Switch the form to a language. Dutch shows the object as it is;
		 * another language shows its translation of the translatable fields,
		 * read with every translation, and starts with nothing changed.
		 *
		 * @param {string} language The language.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-an-editor-writes-a-translation-on-the-edit-page-req-ptr-003
		 */
		async setEditLanguage(language) {
			this.editLanguage = language
			if (language === SOURCE_LANGUAGE) {
				this.formData = editableFormData(this.currentObject)
				return
			}
			this.formData = {}
			try {
				const { registerId, schemaId } = this.getRegisterSchemaIds(
					this.currentObject,
				)
				const id = this.currentObject['@self']?.id || this.currentObject.id
				const response = await fetch(
					`/index.php/apps/openregister/api/objects/${registerId}/${schemaId}/${id}?_translations=all`,
				)
				this.allTranslations = await response.json()
			} catch {
				this.allTranslations = null
			}
		},

		/**
		 * Start a new object with an empty form, in the catalog of the route
		 * (or the only catalog), with the register and schema picked when
		 * there is only one of each.
		 *
		 * @return {Promise<void>}
		 */
		async initializeNewObject() {
			this.formData = {}

			const catalogs = objectStore.getCollection('catalog').results
			const catalog = initialCatalog(catalogs, this.$route.params.catalogSlug)
			if (catalog) {
				this.selectedCatalog = { id: catalog.id, label: catalog.title }
			}

			await this.autoSelectSingleOptions()
		},

		/**
		 * Pick the register and then the schema when only one option exists.
		 * Existing watchers on selectedCatalog/selectedRegister handle the
		 * cascading updates, so a single tick is sufficient.
		 *
		 * @return {Promise<void>}
		 */
		async autoSelectSingleOptions() {
			await this.$nextTick()
			if (this.registerOptions.length !== 1) return

			this.selectedRegister = this.registerOptions[0]
			await this.$nextTick()
			if (this.schemaOptions.length === 1) {
				this.selectedSchema = this.schemaOptions[0]
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		async saveObject() {
			// Block saving while required schema fields are still empty,
			// or any populated field has an active validation error.
			if (!this.canSave) {
				this.showRequiredFieldError = true
				return
			}

			this.isSaving = true

			try {
				await this.saveCurrentForm()
			} catch (e) {
				console.error('Save error:', e)
			} finally {
				this.isSaving = false
			}
		},

		/**
		 * Save the form: create the new object once its selections are made,
		 * or update the current one and close the modal a second later. After a
		 * create, focus moves to the dialog's first tab (REQ-OFA-002).
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/officer-flow-accessibility/specs/officer-accessibility/spec.md#requirement-the-officer-flow-works-from-the-keyboard-alone-req-ofa-002
		 */
		async saveCurrentForm() {
			const isCreating = this.isNewObject

			// For new objects, validate we have the required selections
			if (isCreating && !this.hasCreateSelections()) {
				return
			}

			const result = await this.sendSave(this.saveRequest(isCreating))
			this.applySavedObject(result)
			if (isCreating) {
				// The walkthrough's add-publication step waits on this.
				announceObjectCreated({
					register: this.selectedRegister?.slug || '',
					schema: this.selectedSchema?.slug || '',
					object: result,
				})
				// The create form gives way to the edit tabs; keep focus in the dialog.
				this.$nextTick(() => focusFirstTab(document))
			}

			// Close modal for edit mode, keep open for create mode (which transitions to edit mode)
			if (!isCreating) {
				setTimeout(() => {
					this.closeModal()
				}, 1000)
			}
		},

		/**
		 * Whether a new object has its schema, register and catalog chosen.
		 *
		 * @return {boolean} True when all three are chosen
		 */
		hasCreateSelections() {
			return Boolean(
				this.selectedSchema && this.selectedRegister && this.selectedCatalog,
			)
		},

		/**
		 * The save request: the complete object data with the endpoint and
		 * method that create a new object or update the current one.
		 *
		 * @param {boolean} isCreating - Whether a new object is created
		 * @return {{isCreating: boolean, objectData: object, endpoint: string, method: string, language?: string}} The request
		 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-an-editor-writes-a-translation-on-the-edit-page-req-ptr-003
		 */
		saveRequest(isCreating) {
			// Build the complete object with all schema properties
			const objectData = this.buildCompleteObjectData()
			if (isCreating) {
				const endpoint = `/index.php/apps/openregister/api/objects/${this.selectedRegister.id}/${this.selectedSchema.id}`
				return { isCreating, objectData, endpoint, method: 'POST' }
			}

			// Get register and schema info from the current object
			const { registerId, schemaId } = this.getRegisterSchemaIds(
				this.currentObject,
			)
			const objectId = this.currentObject['@self']?.id || this.currentObject.id
			const endpoint = `/index.php/apps/openregister/api/objects/${registerId}/${schemaId}/${objectId}`
			// An unset edit language is the source language: a PATCH needs a language to write.
			if (this.editLanguage && this.editLanguage !== SOURCE_LANGUAGE) {
				// REQ-PTR-003: another language writes only its translatable fields.
				return {
					isCreating,
					objectData: translationPayload(this.formData),
					endpoint,
					method: 'PATCH',
					language: this.editLanguage,
				}
			}
			return { isCreating, objectData, endpoint, method: 'PUT' }
		},

		/**
		 * Send a save request to the openregister API.
		 *
		 * @param {{isCreating: boolean, objectData: object, endpoint: string, method: string, language?: string}} request - The request
		 * @return {Promise<object>} The saved object
		 * @throws {Error} When the answer is not ok
		 * @spec openspec/changes/archive/2026-11-24-publication-translations/specs/publications/spec.md#requirement-an-editor-writes-a-translation-on-the-edit-page-req-ptr-003
		 */
		async sendSave({ isCreating, objectData, endpoint, method, language }) {
			const response = await fetch(
				endpoint,
				saveOptions({ objectData, method, language }),
			)

			if (!response.ok) {
				const errorText = await response.text()
				throw new Error(
					`Failed to ${isCreating ? 'create' : 'update'} publication: ${response.status} ${response.statusText} - ${errorText}`,
				)
			}

			return response.json()
		},

		/**
		 * Make a saved object the active publication with its full schema,
		 * clear the form, and tell the lists that it changed.
		 *
		 * @param {object} result - The saved object
		 * @return {void}
		 */
		applySavedObject(result) {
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
			return isUsableTitle(title) ? title : key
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
					allElements.forEach(clearBorders)

					// Also remove from the container itself
					clearBorders(editorEl)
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
			return fileSizeLabel(bytes)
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
		 * Reload the file list, and whether search can read each file.
		 *
		 * @param {object} [params] The page and limit
		 * @return {Promise<void>}
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-the-file-list-shows-whether-search-can-read-each-attachment-req-socr-004
		 */
		async refreshFiles(params = {}) {
			const { registerId, schemaId } = this.getRegisterSchemaIds(
				this.currentObject,
			)
			await Promise.all([
				objectStore.fetchRelatedData({
					type: 'publication',
					id: this.currentObject.id,
					dataType: 'files',
					params,
					publicationData: {
						source: 'openregister',
						schema: schemaId,
						register: registerId,
					},
				}),
				this.loadAttachmentReadings(),
			])
		},

		/**
		 * Read whether search can read each attachment of the publication. A
		 * new object has no attachments, so nothing is read.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-the-file-list-shows-whether-search-can-read-each-attachment-req-socr-004
		 */
		async loadAttachmentReadings() {
			const id = this.isNewObject ? '' : this.currentObject?.id
			const { readings, canReadAgain } = await fetchAttachmentReadings(id)
			this.attachmentReadings = readings
			this.canReadAgain = canReadAgain
		},

		/**
		 * The Text column of one attachment.
		 *
		 * @param {object} attachment - The attachment
		 * @return {string} The label
		 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-the-file-list-shows-whether-search-can-read-each-attachment-req-socr-004
		 */
		attachmentText(attachment) {
			return readingLabel(this.attachmentReadings[String(attachment?.id)])
		},

		/**
		 * The tooltip of the Text column: why, when the label alone does not say it.
		 *
		 * @param {object} attachment - The attachment
		 * @return {string} The reason
		 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-the-file-list-shows-whether-search-can-read-each-attachment-req-socr-004
		 */
		attachmentTextReason(attachment) {
			return readingReason(this.attachmentReadings[String(attachment?.id)])
		},

		/**
		 * Whether "Read again" is offered: the editor may update the
		 * publication and the attachment was read before.
		 *
		 * @param {object} attachment - The attachment
		 * @return {boolean} Whether it is offered
		 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-the-file-list-shows-whether-search-can-read-each-attachment-req-socr-004
		 */
		canReadAttachmentAgain(attachment) {
			return (
				this.canReadAgain === true
				&& this.attachmentReadings[String(attachment?.id)] !== undefined
			)
		},

		/**
		 * Queue a new reading of one attachment; the column reads "Reading"
		 * until the job has written its answer.
		 *
		 * @param {object} attachment - The attachment
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-scanned-attachments-become-searchable/specs/search/spec.md#requirement-the-file-list-shows-whether-search-can-read-each-attachment-req-socr-004
		 */
		async readAttachmentAgain(attachment) {
			const key = String(attachment?.id)
			const { ok, message } = await requestReadAgain(
				this.currentObject.id,
				attachment.id,
				getRequestToken(),
			)
			if (!ok) {
				showError(message)
				return
			}
			this.attachmentReadings = {
				...this.attachmentReadings,
				[key]: {
					...this.attachmentReadings[key],
					state: 'waiting',
					reason: '',
				},
			}
			showSuccess(t('opencatalogi', 'The attachment will be read again.'))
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

			const run = { changed: null }
			try {
				this.fileIdsLoading = [...objectStore.selectedAttachments]
				await this.deleteFilesInTurn(run)

				await this.refreshFiles()
				catalogStore.fetchPublications()
				objectStore.selectedAttachments = []
			} catch (error) {
				console.error('Failed to delete selected files:', error)
			} finally {
				this.fileIdsLoading = []
				// A partial delete still changes the file count.
				if (run.changed) {
					dispatchObjectsChanged(run.changed)
				}
			}
		},

		/**
		 * Delete the selected files one after another, noting the object
		 * change after each delete; stops at the first failure.
		 *
		 * @param {{changed: object|null}} run - The delete run, its change set after each delete
		 * @return {Promise<void>}
		 * @throws {Error} When a delete fails
		 */
		async deleteFilesInTurn(run) {
			const selectedFiles = this.paginatedFiles.filter((item) =>
				objectStore.selectedAttachments.includes(item.id),
			)
			const ids = this.getRegisterSchemaIds(this.currentObject)

			for (const file of selectedFiles) {
				const response = await this.sendFileAction(file, {
					ids,
					action: 'delete',
				})
				if (!response.ok) {
					throw new Error(
						`Failed to delete file ${file.title || file.name}: ${response.statusText}`,
					)
				}
				run.changed = this.currentObjectChange(ids)
			}
		},

		/**
		 * The change notice for the current object.
		 *
		 * @param {{registerId: string, schemaId: string}} ids - The register and schema ids
		 * @return {{register: string, schema: string, id: string}} The change
		 */
		currentObjectChange({ registerId, schemaId }) {
			return {
				register: registerId,
				schema: schemaId,
				id: this.currentObject.id,
			}
		},

		/**
		 * Send one file action of the current object: DELETE for a delete,
		 * POST to the action's path otherwise.
		 *
		 * @param {object} file - The file
		 * @param {{ids: object, action: string}} request - The register and schema ids and the action
		 * @return {Promise<Response>} The response
		 */
		sendFileAction(file, { ids, action }) {
			const base = generateUrl(
				'/apps/openregister/api/objects/{registerId}/{schemaId}/{objectId}/files/{fileId}',
				{
					registerId: ids.registerId,
					schemaId: ids.schemaId,
					objectId: this.currentObject.id,
					fileId: file.id,
				},
			)
			const endpoint = action === 'delete' ? base : `${base}/${action}`
			return fetch(endpoint, {
				method: action === 'delete' ? 'DELETE' : 'POST',
				headers: { requesttoken: getRequestToken() },
			})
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
				const ids = this.getRegisterSchemaIds(this.currentObject)
				const response = await this.sendFileAction(file, { ids, action })
				if (!response.ok) {
					throw new Error(
						`Failed to ${action} file: ${response.statusText}`,
					)
				}
				await this.afterFileAction(ids, action)
			} catch (error) {
				console.error(`Failed to ${action} file:`, error)
			} finally {
				this[loadingList] = this[loadingList].filter((id) => id !== file.id)
			}
		},

		/**
		 * After a file action: report a delete, then refresh the files and
		 * the publications list.
		 *
		 * @param {{registerId: string, schemaId: string}} ids - The register and schema ids
		 * @param {string} action - The action that ran
		 * @return {Promise<void>}
		 */
		async afterFileAction(ids, action) {
			if (action === 'delete') {
				dispatchObjectsChanged(this.currentObjectChange(ids))
			}
			await this.refreshFiles()
			catalogStore.fetchPublications()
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
			this.labelOptionsEdit.options = withTag(
				this.labelOptionsEdit.options,
				newTag,
			)
			this.editedTags = withTag(this.editedTags, newTag)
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
						requesttoken: getRequestToken(),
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
				await objectStore.fetchRelatedData({
					type: 'publication',
					id: this.currentObject.id,
					dataType: 'files',
					params: {},
					publicationData,
				})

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
			return registerSchemaIdsOf(publication)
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
			return offersPublishAction(object, new Date())
		},

		/**
		 * @param object
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1
		 */
		shouldShowDepublishAction(object) {
			if (!object) return false
			return isLiveNow(object, new Date())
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
			// For new objects, use the selected schema
			if (this.isNewObject && this.selectedSchema) {
				const fullSchema = findSchemaByAnyId(
					objectStore.availableSchemas,
					this.selectedSchema.id,
				)
				return fullSchema?.properties || {}
			}
			const schemaRef = this.currentObject?.['@self']?.schema
			return referencedSchemaProperties(
				schemaRef,
				objectStore.availableSchemas,
			)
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

			// Add the schema properties the result lacks, so none get lost
			return withSchemaFillValues(mergedObject, this.getSchemaProperties())
		},

		/**
		 * Clean formData to ensure it's a proper object with correct property keys
		 *
		 * @return {object} Cleaned form data object
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		cleanFormData() {
			return cleanFormValues(this.formData)
		},

		/**
		 * Build complete object data including all schema properties
		 *
		 * @return {object} Complete object with all properties from schema and current object
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-1 */
		buildCompleteObjectData() {
			const schemaProperties = this.getSchemaProperties()
			const form = this.cleanFormData()
			return buildObjectPayload(this.currentObject, { schemaProperties, form })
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
			return !isEmptyValue(formValue(this.formData, this.currentObject, key))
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
			const isImmutableByName = hasImmutableName(key)

			if (!schemaProperty) {
				return isImmutableByName
			}

			const isConstant = schemaProperty.const !== undefined
			const isImmutable = isReadOnlyProperty(schemaProperty)
			this.logImmutability(key, {
				isConstant,
				isImmutable,
				isImmutableByName,
				schemaProperty,
			})

			return isConstant || isImmutable || isImmutableByName
		},

		/**
		 * Debug: log how a property's immutability was detected, in
		 * development only.
		 *
		 * @param {string} key - The property key
		 * @param {object} detection - The detection results
		 * @return {void}
		 */
		logImmutability(key, detection) {
			if (process.env.NODE_ENV === 'development') {
				// eslint-disable-next-line no-console
				console.log(`Property ${key} detection:`, detection)
			}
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

			if (Object.hasOwn(schemaProperties, key)) {
				// Clear the value: null for primitives, empty container for
				// arrays/objects. `null`/`''` is what the validator and the
				// display logic both treat as empty, so the X-button gate
				// (canDropProperty) hides itself afterward.
				this.formData[key] = clearedValue(schemaProperties[key])
			} else {
				this.removeExtraProperty(key)
			}

			// Clear selection if this property was selected
			if (this.selectedProperty === key) {
				this.selectedProperty = null
			}
		},

		/**
		 * Remove a property outside the schema from the form; one the object
		 * holds is kept as undefined, which marks it for deletion.
		 *
		 * @param {string} key - The property key
		 * @return {void}
		 */
		removeExtraProperty(key) {
			// For non-schema properties, remove completely from formData
			if (this.formData[key] !== undefined) {
				delete this.formData[key]
			}

			// If it was in the original object, we need to track its removal
			// We'll set it to a special marker that indicates deletion
			if (this.currentObject && Object.hasOwn(this.currentObject, key)) {
				this.formData[key] = undefined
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
				if (!this.takesSchemaDefault(key, prop)) continue
				const value = prop.default !== undefined ? prop.default : prop.const
				if (value !== undefined) {
					this.formData[key] = value
				}
			}
		},

		/**
		 * Whether a schema property gets its default: present, shown on the
		 * form, and not filled in yet.
		 *
		 * @param {string} key - The property key
		 * @param {object|null} prop - The schema property
		 * @return {boolean} True when it gets its default
		 */
		takesSchemaDefault(key, prop) {
			return (
				Boolean(prop)
				&& prop.hideOnForm !== true
				&& !Object.hasOwn(this.formData, key)
			)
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
				return editorContent(editorInstance)
			} catch (error) {
				console.warn('Error getting content from markdown editor:', error)
				return ''
			}
		},
	},
}

/**
 * Whether a schema's authorization has read rules: a non-empty `read` list.
 *
 * @param {object|undefined} auth The schema's authorization.
 * @return {boolean} True when there are read rules.
 */
function hasReadRules(auth) {
	return Boolean(
		auth && auth.read && Array.isArray(auth.read) && auth.read.length !== 0,
	)
}

/**
 * Whether one read rule lets a user in `groups` read: a group name the user
 * is in, an entry with match conditions whose group the user is in (only the
 * group membership is checked), and any other entry.
 *
 * @param {string|object|null} entry The read rule.
 * @param {Array<string>} groups The user's groups.
 * @return {boolean} True when the rule allows reading.
 */
function readEntryAllows(entry, groups) {
	if (typeof entry === 'string') {
		return groups.includes(entry)
	}
	// Complex entry with match conditions — check group membership only
	if (entry && typeof entry === 'object' && entry.group) {
		return groups.includes(entry.group)
	}
	return true
}

/**
 * Take every border, outline and shadow off an element.
 *
 * @param {HTMLElement} el The element.
 * @return {void}
 */
function clearBorders(el) {
	el.style.border = 'none'
	el.style.borderWidth = '0'
	el.style.borderStyle = 'none'
	el.style.borderColor = 'transparent'
	el.style.outline = 'none'
	el.style.boxShadow = 'none'
}

/**
 * A catalog's register ids as text.
 *
 * Catalog.registers arrives as a string array (`["1"]`) while `register.id`
 * from OpenRegister is numeric — `.includes` uses strict equality so the raw
 * check would drop every match and leave the modal stalled on the
 * empty-state (WOO-527 followup).
 *
 * @param {object} catalog The catalog.
 * @return {Array<string>} The register ids.
 */
function registerIdsOf(catalog) {
	return (catalog.registers || []).map(String)
}

/**
 * A register as an option of the register dropdown.
 *
 * @param {object} register The register.
 * @return {{id: (string|number), label: string}} The option.
 */
function toRegisterOption(register) {
	return {
		id: register.id,
		label: register.title,
	}
}

/**
 * The catalog with `catalogId` from the store's catalogs, matched as text.
 *
 * @param {string|number} catalogId The catalog id.
 * @return {object|undefined} The catalog.
 */
function findCatalog(catalogId) {
	return objectStore
		.getCollection('catalog')
		.results.find((catalog) => String(catalog.id) === String(catalogId))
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

.table-row-actions {
	width: 35px;
	text-align: center;
}

.table-row-text {
	white-space: nowrap;
}

.table-row-labels {
	width: 315px;
	max-width: 315px;
}

.td-labels {
	width: 100px;
	max-width: 100px;
	flex-wrap: wrap;
}

.viewObjectDialog .viewTable th.table-row-title,
.viewObjectDialog .viewTable td.table-row-title {
	width: 100%;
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
}
</style>
