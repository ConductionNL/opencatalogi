<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<CnDialog
		:name="t('opencatalogi', 'Run of {when}', { when: started })"
		data-testid="harvest-feed-detail-run-dialog"
		@closing="$emit('close')">
		<p>{{ t('opencatalogi', 'Status: {status}', { status: run.status }) }}</p>
		<p v-if="run.errorList.length === 0">
			{{ t('opencatalogi', 'This run reported no errors.') }}
		</p>
		<ul v-else data-testid="harvest-feed-detail-run-errors">
			<li v-for="(entry, index) in run.errorList" :key="index">
				<strong>{{ entry.externalId }}</strong
				>: {{ entry.message }}
			</li>
		</ul>
	</CnDialog>
</template>

<script>
import { CnDialog } from '@conduction/nextcloud-vue'

/**
 * The errors one harvest run reported: each refused dataset by its id with
 * OpenRegister's reason, at most 100 as the run summary carries them.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
 */
export default {
	name: 'HarvestRunErrorsDialog',
	components: { CnDialog },

	props: {
		/** The run row, as `runRow()` reads it. */
		run: { type: Object, required: true },
	},

	emits: ['close'],

	computed: {
		/** @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2 */
		started() {
			return this.run.started
				? new Date(this.run.started).toLocaleString()
				: ''
		},
	},
}
</script>
