<!--
  - SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<script setup>
import { catalogStore, navigationStore, objectStore } from '../../store/store.js'
</script>

<template>
	<CnDialog
		:name="t('opencatalogi', 'Delete attachment')"
		@closing="navigationStore.setDialog(false)">
		<p v-if="!succes">
			{{
				t(
					'opencatalogi',
					'Do you want to delete {name}? This action cannot be undone.',
					{
						name: objectStore.getActiveObject('publicationAttachment')
							?.title,
					},
				)
			}}
		</p>
		<NcNoteCard v-if="succes" type="success">
			<p>{{ t('opencatalogi', 'Attachment successfully deleted') }}</p>
		</NcNoteCard>
		<NcNoteCard v-if="error" type="error">
			<p>{{ error }}</p>
		</NcNoteCard>
		<template #actions>
			<NcButton
				:disabled="loading"
				icon=""
				@click="navigationStore.setDialog(false)">
				<template #icon>
					<Cancel :size="20" />
				</template>
				{{
					succes ? t('opencatalogi', 'Close') : t('opencatalogi', 'Cancel')
				}}
			</NcButton>
			<NcButton
				v-if="!succes"
				:disabled="loading"
				icon="Delete"
				variant="error"
				@click="DeleteAttachment()">
				<template #icon>
					<NcLoadingIcon v-if="loading" :size="20" />
					<Delete v-if="!loading" :size="20" />
				</template>
				{{ t('opencatalogi', 'Delete') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog, dispatchObjectsChanged } from '@conduction/nextcloud-vue'
import { getRequestToken } from '@nextcloud/auth'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import Cancel from 'vue-material-design-icons/Cancel.vue'
import Delete from 'vue-material-design-icons/Delete.vue'

/**
 * DeleteAttachmentDialog — delete an attachment via the OpenRegister files endpoint.
 *
 * @spec openspec/specs/file-management/spec.md
 */
export default {
	name: 'DeleteAttachmentDialog',
	components: {
		CnDialog,
		NcButton,
		NcNoteCard,
		NcLoadingIcon,
		// Icons
		Cancel,
		Delete,
	},

	data() {
		return {
			loading: false,
			succes: false,
			error: false,
		}
	},

	methods: {
		/** @spec openspec/changes/retrofit-2026-05-26-generic-dialogs/tasks.md#task-2 */
		DeleteAttachment() {
			this.loading = true

			const publication = objectStore.getActiveObject('publication')
			const { register, schema } = publication['@self']
			fetch(
				generateUrl(
					'/apps/openregister/api/objects/{register}/{schema}/{objectId}/files/{fileId}',
					{
						register,
						schema,
						objectId: publication.id,
						fileId: objectStore.getActiveObject('publicationAttachment')
							.id,
					},
				),
				{
					method: 'DELETE',
					headers: { requesttoken: getRequestToken() },
				},
			)
				.then((response) => {
					this.loading = false
					this.succes = response.status === 200
					if (this.succes) {
						dispatchObjectsChanged({
							register,
							schema,
							id: publication.id,
						})
					}

					catalogStore.getPublicationAttachments(
						objectStore.getActiveObject('publication').id,
						{ page: objectStore.currentPage, limit: objectStore.limit },
					)

					setTimeout(() => {
						navigationStore.setDialog(false)
					}, 2000)
				})
				.finally(() => {
					this.loading = false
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
</style>
