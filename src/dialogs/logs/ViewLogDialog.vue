<!--
  - SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<script setup>
import { navigationStore, objectStore } from '../../store/store.js'
</script>

<template>
	<CnDialog
		v-if="navigationStore.dialog === 'viewLog'"
		:name="t('opencatalogi', 'View Log')"
		@closing="navigationStore.setDialog(false)">
		<div
			v-if="
				objectStore.getState('log').success !== null
				|| objectStore.getState('log').error
			">
			<NcNoteCard v-if="objectStore.getState('log').success" type="success">
				<p>{{ t('opencatalogi', 'Log successfully viewed') }}</p>
			</NcNoteCard>
			<NcNoteCard v-if="!objectStore.getState('log').success" type="error">
				<p>
					{{
						t(
							'opencatalogi',
							'Something went wrong while viewing the log',
						)
					}}
				</p>
			</NcNoteCard>
			<NcNoteCard v-if="objectStore.getState('log').error" type="error">
				<p>{{ objectStore.getState('log').error }}</p>
			</NcNoteCard>
		</div>
		<div v-if="objectStore.isLoading('log')" class="loading-status">
			<NcLoadingIcon :size="20" />
			<span>{{ t('opencatalogi', 'Log is being loaded...') }}</span>
		</div>
		<div
			v-if="
				objectStore.getState('log').success === null
				&& !objectStore.isLoading('log')
			"
			class="log-content">
			<pre>{{ objectStore.getActiveObject('log')?.content }}</pre>
		</div>
		<template #actions>
			<NcButton icon="" @click="navigationStore.setDialog(false)">
				<template #icon>
					<Cancel :size="20" />
				</template>
				{{ t('opencatalogi', 'Close') }}
			</NcButton>
		</template>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import Cancel from 'vue-material-design-icons/Cancel.vue'

/**
 * View Log Dialog Component
 *
 * @module Dialogs
 * @package
 * @author Ruben Linde
 * @copyright 2024
 * @license EUPL-1.2
 * @version 1.0.0
 * @see {@link https://github.com/opencatalogi/opencatalogi}
 * @spec openspec/specs/generic-object-modals/spec.md
 */
export default {
	name: 'ViewLogDialog',
	components: {
		CnDialog,
		NcButton,
		NcNoteCard,
		NcLoadingIcon,
		// Icons
		Cancel,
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

.log-content {
	text-align: start;
	margin: 1rem 0;
	padding: 1rem;
	background-color: var(--color-background-dark);
	border-radius: var(--border-radius);
	max-height: 60vh;
	overflow: auto;
}

.log-content pre {
	margin: 0;
	white-space: pre-wrap;
	overflow-wrap: break-word;
}
</style>
