<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<div class="federation-broadcasts" data-testid="federation-broadcasts">
		<h3 class="federation-broadcasts__heading">
			{{ t('opencatalogi', 'Broadcasts') }}
		</h3>
		<p class="federation-broadcasts__hint">
			{{
				t(
					'opencatalogi',
					'The latest broadcast to each peer directory. OpenRegister delivers them and retries one that failed.',
				)
			}}
		</p>

		<NcLoadingIcon v-if="loading" :size="32" />
		<NcNoteCard
			v-else-if="error"
			type="error"
			data-testid="federation-broadcasts-error">
			{{ error }}
		</NcNoteCard>
		<NcNoteCard
			v-else-if="!delegated"
			type="info"
			data-testid="federation-broadcasts-direct">
			{{
				t(
					'opencatalogi',
					'This OpenRegister cannot deliver to a named peer, so broadcasts go out directly, once, without retries.',
				)
			}}
		</NcNoteCard>
		<p
			v-else-if="rows.length === 0"
			class="federation-broadcasts__hint"
			data-testid="federation-broadcasts-empty">
			{{ t('opencatalogi', 'No broadcast has been sent yet.') }}
		</p>
		<table v-else class="federation-broadcasts__table">
			<thead>
				<tr>
					<th scope="col">
						{{ t('opencatalogi', 'Peer directory') }}
					</th>
					<th scope="col">
						{{ t('opencatalogi', 'Status') }}
					</th>
					<th scope="col">
						{{ t('opencatalogi', 'Attempts') }}
					</th>
					<th scope="col">
						{{ t('opencatalogi', 'Last error') }}
					</th>
				</tr>
			</thead>
			<tbody>
				<tr
					v-for="row in rows"
					:key="row.url"
					:class="{
						'federation-broadcasts__row--dead-letter':
							row.status === 'dead-letter',
					}"
					:data-status="row.status"
					data-testid="federation-broadcast-row">
					<td class="federation-broadcasts__url">
						{{ row.url }}
					</td>
					<td class="federation-broadcasts__status">
						{{ statusLabel(row) }}
					</td>
					<td>{{ row.attempts }}</td>
					<td
						class="federation-broadcasts__error"
						data-testid="federation-broadcast-error">
						{{ row.lastError || '' }}
					</td>
				</tr>
			</tbody>
		</table>

		<div class="federation-broadcasts__actions">
			<NcButton
				variant="secondary"
				:disabled="loading"
				data-testid="federation-broadcasts-refresh"
				@click="load">
				{{ t('opencatalogi', 'Refresh') }}
			</NcButton>
		</div>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'

const URL = '/apps/opencatalogi/api/federation/broadcasts'

/**
 * A stored moment as a date and a time, to the minute.
 *
 * @param {?string} moment An ISO moment.
 * @return {string} The moment as "YYYY-MM-DD HH:MM", or "-" without one.
 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
 */
export function shortMoment(moment) {
	if (!moment) {
		return '-'
	}
	return String(moment).replace('T', ' ').slice(0, 16)
}

/**
 * Where the latest broadcast to each peer directory stands (FED-OR-002).
 *
 * Reads `GET /api/federation/broadcasts`, one line per peer from
 * OpenRegister's delivery log, dead letters first. A dead letter is set apart
 * and shows its last error; a delivered line shows when it was delivered.
 *
 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
 */
export default {
	name: 'FederationBroadcastsView',
	components: { NcButton, NcLoadingIcon, NcNoteCard },

	data() {
		return {
			loading: true,
			delegated: false,
			rows: [],
			error: '',
		}
	},

	mounted() {
		this.load()
	},

	methods: {
		/**
		 * The status of one line, with the moment that goes with it.
		 *
		 * @param {{status: string, at: ?string, nextRetryAt: ?string}} row A line of the delivery log.
		 * @return {string} The label.
		 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
		 */
		statusLabel(row) {
			if (row.status === 'dead-letter') {
				return this.t('opencatalogi', 'Dead letter: gave up on {moment}', {
					moment: shortMoment(row.at),
				})
			}
			if (row.status === 'retrying') {
				return this.t('opencatalogi', 'Retrying, next attempt on {moment}', {
					moment: shortMoment(row.nextRetryAt),
				})
			}
			return this.t('opencatalogi', 'Delivered on {moment}', {
				moment: shortMoment(row.at),
			})
		},

		/**
		 * Read the broadcast lines.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-12-05-opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002
		 */
		async load() {
			this.loading = true
			this.error = ''
			try {
				const { data } = await axios.get(generateUrl(URL))
				this.delegated = data?.delegated === true
				this.rows = Array.isArray(data?.results) ? data.results : []
			} catch {
				this.error = this.t(
					'opencatalogi',
					'The broadcast status could not be loaded.',
				)
			} finally {
				this.loading = false
			}
		},
	},
}
</script>

<style scoped>
.federation-broadcasts {
	display: flex;
	flex-direction: column;
	gap: 12px;
	margin-top: 24px;
}

.federation-broadcasts__heading {
	margin: 0;
}

.federation-broadcasts__hint {
	color: var(--color-text-maxcontrast);
	margin: 0;
}

.federation-broadcasts__table {
	width: 100%;
	border-collapse: collapse;
}

.federation-broadcasts__table th,
.federation-broadcasts__table td {
	padding: 6px 8px;
	text-align: start;
	border-bottom: 1px solid var(--color-border);
	vertical-align: top;
}

.federation-broadcasts__url {
	word-break: break-all;
}

.federation-broadcasts__row--dead-letter td:first-child {
	border-inline-start: 4px solid var(--color-error);
}

.federation-broadcasts__row--dead-letter .federation-broadcasts__status,
.federation-broadcasts__row--dead-letter .federation-broadcasts__error {
	color: var(--color-error-text, var(--color-error));
	font-weight: bold;
}

.federation-broadcasts__actions {
	display: flex;
	gap: 8px;
}
</style>
