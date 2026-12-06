<!--
  - SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
/** * DeleteListingDialog.vue * Dialog for deleting listings * @category Components *
@package opencatalogi * @author Ruben Linde * @copyright 2024 * @license EUPL-1.2 *
@version 1.0.0 * @link https://github.com/opencatalogi/opencatalogi */

<script setup>
import { computed, ref } from 'vue'
import { navigationStore, objectStore } from '../../store/store.js'
</script>

<template>
	<CnDialog
		v-if="navigationStore.dialog === 'deleteListing'"
		ref="dialogRef"
		class="deleteListingDialog"
		labelId="deleteListingDialog"
		@close="closeDialog">
		<div class="dialog__content">
			<h2>{{ t('opencatalogi', 'Delete Listing') }}</h2>
			<div v-if="success !== null || error">
				<NcNoteCard v-if="success" type="success">
					<p>{{ t('opencatalogi', 'Listing successfully deleted') }}</p>
				</NcNoteCard>
				<NcNoteCard v-if="!success" type="error">
					<p>
						{{
							t(
								'opencatalogi',
								'Something went wrong while deleting the listing',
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
							'Do you want to delete the listing {name}?',
							{ name: listing.title },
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
					variant="error"
					@click="handleDelete">
					<template #icon>
						<span>
							<NcLoadingIcon v-if="loading" :size="20" />
							<Delete v-if="!loading" :size="20" />
						</span>
					</template>
					{{ t('opencatalogi', 'Delete') }}
				</NcButton>
			</span>
		</div>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
// icons
import Delete from 'vue-material-design-icons/Delete.vue'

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
 * Get the active listing from the store
 *
 * @return {object | null}
 */
const listing = computed(() => objectStore.getActiveObject('listing'))

/**
 * Handle delete action
 *
 * @return {Promise<void>}
 */
async function handleDelete() {
	loading.value = true
	try {
		await objectStore.deleteObject('listing', listing.value.id)
		success.value = true
	} catch (error) {
		console.error('Error deleting listing:', error)
		success.value = false
		error.value = error.message
	} finally {
		loading.value = false
	}
}

/**
 * DeleteListingDialog — remove a listing via objectStore.deleteObject('listing', id).
 *
 * @spec openspec/specs/dashboard/spec.md
 */
export default {
	name: 'DeleteListingDialog',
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

	methods: {
		/** @spec openspec/changes/retrofit-2026-05-26-generic-dialogs/tasks.md#task-2 */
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
