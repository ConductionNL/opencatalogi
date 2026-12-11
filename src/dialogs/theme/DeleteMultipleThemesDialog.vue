<script setup>
import { navigationStore, objectStore } from '../../store/store.js'
</script>

<!-- @dialog-shell exclude: still renders NcDialog/NcModal itself; moves to CnDialog after the release freeze (openspec dialogs-move-to-cndialog). -->
<template>
	<NcDialog
		v-if="navigationStore.dialog === 'deleteMultipleThemes'"
		:name="t('opencatalogi', 'Delete Themes')"
		:canClose="false">
		<div
			v-if="
				objectStore.getState('theme').success !== null
				|| objectStore.getState('theme').error
			">
			<NcNoteCard v-if="objectStore.getState('theme').success" type="success">
				<p>{{ t('opencatalogi', 'Themes successfully deleted') }}</p>
			</NcNoteCard>
			<NcNoteCard v-if="!objectStore.getState('theme').success" type="error">
				<p>
					{{
						t(
							'opencatalogi',
							'Something went wrong while deleting the themes',
						)
					}}
				</p>
			</NcNoteCard>
			<NcNoteCard v-if="objectStore.getState('theme').error" type="error">
				<p>{{ objectStore.getState('theme').error }}</p>
			</NcNoteCard>
		</div>
		<div v-if="objectStore.isLoading('theme')" class="loading-status">
			<NcLoadingIcon :size="20" />
			<span>{{ t('opencatalogi', 'Themes are being deleted...') }}</span>
		</div>
		<p
			v-if="
				objectStore.getState('theme').success === null
				&& !objectStore.isLoading('theme')
			">
			{{
				t(
					'opencatalogi',
					'Do you want to delete the selected themes? This action cannot be undone.',
				)
			}}
		</p>
		<template
			v-if="
				objectStore.getState('theme').success === null
				&& !objectStore.isLoading('theme')
			"
			#actions>
			<NcButton
				:disabled="objectStore.isLoading('theme')"
				icon=""
				@click="navigationStore.setDialog(false)">
				<template #icon>
					<Cancel :size="20" />
				</template>
				{{ t('opencatalogi', 'Cancel') }}
			</NcButton>
			<NcButton
				:disabled="objectStore.isLoading('theme')"
				icon="Delete"
				variant="error"
				@click="deleteThemes()">
				<template #icon>
					<Delete :size="20" />
				</template>
				{{ t('opencatalogi', 'Delete') }}
			</NcButton>
		</template>
		<template v-else #actions>
			<NcButton icon="" @click="navigationStore.setDialog(false)">
				<template #icon>
					<Cancel :size="20" />
				</template>
				{{ t('opencatalogi', 'Close') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script>
import { NcButton, NcDialog, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import Cancel from 'vue-material-design-icons/Cancel.vue'
import Delete from 'vue-material-design-icons/Delete.vue'

/**
 * Delete Multiple Themes Dialog Component
 *
 * @module Dialogs
 * @package
 * @author Ruben Linde
 * @copyright 2024
 * @license EUPL-1.2
 * @version 1.0.0
 * @see {@link https://github.com/opencatalogi/opencatalogi}
 */
/**
 * DeleteMultipleThemesDialog — bulk-delete selected themes via deleteObject.
 *
 * @spec openspec/specs/content-management/spec.md
 */
export default {
	name: 'DeleteMultipleThemesDialog',
	components: {
		NcDialog,
		NcButton,
		NcNoteCard,
		NcLoadingIcon,
		// Icons
		Cancel,
		Delete,
	},

	methods: {
		/**
		 * Delete the selected themes
		 *
		 * @return {void}
		 */
		/** @spec openspec/changes/retrofit-2026-05-26-generic-dialogs/tasks.md#task-2 */
		deleteThemes() {
			const selectedThemes = objectStore.getSelectedObjects('theme')
			if (!selectedThemes?.length) return

			Promise.all(
				selectedThemes.map((theme) =>
					objectStore.deleteObject('theme', theme.id),
				),
			).then(() => {
				// Wait for the user to read the feedback then close the dialog
				setTimeout(() => {
					objectStore.setState('theme', { success: null, error: null })
					navigationStore.setDialog(false)
				}, 2000)
			})
		},
	},
}
</script>

<style>
.zaakDetailsContainer {
	margin-block-start: var(--OC-margin-20);
	margin-inline-start: var(--OC-margin-20);
	margin-inline-end: var(--OC-margin-20);
}

.success {
	color: green;
}

.loading-status {
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 0.5rem;
	margin: 1rem 0;
	color: var(--color-text-lighter);
}
</style>
