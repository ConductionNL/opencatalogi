<!--
  - SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<script setup>
import { navigationStore, objectStore } from '../../store/store.js'
</script>

<template>
	<CnDialog
		v-if="navigationStore.modal === 'addPublicationTheme'"
		ref="modalRef"
		:name="t('opencatalogi', 'Add publication theme')"
		size="normal"
		@closing="closeModal">
		<div class="modal__content">
			<NcNoteCard v-if="successState" type="success">
				<p>{{ t('opencatalogi', 'Theme successfully saved') }}</p>
			</NcNoteCard>
			<NcNoteCard v-if="errorState" type="error">
				<p>{{ errorState }}</p>
			</NcNoteCard>

			<div v-if="successState === null" class="selectWrapper">
				<NcSelect
					v-model="selectedTheme"
					:items="themeOptions"
					label="Choose a theme"
					:inputLabel="t('opencatalogi', 'Theme')"
					:disabled="isSaving || !themeOptions.length" />
			</div>

			<NcButton
				v-if="successState === null"
				variant="primary"
				:disabled="!selectedTheme || isSaving"
				class="singleModalAction"
				@click="saveTheme">
				<template #icon>
					<NcLoadingIcon v-if="isSaving" :size="20" />
					<ContentSaveOutline v-else :size="20" />
				</template>
				{{ t('opencatalogi', 'Save') }}
			</NcButton>
		</div>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import {
	NcButton,
	NcLoadingIcon,
	NcNoteCard,
	NcSelect,
} from '@nextcloud/vue'
import ContentSaveOutline from 'vue-material-design-icons/ContentSaveOutline.vue'

/**
 * AddPublicationThemeModal — attach a theme to a publication via updateObject.
 *
 * @spec openspec/specs/content-management/spec.md
 */
export default {
	name: 'AddPublicationThemeModal',
	components: {
		CnDialog,
		NcSelect,
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
		ContentSaveOutline,
	},

	data() {
		return {
			selectedTheme: null,
			isSaving: false,
			successState: null,
			errorState: null,
		}
	},

	computed: {
		/** @spec openspec/changes/retrofit-2026-05-26-theme-glossary/tasks.md#task-1 */
		themes() {
			return objectStore.getCollection('theme').results || []
		},

		/** @spec openspec/changes/retrofit-2026-05-26-theme-glossary/tasks.md#task-1 */
		themeOptions() {
			const publication = objectStore.getActiveObject('publication')
			return this.themes
				.filter((t) => !publication?.theme?.includes(t.id))
				.map((t) => ({
					value: t.id,
					label: t.title || `#${t.id}`,
				}))
		},
	},

	methods: {
		/** @spec openspec/changes/retrofit-2026-05-26-theme-glossary/tasks.md#task-1 */
		closeModal() {
			navigationStore.setModal(false)
			this.successState = null
			this.errorState = null
			this.selectedTheme = null
		},

		/** @spec openspec/changes/retrofit-2026-05-26-theme-glossary/tasks.md#task-1 */
		async saveTheme() {
			if (!this.selectedTheme) return
			this.isSaving = true
			const publication = objectStore.getActiveObject('publication')
			if (!publication) {
				this.errorState = 'No publication selected'
				this.isSaving = false
				return
			}
			try {
				await this.storePublicationTheme(publication)
				this.successState = true
				this.errorState = null
				setTimeout(this.closeModal, 1500)
			} catch (e) {
				this.errorState = e.message
				this.successState = false
			} finally {
				this.isSaving = false
			}
		},

		/**
		 * Save the selected theme on the publication and refresh the themes.
		 *
		 * @param {object} publication - The publication
		 * @return {Promise<void>}
		 */
		async storePublicationTheme(publication) {
			const updatedPublication = {
				...publication,
				theme: this.selectedTheme,
			}
			await objectStore.updateObject(
				'publication',
				publication.id,
				updatedPublication,
			)
			await objectStore.fetchCollection('theme')
		},
	},
}
</script>

<style>
.selectWrapper {
	display: flex;
	justify-content: center;
}
</style>
