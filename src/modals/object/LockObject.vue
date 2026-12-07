<!--
  - SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<script setup>
import { navigationStore, objectStore } from '../../store/store.js'
</script>

<template>
	<CnDialog
		v-if="navigationStore.modal === 'lockObject'"
		:name="
			t('opencatalogi', 'Lock {name}', {
				name:
					objectDisplayName(objectStore.objectItem)
					|| t('opencatalogi', 'Publication'),
			})
		"
		size="normal"
		@closing="closeModal">
		<p v-if="success === null">
			{{
				t(
					'opencatalogi',
					"Do you want to lock {name}? Locking an object prevents other users from modifying it until it is unlocked. You can specify an optional process name to indicate why it's locked and a duration after which it will automatically unlock. Only the user who locked the object or an administrator can unlock it before the duration expires.",
					{
						name: objectDisplayName(objectStore.objectItem),
					},
				)
			}}
		</p>
		<NcNoteCard v-if="success" type="success">
			<p>{{ t('opencatalogi', 'Object successfully locked') }}</p>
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
			<NcButton
				:disabled="loading || success"
				variant="primary"
				@click="lockObject()">
				<template #icon>
					<NcLoadingIcon v-if="loading" :size="20" />
					<LockOutline v-else :size="20" />
				</template>
				{{ t('opencatalogi', 'Lock') }}
			</NcButton>
		</template>

		<div v-if="!success" class="formContainer">
			<NcTextField
				v-model="process"
				:label="t('opencatalogi', 'Process Name (optional)')"
				:disabled="loading" />
			<NcTextField
				v-model="duration"
				type="number"
				:label="t('opencatalogi', 'Duration in seconds (optional)')"
				:disabled="loading" />
		</div>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import {
	NcButton,
	NcLoadingIcon,
	NcNoteCard,
	NcTextField,
} from '@nextcloud/vue'
import Cancel from 'vue-material-design-icons/Cancel.vue'
import LockOutline from 'vue-material-design-icons/LockOutline.vue'
import { objectDisplayName } from '../../services/objectDisplayName.js'

/**
 * @spec openspec/specs/generic-object-modals/spec.md
 */
export default {
	name: 'LockObject',
	components: {
		CnDialog,
		NcTextField,
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
		LockOutline,
		Cancel,
	},

	data() {
		return {
			process: '',
			duration: 3600,
			success: null,
			loading: false,
			error: null,
			closeModalTimeout: null,
		}
	},

	methods: {
		objectDisplayName,
		/** @spec openspec/specs/generic-object-modals/spec.md */
		closeModal() {
			navigationStore.setModal(false)
			clearTimeout(this.closeModalTimeout)
			this.success = null
			this.loading = false
			this.error = null
			this.process = ''
			this.duration = 3600
		},

		/**
		 * Lock the object, with the process and duration when they are set.
		 *
		 * @return {Promise<void>}
		 */
		async requestLock() {
			await objectStore.lockObject(
				objectStore.objectItem.id,
				this.process || undefined,
				this.duration || undefined,
			)
		},

		/** @spec openspec/specs/generic-object-modals/spec.md */
		async lockObject() {
			this.loading = true

			try {
				await this.requestLock()
				this.success = true
				this.error = null
				this.closeModalTimeout = setTimeout(this.closeModal, 2000)
			} catch (error) {
				this.error = error.message || 'Failed to lock object'
			} finally {
				this.loading = false
			}
		},
	},
}
</script>
