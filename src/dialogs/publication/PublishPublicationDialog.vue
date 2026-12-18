<!--
  - SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<script setup>
import { computed, ref } from 'vue'
import { navigationStore, objectStore } from '../../store/store.js'
</script>

<template>
	<CnDialog
		v-if="navigationStore.dialog === 'publishPublication'"
		ref="dialogRef"
		class="publishPublicationDialog"
		labelId="publishPublicationDialog"
		@close="closeDialog">
		<div class="dialog__content">
			<h2>
				{{
					publication.status === 'Published'
						? t('opencatalogi', 'Depublish publication')
						: t('opencatalogi', 'Publish publication')
				}}: {{ publication.title }}
			</h2>
			<div v-if="success !== null || error">
				<NcNoteCard v-if="success" type="success">
					<p>
						{{ t('opencatalogi', 'Publication successfully published') }}
					</p>
				</NcNoteCard>
				<NcNoteCard v-if="!success" type="error">
					<p>
						{{
							t(
								'opencatalogi',
								'Something went wrong while publishing the publication',
							)
						}}
					</p>
				</NcNoteCard>
				<NcNoteCard v-if="error" type="error">
					<p>{{ error }}</p>
				</NcNoteCard>
			</div>
			<div v-if="success === null" class="form-group">
				<p>
					{{
						t(
							'opencatalogi',
							'Do you want to publish the publication {name}?',
							{ name: publication.title },
						)
					}}
				</p>
			</div>

			<span class="buttonContainer">
				<NcButton @click="navigationStore.setDialog(false)">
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
					@click="handleCopy">
					<template #icon>
						<span>
							<NcLoadingIcon v-if="loading" :size="20" />
							<ContentCopy v-if="!loading" :size="20" />
						</span>
					</template>
					{{ t('opencatalogi', 'Publish') }}
				</NcButton>
			</span>
		</div>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
/**
 * PublishPublicationDialog — confirmation dialog for publishing/depublishing a publication.
 *
 * @spec openspec/specs/publications/spec.md
 */
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
// icons
import ContentCopy from 'vue-material-design-icons/ContentCopy.vue'

/**
 * Loading state for the component
 *
 * @type {import('vue').Ref<boolean>}
 */
const loading = ref(false)

/**
 * Success state for the component
 *
 * @type {import('vue').Ref<boolean|null>}
 */
const success = ref(null)

/**
 * Error state for the component
 *
 * @type {import('vue').Ref<string|null>}
 */
const error = ref(null)

/**
 * Get the active menu from the store
 *
 * @return {object | null}
 */
const menu = computed(() => objectStore.getActiveObject('menu'))

/**
 * Handle copy action
 *
 * @return {Promise<void>}
 */
async function handleCopy() {
	loading.value = true
	try {
		const newMenu = {
			...menu.value,
			id: null,
			title: `${menu.value.title} (kopie)`,
		}
		await objectStore.createObject('menu', newMenu)
		success.value = true
	} catch (error) {
		console.error('Error copying menu:', error)
		success.value = false
		error.value = error.message
	} finally {
		loading.value = false
	}
}

export default {
	name: 'PublishPublicationDialog',
	components: {
		CnDialog,
		NcButton,
		NcNoteCard,
		NcLoadingIcon,
	},

	data() {
		return {
			loading: false,
			success: null,
			error: null,
		}
	},

	computed: {
		/** @spec openspec/changes/retrofit-2026-05-26-generic-dialogs/tasks.md#task-3 */
		publication() {
			return objectStore.getActiveObject('publication')
		},
	},

	methods: {
		/** @spec openspec/changes/retrofit-2026-05-26-generic-dialogs/tasks.md#task-3 */
		closeDialog() {
			this.navigationStore.setDialog(false)
		},
	},
}
</script>

<style scoped>
.dialog__content {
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
