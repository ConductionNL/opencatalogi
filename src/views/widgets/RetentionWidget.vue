<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<script setup>
import { translate as t } from '@nextcloud/l10n'
</script>

<template>
	<div class="retentionWidget">
		<div v-if="loading" class="retentionWidget__loading">
			<NcLoadingIcon :size="32" />
		</div>
		<NcEmptyContent
			v-else-if="entries.length === 0"
			:title="t('opencatalogi', 'Nothing requires retention review')">
			<template #icon>
				<ClockOutlineIcon />
			</template>
		</NcEmptyContent>
		<div v-else class="retentionWidget__stats">
			<CnStatsBlock
				v-for="entry in entries"
				:key="entry.id"
				:title="entry.label"
				:count="entry.count"
				countLabel=""
				horizontal
				clickable
				@click="onEntryClick(entry.id)" />
		</div>
	</div>
</template>

<script>
// Components
import { CnStatsBlock } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { NcEmptyContent, NcLoadingIcon } from '@nextcloud/vue'
// Icons
import ClockOutlineIcon from 'vue-material-design-icons/ClockOutline.vue'

/**
 * The queue's address query for each row: the same narrowing the queue page's
 * quick filters apply, spelled as filters so the page opens on that row.
 */
const QUEUE_QUERY = {
	expiring: { 'retentionExpiresAt[gt]': '@now', 'retentionExpiresAt[lte]': '@today+30d' },
	review: { retentionAction: 'review', 'retentionExpiresAt[lte]': '@now' },
	archived: { status: 'archived' },
}

/** The widget rows in order: row id and the summary count it shows. */
const RETENTION_ROWS = [
	['expiring', 'expiringSoon'],
	['review', 'reviewRequired'],
	['archived', 'archived'],
]

/**
 * RetentionWidget — dashboard widget showing retention review-queue counts.
 *
 * Reads the authenticated retention queue summary and surfaces the
 * expiring-soon / review-required / archived counts as CnStatsBlock KPI
 * entries (ADR-049 stats-block pattern — this widget is a registered
 * Nextcloud dashboard component, not a manifest-v2 `widgets[]` declaration,
 * so the blocks are composed directly). Each entry opens the retention
 * review queue narrowed to that entry.
 *
 * @spec openspec/specs/publication-retention-lifecycle/spec.md#requirement-retention-review-queue-and-dashboard-widget-ret-007
 */
export default {
	name: 'RetentionWidget',
	components: {
		CnStatsBlock,
		NcEmptyContent,
		NcLoadingIcon,
		ClockOutlineIcon,
	},

	props: {
		title: {
			type: String,
			default: '',
		},
	},

	data() {
		return {
			loading: false,
			summary: { expiringSoon: 0, reviewRequired: 0, archived: 0 },
		}
	},

	computed: {
		/** @spec openspec/specs/publication-retention-lifecycle/spec.md#requirement-retention-review-queue-and-dashboard-widget-ret-007 */
		entries() {
			const labels = {
				expiring: t('opencatalogi', 'Expiring soon'),
				review: t('opencatalogi', 'Retention review required'),
				archived: t('opencatalogi', 'Archived'),
			}
			return RETENTION_ROWS.map(([id, key]) => ({
				id,
				label: labels[id],
				count: this.summary[key],
			})).filter((row) => row.count > 0)
		},
	},

	mounted() {
		this.fetchData()
	},

	methods: {
		/**
		 * Open the retention review queue on the clicked row's narrowing.
		 *
		 * @param {string} rowId The clicked row: expiring, review or archived.
		 * @return {void}
		 *
		 * @spec openspec/specs/publication-retention-lifecycle/spec.md#requirement-retention-review-queue-and-dashboard-widget-ret-007
		 */
		onEntryClick(rowId) {
			const query = new URLSearchParams(QUEUE_QUERY[rowId] || {}).toString()
			const base = generateUrl('/apps/opencatalogi/retention')
			window.open(query ? `${base}?${query}` : base, '_self')
		},

		/**
		 * Fetch the retention queue summary.
		 *
		 * @return {Promise<void>}
		 *
		 * @spec openspec/specs/publication-retention-lifecycle/spec.md#requirement-retention-review-queue-and-dashboard-widget-ret-007
		 */
		async fetchData() {
			this.loading = true
			try {
				const response = await axios.get(
					generateUrl('/apps/opencatalogi/api/retention/queue'),
				)
				this.summary = { ...this.summary, ...response.data }
			} catch (error) {
				console.error('Failed to load retention queue summary', error)
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style scoped>
.retentionWidget__loading {
	display: flex;
	justify-content: center;
	padding: 1rem 0;
}

.retentionWidget__stats {
	display: flex;
	flex-direction: column;
	gap: 0.5rem;
}
</style>
