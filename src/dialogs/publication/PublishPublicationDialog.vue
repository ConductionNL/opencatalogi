<!--
  - SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<CnDialog
		v-if="navigationStore.dialog === 'publishPublication'"
		class="publishPublicationDialog"
		labelId="publishPublicationDialog"
		@close="closeDialog">
		<div class="dialog__content">
			<h2>
				{{
					isPublished
						? t('opencatalogi', 'Depublish publication')
						: t('opencatalogi', 'Publish publication')
				}}: {{ publication.title }}
			</h2>
			<div v-if="success !== null || error">
				<NcNoteCard
					v-if="success"
					type="success"
					data-testid="publish-success">
					<p>
						{{
							wasPublished
								? t(
										'opencatalogi',
										'Publication successfully depublished',
									)
								: t(
										'opencatalogi',
										'Publication successfully published',
									)
						}}
					</p>
				</NcNoteCard>
				<NcNoteCard
					v-if="success === false"
					type="error"
					data-testid="publish-error">
					<p>
						{{
							t(
								'opencatalogi',
								'Something went wrong while publishing the publication',
							)
						}}
					</p>
				</NcNoteCard>
				<NcNoteCard
					v-if="error"
					type="error"
					data-testid="publish-error-message">
					<p>{{ error }}</p>
				</NcNoteCard>
			</div>
			<div v-if="success === null" class="form-group">
				<p>
					{{
						isPublished
							? t(
									'opencatalogi',
									'Do you want to depublish the publication {name}?',
									{ name: publication.title },
								)
							: t(
									'opencatalogi',
									'Do you want to publish the publication {name}?',
									{ name: publication.title },
								)
					}}
				</p>
			</div>

			<span class="buttonContainer">
				<NcButton @click="closeDialog">
					{{
						success !== null
							? t('opencatalogi', 'Close')
							: t('opencatalogi', 'Cancel')
					}}
				</NcButton>
				<NcButton
					v-if="success === null"
					:disabled="loading"
					variant="primary"
					data-testid="publish-confirm"
					@click="confirm">
					<template #icon>
						<span>
							<NcLoadingIcon v-if="loading" :size="20" />
							<Publish v-if="!loading" :size="20" />
						</span>
					</template>
					{{
						isPublished
							? t('opencatalogi', 'Depublish')
							: t('opencatalogi', 'Publish')
					}}
				</NcButton>
			</span>
		</div>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { getRequestToken } from '@nextcloud/auth'
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import Publish from 'vue-material-design-icons/Publish.vue'
import { catalogStore, navigationStore, objectStore } from '../../store/store.js'

/**
 * The message a refused publish or depublish carries.
 *
 * @param {object} data The server's JSON answer.
 * @param {number} status The HTTP status.
 * @return {string} The message.
 * @spec openspec/specs/publications/spec.md
 */
function failureMessage(data, status) {
	return data.error || data.message || `HTTP ${status}`
}

/**
 * PublishPublicationDialog — confirmation dialog for publishing or
 * depublishing the active publication. Confirming POSTs to the same
 * OpenRegister `/publish` or `/depublish` route the publication list and the
 * detail page use, so there is one way to publish.
 *
 * @spec openspec/specs/publications/spec.md
 */
export default {
	name: 'PublishPublicationDialog',
	components: {
		CnDialog,
		NcButton,
		NcNoteCard,
		NcLoadingIcon,
		Publish,
	},

	/** @spec openspec/specs/publications/spec.md */
	setup() {
		return { navigationStore }
	},

	/** @spec openspec/specs/publications/spec.md */
	data() {
		return {
			loading: false,
			success: null,
			error: null,
			// The move the confirmation made, kept so the note still names it
			// after the refreshed publication has changed status.
			wasPublished: false,
		}
	},

	computed: {
		/** @spec openspec/specs/publications/spec.md */
		publication() {
			return objectStore.getActiveObject('publication') ?? {}
		},

		/** @spec openspec/specs/publications/spec.md */
		isPublished() {
			return this.publication.status === 'Published'
		},
	},

	methods: {
		/** @spec openspec/specs/publications/spec.md */
		closeDialog() {
			navigationStore.setDialog(false)
		},

		/**
		 * Publish the publication, or depublish it when it is published, and
		 * show the result in the dialog. A failed request shows its message and
		 * throws nothing.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/publications/spec.md
		 */
		async confirm() {
			const mode = this.isPublished ? 'depublish' : 'publish'
			this.loading = true
			this.error = null
			try {
				this.refresh(await this.send(mode))
				this.wasPublished = mode === 'depublish'
				this.success = true
			} catch (error) {
				this.success = false
				this.error = error.message
			} finally {
				this.loading = false
			}
		},

		/**
		 * POST the move to OpenRegister and answer its JSON; a refusal throws
		 * with the server's message.
		 *
		 * @param {string} mode `publish` or `depublish`.
		 * @return {Promise<object>} The publication the server answered.
		 * @spec openspec/specs/publications/spec.md
		 */
		async send(mode) {
			const self = this.publication['@self'] || {}
			const response = await fetch(
				`/index.php/apps/openregister/api/objects/${self.register}/${self.schema}/${this.publication.id}/${mode}`,
				{ method: 'POST', headers: { requesttoken: getRequestToken() } },
			)
			const data = await response.json().catch(() => ({}))
			if (!response.ok) {
				throw new Error(failureMessage(data, response.status))
			}
			return data
		},

		/**
		 * Make the answered publication the active one and fetch the list again.
		 *
		 * @param {object} data The publication the server answered.
		 * @return {void}
		 * @spec openspec/specs/publications/spec.md
		 */
		refresh(data) {
			const id = data.id || (data['@self'] || {}).id || this.publication.id
			objectStore.setActiveObject('publication', { ...data, id })
			catalogStore.fetchPublications()
		},
	},
}
</script>

<style scoped src="../dialogForm.css"></style>
