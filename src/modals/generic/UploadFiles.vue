<script setup>
import { catalogStore, navigationStore, objectStore } from '../../store/store.js'
</script>

<!-- @dialog-shell exclude: still renders NcDialog/NcModal itself; moves to CnDialog after the release freeze (openspec dialogs-move-to-cndialog). -->
<template>
	<NcModal
		v-if="navigationStore.dialog === 'uploadFiles'"
		ref="modalRef"
		labelId="AddAttachmentModal"
		@close="closeDialog()">
		<div class="modal__content TestMappingMainModal">
			<h2>{{ t('opencatalogi', 'Add attachment') }}</h2>

			<div class="labelAndShareContainer">
				<NcSelect
					:modelValue="labelOptions.value"
					:options="labelOptions.options"
					:inputLabel="t('opencatalogi', 'Labels')"
					:disabled="loading || retryLoading || tagsLoading"
					:loading="tagsLoading"
					:taggable="true"
					:multiple="true"
					@update:modelValue="onLabelSelectionChange" />
				<NcCheckboxRadioSwitch
					v-model="share"
					:disabled="loading || retryLoading"
					:label="t('opencatalogi', 'Automatically publish')"
					type="switch">
					{{ t('opencatalogi', 'Automatically publish') }}
				</NcCheckboxRadioSwitch>
			</div>

			<div class="container">
				<div
					v-if="!labelOptions.value?.length || loading || retryLoading"
					class="filesListDragDropNotice tabPanelFileUpload">
					<div v-if="!labelOptions.value?.length">
						<NcNoteCard type="info">
							<p>
								{{
									t(
										'opencatalogi',
										'Select or create labels or select "No label" to add files',
									)
								}}
							</p>
						</NcNoteCard>
					</div>
					<div v-if="success !== null || error || duplicateWarning">
						<NcNoteCard v-if="success" type="success">
							<p>
								{{ t('opencatalogi', 'Files added successfully') }}
							</p>
						</NcNoteCard>
						<NcNoteCard v-if="error && !success" type="error">
							<p>
								{{
									t(
										'opencatalogi',
										'Something went wrong when adding files',
									)
								}}
							</p>
						</NcNoteCard>
						<NcNoteCard v-if="error && !success" type="error">
							<p>{{ error }}</p>
						</NcNoteCard>
						<NcNoteCard v-if="duplicateWarning" type="warning">
							<p>{{ duplicateWarning }}</p>
						</NcNoteCard>
						<div v-if="false">
							<NcNoteCard type="error">
								<p>
									{{
										t(
											'opencatalogi',
											'Select files with the correct extension',
										)
									}}
								</p>
							</NcNoteCard>
						</div>
					</div>
					<div
						class="filesListDragDropNoticeWrapper"
						:class="{
							'filesListDragDropNoticeWrapper--disabled':
								!labelOptions.value?.length
								|| loading
								|| retryLoading,
						}">
						<div class="filesListDragDropNoticeWrapperIcon">
							<TrayArrowDown :size="48" />
							<h3 class="filesListDragDropNoticeTitle">
								{{ t('opencatalogi', 'Drag a file or files here') }}
							</h3>
						</div>

						<h3 class="filesListDragDropNoticeTitle">
							{{ t('opencatalogi', 'Or') }}
						</h3>

						<div class="filesListDragDropNoticeTitle">
							<NcButton
								:disabled="
									loading
									|| retryLoading
									|| !labelOptions.value?.length
								"
								variant="primary"
								@click="openFileUpload()">
								<template #icon>
									<Plus :size="20" />
								</template>
								{{ t('opencatalogi', 'Add a file or files') }}
							</NcButton>
						</div>
					</div>
				</div>
				<div
					v-if="labelOptions.value?.length && !loading && !retryLoading"
					ref="dropZoneRef"
					class="filesListDragDropNotice tabPanelFileUpload">
					<div v-if="!labelOptions.value?.length">
						<NcNoteCard type="info">
							<p>
								{{
									t(
										'opencatalogi',
										'Select or create labels or select "No label" to add files',
									)
								}}
							</p>
						</NcNoteCard>
					</div>
					<div v-if="checkForTooBigFiles(files)">
						<NcNoteCard type="warning">
							<p class="folderLink">
								{{
									t(
										'opencatalogi',
										'If you want to add files larger than or equal to 512MB, go to the',
									)
								}}
								<NcButton
									variant="secondary"
									class="folderLinkButton"
									:aria-label="t('opencatalogi', 'Open folder')"
									@click="
										openFolder(
											publicationStore.publicationItem?.[
												'@self'
											]?.folder,
										)
									">
									<template #icon>
										<FolderOutline :size="20" />
									</template>
									{{ t('opencatalogi', 'folder') }}
								</NcButton>
								{{ t('opencatalogi', 'and add the files there.') }}
							</p>
						</NcNoteCard>
					</div>
					<div v-if="success !== null || error || duplicateWarning">
						<NcNoteCard v-if="success" type="success">
							<p>
								{{ t('opencatalogi', 'Files added successfully') }}
							</p>
						</NcNoteCard>
						<NcNoteCard v-if="error && !success" type="error">
							<p>
								{{
									t(
										'opencatalogi',
										'Something went wrong when adding files',
									)
								}}
							</p>
						</NcNoteCard>
						<NcNoteCard v-if="error && !success" type="error">
							<p>{{ error }}</p>
						</NcNoteCard>
						<NcNoteCard v-if="duplicateWarning" type="warning">
							<p>{{ duplicateWarning }}</p>
						</NcNoteCard>
						<div v-if="false">
							<NcNoteCard type="error">
								<p>
									{{
										t(
											'opencatalogi',
											'Select files with the correct extension',
										)
									}}
								</p>
							</NcNoteCard>
						</div>
					</div>
					<div
						class="filesListDragDropNoticeWrapper"
						:class="{
							'filesListDragDropNoticeWrapper--disabled':
								!labelOptions.value?.length
								|| loading
								|| retryLoading,
						}">
						<div class="filesListDragDropNoticeWrapperIcon">
							<TrayArrowDown :size="48" />
							<h3 class="filesListDragDropNoticeTitle">
								{{ t('opencatalogi', 'Drag a file or files here') }}
							</h3>
						</div>

						<h3 class="filesListDragDropNoticeTitle">
							{{ t('opencatalogi', 'Or') }}
						</h3>

						<div class="filesListDragDropNoticeTitle">
							<NcButton
								:disabled="
									loading
									|| retryLoading
									|| !labelOptions.value?.length
								"
								variant="primary"
								@click="openFileUpload()">
								<template #icon>
									<Plus :size="20" />
								</template>
								{{ t('opencatalogi', 'Add a file or files') }}
							</NcButton>
						</div>
					</div>
				</div>
				<table v-if="files" class="files-table">
					<thead>
						<tr class="files-table-tr">
							<th scope="col" class="files-table-td-status">
								<span class="hidden-visually">{{
									t('opencatalogi', 'Status')
								}}</span>
							</th>
							<th scope="col">
								{{ t('opencatalogi', 'File name') }}
							</th>
							<th scope="col">
								{{ t('opencatalogi', 'Size') }}
							</th>
							<th scope="col">
								{{ t('opencatalogi', 'Labels') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr
							v-for="file of files"
							:key="file.name"
							class="files-table-tr">
							<td>
								<CheckCircle
									v-if="file.status === 'uploaded'"
									class="success"
									:size="20" />
								<NcLoadingIcon
									v-if="file.status === 'uploading'"
									:size="20" />
								<AlphaXCircle
									v-if="file.status === 'failed'"
									class="failed"
									:size="20" />
								<Exclamation
									v-if="file.status === 'too_large'"
									class="failed"
									:size="20" />
							</td>
							<td
								class="files-table-td-name"
								:class="{
									'files-table-name-wrong': getTooBigFiles(
										file.size,
									),
								}">
								<span class="files-table-name">{{
									getFileNameAndExtension(file.name).name
								}}</span>
								<span class="files-table-extension"
									>.{{
										getFileNameAndExtension(file.name).extension
									}}</span
								>
							</td>
							<td>
								{{ bytesToSize(file.size) }}
							</td>
							<td class="files-table-td-labels">
								<span
									v-if="editingTags !== file.name"
									class="files-list__row-action--inline files-list__row-action-system-tags">
									<ul
										v-if="file.tags && file.tags.length > 0"
										class="files-list__system-tags"
										:aria-label="
											t(
												'opencatalogi',
												'Assigned collaborative tags',
											)
										">
										<li
											v-for="label of file.tags"
											:key="label"
											class="files-list__system-tag"
											:title="label">
											{{ label }}
										</li>
									</ul>
									<span
										v-if="!file.tags || file.tags.length === 0">
										{{ t('opencatalogi', 'No labels') }}
									</span>
								</span>
								<NcSelect
									v-if="editingTags === file.name"
									v-model="editedTags"
									:disabled="
										loading || retryLoading || tagsLoading
									"
									:loading="tagsLoading"
									:taggable="true"
									:multiple="true"
									:aria-label-combobox="
										labelOptionsEdit.inputLabel
									"
									:options="labelOptionsEdit.options" />

								<span class="buttonContainer">
									<!-- Tags Buttons -->
									<NcButton
										v-if="editingTags !== file.name"
										:title="t('opencatalogi', 'Edit labels')"
										:disabled="
											(editingTags
												&& editingTags !== file.name)
											|| loading
											|| retryLoading
											|| file.status === 'too_large'
											|| tagsLoading
										"
										:aria-label="
											t(
												'opencatalogi',
												'Edit tags for {name}',
												{ name: file.name },
											)
										"
										variant="secondary"
										class="editTagsButton"
										@click="
											((editingTags = file.name),
											(editedTags = file.tags))
										">
										<template #icon>
											<TagEdit :size="20" />
										</template>
									</NcButton>
									<NcButton
										v-if="editingTags === file.name"
										:title="t('opencatalogi', 'Save labels')"
										variant="primary"
										:aria-label="
											t(
												'opencatalogi',
												'Save tags for {name}',
												{ name: file.name },
											)
										"
										class="editTagsButton"
										@click="saveTags(file, editedTags)">
										<template #icon>
											<ContentSaveOutline :size="20" />
										</template>
									</NcButton>
									<NcButton
										v-if="editingTags === file.name"
										:aria-label="t('opencatalogi', 'Cancel')"
										:title="t('opencatalogi', 'Cancel')"
										variant="secondary"
										@click="cancelFileLabelEditing">
										<template #icon>
											<Cancel :size="20" />
										</template>
									</NcButton>

									<!-- File Actions -->
									<NcButton
										v-if="file.status === 'failed'"
										:aria-label="
											t('opencatalogi', 'Retry upload')
										"
										:title="t('opencatalogi', 'Retry upload')"
										variant="primary"
										@click="addAttachments(file)">
										<template #icon>
											<Refresh :size="20" />
										</template>
									</NcButton>
									<NcButton
										v-if="file.status === 'too_large'"
										:aria-label="
											t('opencatalogi', 'Remove from list')
										"
										:title="
											t('opencatalogi', 'Remove from list')
										"
										variant="primary"
										@click="removeFile(file.name)">
										<template #icon>
											<Minus :size="20" />
										</template>
									</NcButton>
								</span>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
			<div class="modalFooter">
				<div class="modalFooterStatus">
					<span v-if="!files">{{
						t('opencatalogi', 'No files selected')
					}}</span>
					<span v-if="files" class="uploadSummary">{{
						t('opencatalogi', '{uploaded} / {total} files uploaded', {
							uploaded: uploadedCount,
							total: files.length,
						})
					}}</span>
				</div>
				<div class="buttonContainer">
					<NcButton
						v-if="files && failedCount > 0"
						variant="secondary"
						:disabled="loading || retryLoading"
						@click="retryAllFailed">
						<template #icon>
							<Refresh
								:size="20"
								:class="{ loadingIcon: retryLoading }" />
						</template>
						{{
							retryLoading
								? t('opencatalogi', 'In progress...')
								: t('opencatalogi', 'Retry all ({count})', {
										count: failedCount,
									})
						}}
					</NcButton>
					<NcButton
						variant="primary"
						:disabled="loading || retryLoading"
						@click="closeDialog()">
						{{ t('opencatalogi', 'Done') }}
					</NcButton>
				</div>
			</div>
		</div>
	</NcModal>
</template>

<script>
import { dispatchObjectsChanged } from '@conduction/nextcloud-vue'
import { generateUrl } from '@nextcloud/router'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcLoadingIcon,
	NcModal,
	NcNoteCard,
	NcSelect,
} from '@nextcloud/vue'
import axios from 'axios'
import { isRef, ref } from 'vue'
import AlphaXCircle from 'vue-material-design-icons/AlphaXCircle.vue'
import Cancel from 'vue-material-design-icons/Cancel.vue'
import CheckCircle from 'vue-material-design-icons/CheckCircle.vue'
import ContentSaveOutline from 'vue-material-design-icons/ContentSaveOutline.vue'
import Exclamation from 'vue-material-design-icons/Exclamation.vue'
import FolderOutline from 'vue-material-design-icons/FolderOutline.vue'
import Minus from 'vue-material-design-icons/Minus.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import Refresh from 'vue-material-design-icons/Refresh.vue'
import TagEdit from 'vue-material-design-icons/TagEdit.vue'
import TrayArrowDown from 'vue-material-design-icons/TrayArrowDown.vue'
import { Attachment } from '../../entities/index.js'
import { EventBus } from '../../eventBus.js'
import { useFileSelection } from './../../composables/UseFileSelection.js'

const dropZoneRef = ref()

// The read of the attached files started when the dialog opened; a drop
// waits for it, so it is not checked against the files of before.
let attachmentsRead = null

const { openFileUpload, files, reset, setTags, rejectedDuplicates } =
	useFileSelection({
		allowMultiple: true,
		dropzone: dropZoneRef,
		namesReady: () => attachmentsRead,
	})

/**
 * The labels-select option that uploads files without tags. Options are plain
 * strings, so this translated text is also the option's identity.
 *
 * @return {string}
 */
const noLabelOption = () => t('opencatalogi', 'No label')

/**
 * UploadFiles — upload files to a publication's OpenRegister files endpoint.
 *
 * @spec openspec/specs/file-management/spec.md
 */
export default {
	name: 'UploadFiles',
	components: {
		NcModal,
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
		NcSelect,
		Cancel,
	},

	props: {
		dropFiles: {
			type: Array,
			required: false,
			default: null,
		},
	},

	data() {
		return {
			loading: false,
			retryLoading: false,
			success: null,
			error: false,
			duplicateWarning: null,
			share: false,
			editingTags: null,
			editedTags: [],
			labelOptions: {
				options: [noLabelOption()],
				value: [],
			},

			labelOptionsEdit: {
				inputLabel: 'Labels',
				multiple: true,
			},

			tagsLoading: false,
			uploadedCount: 0,
			failedCount: 0,
			initialTags: [],
			latestTags: [],
			newTags: [],
		}
	},

	computed: {
		// only used for watching
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
		files() {
			return files
		},

		// only used for watching
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
		rejectedDuplicatesList() {
			return rejectedDuplicates
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
		inputValidation() {
			const catalogiItem = new Attachment({
				...objectStore.getActiveObject('attachment'),
			})

			const result = catalogiItem.validate()

			return {
				success: result.success,
				errorMessages:
					result?.error?.issues.map(
						(issue) => `${issue.path.join('.')}: ${issue.message}`,
					) || [],

				fieldErrors: result?.error?.formErrors?.fieldErrors || {},
			}
		},
	},

	watch: {
		files: {
			/**
			 * @param newFiles
			 * @param oldFiles
			 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4
			 */
			handler(newFiles, oldFiles) {
				if (newFiles.value?.length) {
					this.addAttachments()
				}
			},

			deep: true,
		},

		labelOptions: {
			/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
			handler() {
				setTags(this.getLabels())
			},

			deep: true,
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
		success() {
			this.updateUploadCounts()
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
		error() {
			this.updateUploadCounts()
		},

		rejectedDuplicatesList: {
			/**
			 * @param newRef
			 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4
			 */
			handler(newRef) {
				const newRejected = newRef?.value?.names
				if (!Array.isArray(newRejected) || newRejected.length === 0) return
				// Clear any prior success/error so this warning isn't masked by
				// `v-if="error && !success"` and so the auto-clear timeout from
				// a previous warning doesn't truncate this one.
				this.success = null
				this.duplicateWarning = t(
					'opencatalogi',
					'These files were skipped because a file with the same name already exists: {names}',
					{ names: newRejected.join(', ') },
				)
				if (this._duplicateWarningTimer)
					clearTimeout(this._duplicateWarningTimer)
				this._duplicateWarningTimer = setTimeout(() => {
					this.duplicateWarning = null
				}, 5000)
			},

			deep: true,
		},
	},

	/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
	mounted() {
		objectStore.setActiveObject('attachment', [])
		this.getAllTags()
		this.updateUploadCounts()
		// watch for dialog open/close toggles to fire every time
		if (this._uploadFilesDialogUnwatch) this._uploadFilesDialogUnwatch()
		this._uploadFilesDialogUnwatch = this.$watch(
			() => navigationStore.dialog,
			(newVal, oldVal) => {
				if (newVal === 'uploadFiles' && oldVal !== 'uploadFiles') {
					this.onOpenModal()
				}
				if (oldVal === 'uploadFiles' && newVal !== 'uploadFiles') {
					this.onExternalClose()
				}
			},
			{ immediate: true },
		)
	},

	/**
	 * Tear down the dialog watcher and the pending duplicate-file warning timer.
	 *
	 * @return {void}
	 * @spec openspec/specs/retrofit-2026-05-26-object-modals/spec.md#requirement-object-file-attachment-management-req-objm-004
	 */
	unmounted() {
		if (this._uploadFilesDialogUnwatch)
			try {
				this._uploadFilesDialogUnwatch()
			} catch (e) {}
		// The duplicate-warning timeout writes `this.duplicateWarning` 5s later;
		// without this it fires against an unmounted instance.
		if (this._duplicateWarningTimer) {
			clearTimeout(this._duplicateWarningTimer)
			this._duplicateWarningTimer = null
		}
	},

	methods: {
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
		closeDialog() {
			// mark internal close to avoid duplicate external watcher emission
			this.__uploadFilesClosingInternally = true
			// compute safe tags to emit
			let tagsToEmit =
				Array.isArray(this.latestTags) && this.latestTags.length > 0
					? this.latestTags
					: []
			if (tagsToEmit.length === 0) {
				const stored =
					objectStore.getCollection && objectStore.getCollection('tags')
				if (Array.isArray(stored) && stored.length > 0) tagsToEmit = stored
			}
			// ensure latest tags are saved globally
			try {
				objectStore.setCollection('tags', tagsToEmit)
			} catch (e) {}
			// emit closed and tags-updated once
			EventBus.$emit('upload-files:closed', {
				tags: tagsToEmit,
				newTags: this.newTags,
			})
			if (Array.isArray(tagsToEmit) && tagsToEmit.length > 0) {
				EventBus.$emit('upload-files:tags-updated', {
					tags: tagsToEmit,
					newTags: this.newTags,
				})
			}
			navigationStore.setDialog(null)
			objectStore.setActiveObject(
				'publication',
				objectStore.getActiveObject('publication'),
			)
			catalogStore.fetchPublications()
			this.resetDialogState()
			setTimeout(() => {
				this.__uploadFilesClosingInternally = false
			}, 0)
		},

		/**
		 * @param bytes
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4
		 */
		bytesToSize(bytes) {
			const sizes = ['Bytes', 'KB', 'MB', 'GB', 'TB']
			if (bytes === 0) return 'n/a'
			const i = parseInt(Math.floor(Math.log(bytes) / Math.log(1024)))
			if (i === 0 && sizes[i] === 'Bytes') return '< 1 KB'
			if (i === 0) return bytes + ' ' + sizes[i]
			return (bytes / Math.pow(1024, i)).toFixed(1) + ' ' + sizes[i]
		},

		/**
		 * @param fullname
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4
		 */
		getFileNameAndExtension(fullname) {
			const lastDot = fullname.lastIndexOf('.')
			const name = fullname.slice(0, lastDot)
			const extension = fullname.slice(lastDot + 1)
			return { name, extension }
		},

		/**
		 * @param files
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4
		 */
		checkForTooBigFiles(files) {
			if (!files) return false
			const wrongFiles = files.filter((file) => {
				return this.getTooBigFiles(file.size)
			})

			wrongFiles.forEach((file) => {
				file.status = 'too_large'
			})

			return wrongFiles.length > 0
		},

		getTooBigFiles(size) {
			return size > 536870480 // 512MB
		},

		/**
		 * Apply a labels-select change. "No label" and real labels exclude each
		 * other: picking "No label" clears the labels, and picking a label while
		 * "No label" is selected replaces it.
		 *
		 * @param {Array<string>|null} selected The select's new value.
		 * @return {void}
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4
		 */
		onLabelSelectionChange(selected) {
			const noLabel = noLabelOption()
			const list = Array.isArray(selected) ? selected : []
			if (list.includes(noLabel) && list.length > 1) {
				this.labelOptions.value = this.labelOptions.value?.includes(noLabel)
					? list.filter((label) => label !== noLabel)
					: [noLabel]
				return
			}
			this.labelOptions.value = list
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
		getLabels() {
			if (this.labelOptions.value?.includes(noLabelOption())) {
				return null
			} else {
				return this.labelOptions.value
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
		async getAllTags() {
			this.tagsLoading = true
			try {
				const response = await fetch(
					'/index.php/apps/openregister/api/tags',
					{ method: 'get' },
				)
				const data = await response.json().catch(() => [])

				const tagSet = new Set(Array.isArray(data) ? data : [])
				// merge with tags from current publication attachments (if collection exists and is array)
				let attachmentsCollection = []
				try {
					const attCol =
						objectStore.getCollection
						&& objectStore.getCollection('publicationAttachments')
					attachmentsCollection = Array.isArray(attCol?.results)
						? attCol.results
						: []
				} catch (_) {
					attachmentsCollection = []
				}
				for (const att of attachmentsCollection) {
					if (Array.isArray(att?.labels)) {
						for (const label of att.labels) tagSet.add(label)
					}
				}
				// also merge with previously stored tags in store, if present
				try {
					const storedTags =
						objectStore.getCollection
						&& objectStore.getCollection('tags')
					if (Array.isArray(storedTags)) {
						for (const t of storedTags) tagSet.add(t)
					}
				} catch (_) {}

				const tags = Array.from(tagSet).sort()

				const noLabel = noLabelOption()
				const newLabelOptions = [
					noLabel,
					...tags.filter((tag) => tag !== noLabel),
				]
				const newLabelOptionsEdit = [...tags]

				this.labelOptions.options = newLabelOptions
				this.labelOptionsEdit.options = newLabelOptionsEdit

				if (this.initialTags.length === 0) {
					this.initialTags = [...newLabelOptionsEdit]
				}
				this.latestTags = [...newLabelOptionsEdit]
				this.newTags = this.latestTags.filter(
					(t) => !this.initialTags.includes(t),
				)
				// save globally so other views may pull
				try {
					objectStore.setCollection('tags', this.latestTags)
				} catch (e) {}
				// notify listeners about fresh tags
				EventBus.$emit('upload-files:tags-fetched', {
					tags: this.latestTags,
					newTags: this.newTags,
				})
			} catch (e) {
				console.error('Failed to fetch tags', e)
			} finally {
				this.tagsLoading = false
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
		onOpenModal() {
			this.initialTags = []
			this.latestTags = []
			this.newTags = []
			this.labelOptions.value = []
			EventBus.$emit('upload-files:opened')
			this.getAllTags()
			this.applySchemaDefaults()
			this.refreshAttachments()
		},

		/**
		 * Store the active publication's current files, so the duplicate-name check does not block a file that was deleted after an earlier upload. A drop waits for this read. When the files cannot be read, the stored files are kept.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/file-management/spec.md
		 */
		refreshAttachments() {
			const publication = objectStore.getActiveObject('publication')
			attachmentsRead = publication?.id
				? this.readAttachments(publication).catch(() => {})
				: null
			return attachmentsRead ?? Promise.resolve()
		},

		/**
		 * Store the publication's files. When they cannot be read, the stored files are kept.
		 *
		 * @param {object} publication - The publication
		 * @return {Promise<void>}
		 * @spec openspec/specs/file-management/spec.md
		 */
		async readAttachments(publication) {
			const { registerId, schemaId } = this.getRegisterSchemaIds(publication)
			const response = await fetch(
				generateUrl(
					'/apps/openregister/api/objects/{registerId}/{schemaId}/{objectId}/files',
					{ registerId, schemaId, objectId: publication.id },
				),
			)
			if (!response.ok) return
			const attachments = await response.json()
			objectStore.setCollection(
				'publicationAttachments',
				attachments?.results || [],
			)
		},

		/**
		 * Seed the `share` toggle from the active publication's schema
		 * (`configuration.defaultAutoShare`). Falls back to `false`
		 * when the schema, the key or the lookup itself is missing —
		 * existing behaviour for schemas that don't opt in.
		 *
		 * @spec openspec/changes/feature-2026-05-26-default-auto-share/tasks.md#task-1
		 * @return {Promise<void>}
		 */
		async applySchemaDefaults() {
			this.share = false
			try {
				const publication = objectStore.getActiveObject('publication')
				const schemaRef = publication?.['@self']?.schema
				if (!schemaRef) return

				let configuration =
					typeof schemaRef === 'object' && schemaRef !== null
						? schemaRef.configuration
						: null

				if (!configuration) {
					const schemaId =
						typeof schemaRef === 'object'
							? schemaRef.id || schemaRef.uuid || schemaRef.slug
							: schemaRef
					if (!schemaId) return
					const response = await fetch(
						`/index.php/apps/openregister/api/schemas/${schemaId}`,
					)
					if (!response.ok) return
					const schema = await response.json().catch(() => null)
					configuration = schema?.configuration || null
				}

				if (configuration?.defaultAutoShare === true) {
					this.share = true
				}
			} catch (e) {
				// Non-fatal — keep the safe default (off) so a network
				// hiccup never silently flips publications to "share on upload".
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
		onExternalClose() {
			if (this.__uploadFilesClosingInternally) {
				this.__uploadFilesClosingInternally = false
				return
			}
			// compute safe tags source
			let tagsToEmit =
				Array.isArray(this.latestTags) && this.latestTags.length > 0
					? this.latestTags
					: []
			if (tagsToEmit.length === 0) {
				const stored =
					objectStore.getCollection && objectStore.getCollection('tags')
				if (Array.isArray(stored) && stored.length > 0) tagsToEmit = stored
			}
			// emit the same close events as closeDialog
			EventBus.$emit('upload-files:closed', {
				tags: tagsToEmit,
				newTags: this.newTags || [],
			})
			if (Array.isArray(tagsToEmit) && tagsToEmit.length > 0) {
				EventBus.$emit('upload-files:tags-updated', {
					tags: tagsToEmit,
					newTags: this.newTags || [],
				})
			}
			this.resetDialogState()
		},

		/**
		 * Clear the file selection, messages, label selection, per-file label editing and tag bookkeeping.
		 * The fetched label options are kept.
		 *
		 * @return {void}
		 * @spec openspec/specs/file-management/spec.md
		 */
		resetDialogState() {
			this.success = null
			this.error = null
			this.duplicateWarning = null
			if (this._duplicateWarningTimer) {
				clearTimeout(this._duplicateWarningTimer)
				this._duplicateWarningTimer = null
			}
			reset()
			this.labelOptions.value = []
			this.editingTags = null
			this.editedTags = []
			this.initialTags = []
			this.latestTags = []
			this.newTags = []
		},

		/**
		 * Opens the folder URL in a new tab after parsing the encoded URL and converting to Nextcloud format
		 *
		 * @param {string} url - The encoded folder URL to open (e.g. "Open Registers\/Publicatie Register\/Publicatie\/123")
		 */
		/**
		 * @param url
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4
		 */
		openFolder(url) {
			// Parse the encoded URL by replacing escaped characters
			const decodedUrl = url.replace(/\\\//g, '/')

			// Ensure URL starts with forward slash
			const normalizedUrl = decodedUrl.startsWith('/')
				? decodedUrl
				: '/' + decodedUrl

			// Construct the proper Nextcloud Files app URL with the normalized path
			// Use window.location.origin to get the current domain instead of hardcoding
			const nextcloudUrl = `${window.location.origin}/index.php/apps/files/files?dir=${encodeURIComponent(normalizedUrl)}`

			// Open URL in new tab
			window.open(nextcloudUrl, '_blank')
		},

		/**
		 * @param file
		 * @param editedTags
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4
		 */
		async saveTags(file, editedTags) {
			try {
				if (file && file.id) {
					const publication = objectStore.getActiveObject('publication')
					const { registerId, schemaId } =
						this.getRegisterSchemaIds(publication)
					const endpoint = `/index.php/apps/openregister/api/objects/${registerId}/${schemaId}/${publication.id}/files/${file.id}`

					const response = await fetch(endpoint, {
						method: 'PUT',
						headers: { 'Content-Type': 'application/json' },
						body: JSON.stringify({ tags: editedTags }),
					})

					if (!response.ok) {
						throw new Error(
							`Failed to update file tags: ${response.statusText}`,
						)
					}

					try {
						file.tags = Array.isArray(editedTags) ? [...editedTags] : []
					} catch (_) {}

					const getAttachments = await fetch(
						`/index.php/apps/openregister/api/objects/${registerId}/${schemaId}/${publication.id}/files`,
					)
					const attachments = await getAttachments.json().catch(() => null)
					try {
						objectStore.setCollection(
							'publicationAttachments',
							attachments?.results || [],
						)
					} catch (_) {}
					catalogStore.fetchPublications()

					this.success = 'File labels updated successfully'
					setTimeout(() => {
						this.success = null
					}, 3000)
				} else {
					file.tags = editedTags
					file.status = 'pending'
					const idMap = await this.addAttachments(file)
					const newId =
						idMap && (idMap[file.name] || idMap[file.title] || null)
					try {
						if (newId) file.id = newId
					} catch (_) {}
				}
			} catch (error) {
				console.error('Error saving tags:', error)
				this.error =
					'Failed to save file labels: ' + (error?.message || error)
				setTimeout(() => {
					this.error = null
				}, 5000)
			} finally {
				this.editingTags = null
				this.editedTags = []
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
		cancelFileLabelEditing() {
			this.editingTags = null
			this.editedTags = []
		},

		/**
		 * @param fileName
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4
		 */
		removeFile(fileName) {
			reset(fileName)
			if (this.editingTags === fileName) {
				this.editingTags = null
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
		checkIfDisabled() {
			if (
				objectStore.getActiveObject('attachment').downloadUrl
				|| objectStore.getActiveObject('attachment').title
			)
				return true
			return false
		},

		/**
		 * @param specificFile
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4
		 */
		async addAttachments(specificFile = null) {
			this.loading = true
			this.error = null

			try {
				let filesToUpload = []
				const idMap = {}

				if (specificFile) {
					filesToUpload = [specificFile]
				} else {
					filesToUpload = this.files.value.filter(
						(file) =>
							file.status !== 'uploaded'
							&& file.status !== 'uploading'
							&& file.status !== 'failed',
					)

					filesToUpload = filesToUpload.filter(
						(file) => !this.getTooBigFiles(file.size),
					)
				}

				if (filesToUpload.length === 0) {
					this.loading = false
					return
				}

				filesToUpload.forEach((file) => {
					file.status = 'uploading'
				})

				const uploadPromises = filesToUpload.map((file) => {
					return this.createPublicationAttachment(
						[file],
						reset,
						this.share,
					)
						.then((response) => {
							if (response.status === 200) {
								file.status = 'uploaded'
								try {
									const payload = Array.isArray(response?.data)
										? response.data
										: []
									const created = payload && payload[0]
									if (created && created.id) {
										file.id = created.id
										idMap[file.name] = created.id
									}
								} catch (_) {}
							} else {
								file.status = 'failed'
							}
							this.updateUploadCounts()
							return response
						})
						.catch((error) => {
							file.status = 'failed'
							this.updateUploadCounts()
							throw error
						})
				})

				const results = await Promise.allSettled(uploadPromises)

				const publication = objectStore.getActiveObject('publication')
				const { registerId, schemaId } =
					this.getRegisterSchemaIds(publication)
				// Refresh the list before the follow-up fetches below can fail.
				if (results.some((r) => r.status === 'fulfilled')) {
					dispatchObjectsChanged({
						register: registerId,
						schema: schemaId,
						id: publication.id,
					})
				}

				await this.getAllTags()

				const getAttachments = await fetch(
					generateUrl(
						'/apps/openregister/api/objects/{registerId}/{schemaId}/{objectId}/files',
						{ registerId, schemaId, objectId: publication.id },
					),
				)
				const attachments = await getAttachments.json()
				objectStore.setCollection(
					'publicationAttachments',
					attachments?.results || [],
				)

				catalogStore.fetchPublications()

				const rejected = results.filter((r) => r.status === 'rejected')
				if (rejected.length > 0) {
					this.error = this.uploadErrorMessage(rejected[0].reason)
				} else {
					this.success = true
				}

				EventBus.$emit('upload-files:uploaded', {
					publicationId: publication.id,
					uploadedCount: results.filter((r) => r.status === 'fulfilled')
						.length,
					failedCount: rejected.length,
				})

				this.updateUploadCounts()
				if (specificFile) return idMap
			} catch (err) {
				this.error = this.uploadErrorMessage(err)
			} finally {
				this.loading = false
				this.tagsLoading = false
			}
		},

		/**
		 * What the dialog says about a failed upload: a rate limit (429) in words, else the server's own error, else the error itself.
		 *
		 * @param {object} error - The failed upload's error
		 * @return {string} The message
		 * @spec openspec/changes/archive/2026-05-31-retrofit-2026-05-26-object-modals/tasks.md#task-4
		 */
		uploadErrorMessage(error) {
			if (error?.response?.status === 429) {
				return t(
					'opencatalogi',
					'Too many uploads in a short time: the server allows a limited number per minute. Wait a minute, then retry the files that failed.',
				)
			}
			return error?.response?.data?.error ?? String(error)
		},

		// Utility method to get register and schema IDs from publication object
		/**
		 * @param publication
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4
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

		/**
		 * @param files
		 * @param reset
		 * @param share
		 * @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4
		 */
		async createPublicationAttachment(files, reset, share = false) {
			if (!files) {
				throw Error('No files to import')
			}
			if (!reset) {
				throw Error('No reset function to call')
			}

			const formData = new FormData()

			// Flatten and format the files and tags
			if (isRef(files)) files = files.value

			// At this point, files should be an array.
			if (!Array.isArray(files)) {
				throw new Error('Files is not an array')
			}

			files.forEach((file) => {
				formData.append('files[]', file)
				if (file.tags?.length > 0) {
					formData.append('tags[]', file.tags.join(','))
				}
			})

			formData.append('share', share.toString())

			const publication = objectStore.getActiveObject('publication')
			const { registerId, schemaId } = this.getRegisterSchemaIds(publication)

			return await axios
				.post(
					`/index.php/apps/openregister/api/objects/${registerId}/${schemaId}/${publication.id}/filesMultipart`,
					formData,
					{
						headers: {
							'Content-Type': 'multipart/form-data',
						},
					},
				)
				.then((response) => {
					console.info('Importing files:', response.data)
					return response
				})
				.catch((err) => {
					console.error('Error importing files:', err)
					throw err
				})
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
		async retryAllFailed() {
			this.retryLoading = true
			const uploadPromises = this.files.value
				.filter((file) => file.status === 'failed')
				.map((file) => {
					file.status = 'uploading'
					return this.createPublicationAttachment(
						[file],
						reset,
						this.share,
					)
						.then((response) => {
							if (response.status === 200) {
								file.status = 'uploaded'
							} else {
								file.status = 'failed'
							}
							this.updateUploadCounts()
							return response
						})
						.catch((error) => {
							file.status = 'failed'
							this.updateUploadCounts()
							throw error
						})
				})

			const results = await Promise.allSettled(uploadPromises)

			const publication = objectStore.getActiveObject('publication')
			if (publication?.id) {
				const fulfilledCount = results.filter(
					(r) => r.status === 'fulfilled',
				).length
				const rejectedCount = results.filter(
					(r) => r.status === 'rejected',
				).length
				if (fulfilledCount > 0) {
					try {
						const { registerId, schemaId } =
							this.getRegisterSchemaIds(publication)
						dispatchObjectsChanged({
							register: registerId,
							schema: schemaId,
							id: publication.id,
						})
						const getAttachments = await fetch(
							generateUrl(
								'/apps/openregister/api/objects/{registerId}/{schemaId}/{objectId}/files',
								{ registerId, schemaId, objectId: publication.id },
							),
						)
						const attachments = await getAttachments
							.json()
							.catch(() => null)
						objectStore.setCollection(
							'publicationAttachments',
							attachments?.results || [],
						)
					} catch (_) {
						/* ignore */
					}
				}
				EventBus.$emit('upload-files:uploaded', {
					publicationId: publication.id,
					uploadedCount: fulfilledCount,
					failedCount: rejectedCount,
				})
			}

			this.updateUploadCounts()
			this.retryLoading = false
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-4 */
		updateUploadCounts() {
			if (!this.files || !this.files.value) {
				this.uploadedCount = 0
				this.failedCount = 0
				return
			}
			const filesArr = this.files.value
			this.uploadedCount = filesArr.filter(
				(f) => f.status === 'uploaded',
			).length
			this.failedCount = filesArr.filter((f) => f.status === 'failed').length
		},
	},
}
</script>

<style>
div[class='modal-container']:has(.TestMappingMainModal) {
	width: clamp(1000px, 100%, 1200px) !important;
	z-index: 13000 !important;
}

div[class='modal-container']:has(.TestMappingMainModal) .modal-mask {
	z-index: 12999 !important;
}

div[class='modal-container']:has(.TestMappingMainModal) .modal,
div[class='modal-container']:has(.TestMappingMainModal) .modal__content {
	z-index: 13000 !important;
}
</style>

<style scoped>
.zaakDetailsContainer {
	margin-block-start: var(--OC-margin-20);
	margin-inline-start: var(--OC-margin-20);
	margin-inline-end: var(--OC-margin-20);
}

.filesListDragDropNoticeWrapper--disabled {
	opacity: 0.4;
}

.success {
	color: var(--color-element-success);
}

.folderLink {
	display: flex;
	align-items: center;
}

.folderLinkButton {
	margin-inline-start: 1ch;
	margin-inline-end: 1ch;
}

.importButtonContainer {
	display: flex;
	justify-content: flex-end;
}

.container {
	padding-inline: 25px;
}

.modalFooter {
	position: relative;
	display: flex;
	justify-content: flex-end;
	align-items: center;
	gap: 10px;
	padding: 0 25px 15px 25px;
}

.modalFooterStatus {
	position: absolute;
	inset-inline-start: 50%;
	transform: translateX(-50%);
	color: var(--color-text-maxcontrast);
	pointer-events: none;
}

.files-table-name-wrong > span {
	color: var(--color-error) !important;
}

.files-table {
	width: 100%;
	border-collapse: collapse;
}

.files-table-td-name {
	overflow: hidden;
	white-space: nowrap;
	text-overflow: ellipsis;
	max-width: 75ch;
}

.files-table-td-name span {
	float: inline-start;
	overflow: hidden;
	white-space: nowrap;
	text-overflow: ellipsis;
	max-width: calc(100% - 15%);
}

.files-table-td-status {
	width: 40px;
}

.files-table-name {
	color: var(--color-main-text);
}

.files-table-extension {
	color: var(--color-text-maxcontrast);
}

.files-table-tr {
	color: var(--color-text-maxcontrast);
	border-bottom: 1px solid var(--color-border);
}

.files-table-tr:hover {
	background-color: var(--color-background-hover);
	--color-text-maxcontrast: var(--color-main-text);
	--color-border: var(--color-border-dark);
}

.files-table-tr > td {
	height: 55px;
}

.files-table-remove-button {
	text-align: -webkit-right;
}

.files-list__row-icon {
	position: relative;
	display: flex;
	overflow: visible;
	align-items: center;
	flex: 0 0 32px;
	justify-content: center;
	width: 32px;
	height: 100%;
	margin-inline-end: var(--checkbox-padding);
	color: var(--color-primary-element);
}

.files-list__row-action-system-tags {
	margin-inline-end: 7px;
	display: flex;
}

.files-list__system-tags {
	--min-size: 32px;
	display: flex;
	justify-content: center;
	align-items: center;
	min-width: calc(var(--min-size) * 2);
	max-width: 300px;
}

.files-list__system-tag {
	padding: 5px 10px;
	border: 1px solid;
	border-radius: var(--border-radius-pill);
	border-color: var(--color-border);
	color: var(--color-text-maxcontrast);
	height: var(--min-size);
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
	line-height: 22px;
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

.files-table-td-labels {
	display: flex;
	justify-content: space-between;
	text-align: unset;
	align-items: center;
	align-items: end;
	box-sizing: border-box;
}

.labelAndShareContainer {
	display: flex;
	justify-content: center;
	align-items: end;
	margin-block-end: 15px;
	gap: 10px;
}

.failed {
	color: var(--color-element-error);
}

.buttonContainer {
	display: flex;
	gap: 10px;
}

.uploadSummaryContainer {
	margin-block-end: 20px;
	display: flex;
	justify-content: space-between;
	align-items: center;
}

.uploadSummary {
	font-weight: bold;
}

.loadingIcon {
	animation: spin 1s linear infinite;
}

/* WCAG 2.3.3. Slowed rather than stopped: this spinner is the only signal that
   an upload is still in flight, so removing its motion would remove the
   information. */
@media (prefers-reduced-motion: reduce) {
	.loadingIcon {
		animation-duration: 6s;
	}
}

@keyframes spin {
	from {
		transform: rotate(0deg);
	}
	to {
		transform: rotate(360deg);
	}
}
</style>
