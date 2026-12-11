<script setup>
/**
 * EditAttachmentModal — update attachment metadata via updateObject('attachment').
 *
 * @spec openspec/specs/file-management/spec.md
 */
import { translate as t } from '@nextcloud/l10n'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcLoadingIcon,
	NcModal,
	NcNoteCard,
	NcSelectTags,
	NcTextField,
} from '@nextcloud/vue'
import { computed, ref } from 'vue'
import ContentSave from 'vue-material-design-icons/ContentSave.vue'
import { navigationStore, objectStore } from '../../store/store.js'

/**
 * Loading state for the component
 *
 * @type {import('vue').Ref<boolean>}
 */
const loading = ref(false)

/**
 * Success state for the component: null = form, true = saved, false = failed
 *
 * @type {import('vue').Ref<boolean|null>}
 */
const success = ref(null)

/**
 * Error message from the failed save, if any
 *
 * @type {import('vue').Ref<string|null>}
 */
const errorMessage = ref(null)

/**
 * Get the active attachment from the store
 *
 * @return {object | null}
 */
const attachment = computed(() => objectStore.getActiveObject('attachment'))

/**
 * Handle save action
 *
 * @return {Promise<void>}
 */
async function handleSave() {
	loading.value = true
	errorMessage.value = null
	try {
		await objectStore.updateObject(
			'attachment',
			attachment.value.id,
			attachment.value,
		)
		await objectStore.fetchCollection('attachment')
		success.value = true
	} catch (err) {
		console.error('Error updating attachment:', err)
		success.value = false
		errorMessage.value = err.message
	} finally {
		loading.value = false
	}
}

/**
 * Handle cancel action
 *
 * @return {void}
 */
function handleCancel() {
	navigationStore.setModal(false)
}
</script>

<!-- @dialog-shell exclude: still renders NcDialog/NcModal itself; moves to CnDialog after the release freeze (openspec dialogs-move-to-cndialog). -->
<template>
	<NcModal
		ref="modalRef"
		class="editAttachmentModal"
		labelId="editAttachmentModal"
		@close="handleCancel">
		<div class="modal__content">
			<h2>{{ t('opencatalogi', 'Edit Attachment') }}</h2>
			<div v-if="success !== null || errorMessage">
				<NcNoteCard v-if="success" type="success">
					<p>{{ t('opencatalogi', 'Attachment successfully updated') }}</p>
				</NcNoteCard>
				<NcNoteCard v-if="success === false" type="error">
					<p>
						{{
							t(
								'opencatalogi',
								'Something went wrong while updating the attachment',
							)
						}}
					</p>
				</NcNoteCard>
				<NcNoteCard v-if="errorMessage" type="error">
					<p>{{ errorMessage }}</p>
				</NcNoteCard>
			</div>
			<div v-if="success === null && attachment" class="form-group">
				<NcTextField
					v-model="attachment.title"
					:label="t('opencatalogi', 'Title')"
					:disabled="loading" />
				<NcTextField
					v-model="attachment.description"
					:label="t('opencatalogi', 'Description')"
					:disabled="loading" />
				<NcSelectTags
					v-model="attachment.tags"
					:label="t('opencatalogi', 'Tags')"
					:aria-label-combobox="t('opencatalogi', 'Tags')"
					:disabled="loading" />
				<NcCheckboxRadioSwitch
					v-model="attachment.published"
					:disabled="loading">
					{{ t('opencatalogi', 'Published') }}
				</NcCheckboxRadioSwitch>
			</div>

			<span class="buttonContainer">
				<NcButton @click="handleCancel">
					{{
						success
							? t('opencatalogi', 'Close')
							: t('opencatalogi', 'Cancel')
					}}
				</NcButton>
				<NcButton
					v-if="success === null"
					:disabled="loading"
					variant="primary"
					@click="handleSave">
					<template #icon>
						<NcLoadingIcon v-if="loading" :size="20" />
						<ContentSave v-else :size="20" />
					</template>
					{{ t('opencatalogi', 'Save') }}
				</NcButton>
			</span>
		</div>
	</NcModal>
</template>

<style scoped>
.modal__content {
	padding: 20px;
}

.buttonContainer {
	display: flex;
	justify-content: flex-end;
	gap: 10px;
	margin-top: 20px;
}

.form-group {
	display: flex;
	flex-direction: column;
	gap: 10px;
	margin-top: 20px;
}
</style>
