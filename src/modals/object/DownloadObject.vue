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
		v-if="navigationStore.modal === 'downloadObject'"
		:name="
			t('opencatalogi', 'Download {name}', {
				name:
					objectDisplayName(objectStore.objectItem)
					|| t('opencatalogi', 'Publication'),
			})
		"
		size="normal"
		@closing="closeModal">
		<NcNoteCard v-if="success" type="success">
			<p>{{ t('opencatalogi', 'Object successfully downloaded') }}</p>
		</NcNoteCard>
		<NcNoteCard v-if="error" type="error">
			<p>{{ error }}</p>
		</NcNoteCard>

		<template #actions>
			<NcButton @click="closeModal">
				<template #icon>
					<Cancel :size="20" />
				</template>
				{{
					success
						? t('opencatalogi', 'Close')
						: t('opencatalogi', 'Cancel')
				}}
			</NcButton>
		</template>

		<div v-if="!success" class="formContainer">
			<div class="json-editor">
				<label>{{ t('opencatalogi', 'Object (JSON)') }}</label>
				<div :class="`codeMirrorContainer ${getTheme()}`">
					<CodeMirror
						v-model="objectItem.object"
						:basic="true"
						placeholder='{ "key": "value" }'
						:dark="getTheme() === 'dark'"
						:linter="jsonParseLinter()"
						:lang="json()"
						:tabSize="2" />
				</div>
			</div>
		</div>
	</CnDialog>
</template>

<script>
import { json, jsonParseLinter } from '@codemirror/lang-json'
import { CnDialog } from '@conduction/nextcloud-vue'
import { NcButton, NcNoteCard } from '@nextcloud/vue'
import CodeMirror from 'vue-codemirror6'
import Cancel from 'vue-material-design-icons/Cancel.vue'
import { getTheme } from '../../services/getTheme.js'
import { objectDisplayName } from '../../services/objectDisplayName.js'

/**
 * @spec openspec/specs/generic-object-modals/spec.md
 */
export default {
	name: 'DownloadObject',
	components: {
		// components
		CnDialog,
		NcButton,
		NcNoteCard,
		CodeMirror,
		// icons
		Cancel,
	},

	data() {
		return {
			// store
			objectStore,
			navigationStore,
			// state
			success: null,
			loading: false,
			error: false,
			closeModalTimeout: null,
		}
	},

	/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-5 */
	mounted() {
		if (objectStore.objectItem?.id) {
			this.downloadObject()
		}
	},

	methods: {
		objectDisplayName,
		json,
		jsonParseLinter,
		getTheme,
		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-5 */
		closeModal() {
			navigationStore.setModal(false)
			clearTimeout(this.closeModalTimeout)
			this.success = null
			this.loading = false
			this.error = false
		},

		/**
		 * Show whether the download worked, and close two seconds after it did.
		 *
		 * @param {Response} response The download response.
		 * @return {void}
		 */
		showDownloadResult(response) {
			this.success = response.ok
			this.error = false
			if (response.ok) {
				this.closeModalTimeout = setTimeout(this.closeModal, 2000)
			}
		},

		/** @spec openspec/changes/retrofit-2026-05-26-object-modals/tasks.md#task-5 */
		async downloadObject() {
			this.loading = true

			try {
				const response = await objectStore.downloadObject(
					objectStore.objectItem,
				)
				this.showDownloadResult(response)
			} catch (error) {
				this.success = false
				this.error =
					error.message || 'An error occurred while downloading the object'
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style scoped>
.json-editor {
	position: relative;
	margin-bottom: 2.5rem;
}

.json-editor label {
	display: block;
	margin-bottom: 0.5rem;
	font-weight: bold;
}
</style>
