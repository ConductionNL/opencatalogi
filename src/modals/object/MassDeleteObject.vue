<!--
  - SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<script setup>
import { catalogStore, navigationStore, objectStore } from '../../store/store.js'
</script>

<template>
	<CnDialog
		:name="dialogTitle"
		:canClose="true"
		size="normal"
		class="mass-action-dialog"
		@update:open="handleDialogClose">
		<!-- Object Selection Review -->
		<div v-if="success === null" class="delete-step">
			<NcNoteCard type="info">
				{{
					t(
						'opencatalogi',
						'Publications will be soft deleted and moved to the',
					)
				}}
				<a
					href="#"
					class="deleted-link"
					@click.prevent="navigateToDeleted"
					>{{ t('opencatalogi', 'deleted publications section') }}</a
				>{{
					t(
						'opencatalogi',
						". They will be retained according to their schema's configured retention period and automatically permanently deleted after wards.",
					)
				}}
			</NcNoteCard>

			<SelectedObjectsList
				:title="
					(objectStore.selectedObjects?.length || 0) === 1
						? t('opencatalogi', 'Publication to Delete')
						: t('opencatalogi', 'Selected Publications')
				"
				:showRemove="true" />
		</div>

		<NcNoteCard v-if="success" type="success">
			<p>
				{{
					originalSelectedCount > 1
						? t('opencatalogi', '{type}s successfully deleted', {
								type: t('opencatalogi', 'Publication'),
							})
						: t('opencatalogi', '{type} successfully deleted', {
								type: t('opencatalogi', 'Publication'),
							})
				}}
			</p>
		</NcNoteCard>
		<NcNoteCard v-if="error" type="error">
			<p>{{ error }}</p>
		</NcNoteCard>

		<template #actions>
			<NcButton @click="closeDialog">
				<template #icon>
					<Cancel :size="20" />
				</template>
				{{
					success === null
						? t('opencatalogi', 'Cancel')
						: t('opencatalogi', 'Close')
				}}
			</NcButton>
			<NcButton
				v-if="success === null"
				:disabled="
					loading || (objectStore.selectedObjects?.length || 0) === 0
				"
				variant="error"
				@click="deleteObject()">
				<template #icon>
					<NcLoadingIcon v-if="loading" :size="20" />
					<TrashCanOutline v-if="!loading" :size="20" />
				</template>
				{{ t('opencatalogi', 'Delete') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import Cancel from 'vue-material-design-icons/Cancel.vue'
import TrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import SelectedObjectsList from '../../components/SelectedObjectsList.vue'

/**
 * @spec openspec/specs/generic-object-modals/spec.md
 */
export default {
	name: 'MassDeleteObject',
	components: {
		CnDialog,
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
		SelectedObjectsList,
		// Icons
		TrashCanOutline,
		Cancel,
	},

	props: {
		// No props needed - always uses selected objects from store
	},

	data() {
		return {
			success: null,
			loading: false,
			error: false,
			result: null,
			closeModalTimeout: null,
			originalSelectedCount: 0,
		}
	},

	computed: {
		/**
		 * Get the objects to operate on from selected objects
		 *
		 * @return {Array<object>} Array of objects to delete
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-3 */
		objectsToDelete() {
			return objectStore.selectedObjects || []
		},

		/**
		 * Get the dialog title based on number of objects
		 *
		 * @return {string} Dialog title
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-3 */
		dialogTitle() {
			const count = objectStore.selectedObjects?.length || 0
			if (count === 1) {
				return 'Delete publication'
			}
			return `Delete ${count} publication${count !== 1 ? 's' : ''}`
		},
	},

	mounted() {
		this.initializeSelection()
	},

	methods: {
		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-3 */
		initializeSelection() {
			// Store the original count for success message
			this.originalSelectedCount = objectStore.selectedObjects?.length || 0
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-3 */
		closeDialog() {
			// Clear any pending timeout that might reopen the dialog
			if (this.closeModalTimeout) {
				clearTimeout(this.closeModalTimeout)
				this.closeModalTimeout = null
			}
			navigationStore.setDialog(false)
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-3 */
		navigateToDeleted() {
			// Close the dialog first
			this.closeDialog()
			// Navigate to the deleted objects section
			this.$router.push('/deleted')
		},

		/** @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-3 */
		async deleteObject() {
			this.loading = true

			try {
				// Get the objects to delete
				const objectsToProcess = [...(objectStore.selectedObjects || [])]

				// Use the store's mass delete method
				const { successful, failed } =
					await objectStore.massDeleteObjects(objectsToProcess)

				this.reportDeletion({ successful, failed })
			} catch (error) {
				this.success = false
				this.error =
					error.message || 'An error occurred while deleting objects'
			} finally {
				this.loading = false
			}
		},

		/**
		 * Show the outcome of a mass delete: on any success refresh the
		 * publications and close after two seconds unless something failed;
		 * name how many failed.
		 *
		 * @param {{successful: Array, failed: Array}} outcome - The results
		 * @return {void}
		 */
		reportDeletion({ successful, failed }) {
			if (successful.length > 0) {
				this.success = true
				// Refresh publications using catalogStore
				catalogStore.fetchPublications()

				// Only auto-close if there are no failures
				if (failed.length === 0) {
					this.closeModalTimeout = setTimeout(() => {
						this.closeDialog()
					}, 2000)
				}
			}

			if (failed.length > 0) {
				this.error = `Failed to delete ${failed.length} object${failed.length > 1 ? 's' : ''}`
			}
		},

		/**
		 * @param isOpen
		 * @spec openspec/changes/retrofit-2026-05-26-mass-object-actions/tasks.md#task-3
		 */
		handleDialogClose(isOpen) {
			if (!isOpen) {
				this.closeDialog()
			}
		},
	},
}
</script>

<style scoped>
.delete-step {
	padding: 0;
}

.step-title {
	margin-top: 0 !important;
	margin-bottom: 16px;
	color: var(--color-main-text);
}

.deleted-link {
	color: var(--color-primary);
	text-decoration: underline;
	cursor: pointer;
}

.deleted-link:hover {
	color: var(--color-primary-hover);
}
</style>
