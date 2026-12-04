<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<div class="harvest-feeds" data-testid="harvest-feeds">
		<NcNoteCard v-if="error" type="error" data-testid="harvest-feeds-error">
			{{ error }}
		</NcNoteCard>

		<NcLoadingIcon v-if="loading && !loaded" :size="32" />

		<template v-else>
			<p
				v-if="feeds.length === 0"
				class="harvest-feeds__empty"
				data-testid="harvest-feeds-empty">
				{{
					t(
						'opencatalogi',
						'No harvest feeds yet. Add one to read a DCAT catalogue into a catalogue of this app.',
					)
				}}
			</p>

			<ul v-else class="harvest-feeds__list">
				<li
					v-for="feed in feeds"
					:key="feed.id"
					class="harvest-feeds__card"
					:data-testid="'harvest-feed-' + feed.id">
					<h3 class="harvest-feeds__name">
						<a
							:href="feedPageUrl(feed)"
							:data-testid="'harvest-feed-page-' + feed.id"
							>{{
								feed.title || t('opencatalogi', 'Untitled feed')
							}}</a
						>
					</h3>
					<p class="harvest-feeds__source">
						{{
							t('opencatalogi', 'Source: {source}', {
								source: sourceOf(feed),
							})
						}}
					</p>
					<p
						class="harvest-feeds__last-run"
						:data-testid="'harvest-feed-last-run-' + feed.id">
						{{ lastRunOf(feed) }}
					</p>
					<NcNoteCard
						v-if="refusals[feed.id]"
						type="warning"
						:data-testid="'harvest-feed-refusal-' + feed.id">
						{{ refusals[feed.id] }}
					</NcNoteCard>
					<div class="harvest-feeds__actions">
						<NcButton
							variant="primary"
							:disabled="Boolean(busy[feed.id])"
							:data-testid="'harvest-feed-run-' + feed.id"
							@click="runNow(feed)">
							{{ t('opencatalogi', 'Run now') }}
						</NcButton>
						<NcButton
							variant="secondary"
							:disabled="Boolean(busy[feed.id])"
							:data-testid="'harvest-feed-switch-' + feed.id"
							@click="toggle(feed)">
							{{
								feed.syncEnabled === false
									? t('opencatalogi', 'Switch on')
									: t('opencatalogi', 'Switch off')
							}}
						</NcButton>
						<NcButton
							variant="tertiary"
							:disabled="Boolean(busy[feed.id])"
							:data-testid="'harvest-feed-edit-' + feed.id"
							@click="edit(feed)">
							{{ t('opencatalogi', 'Edit') }}
						</NcButton>
						<a
							:href="sourcesUrl"
							:data-testid="'harvest-feed-open-' + feed.id">
							{{
								t('opencatalogi', 'Open the source in OpenRegister')
							}}
						</a>
					</div>
				</li>
			</ul>

			<NcButton
				variant="secondary"
				data-testid="harvest-feeds-new"
				@click="create">
				{{ t('opencatalogi', 'New') }}
			</NcButton>
		</template>

		<HarvestFeedModal
			v-if="modalOpen"
			:feed="editing"
			@close="modalOpen = false"
			@saved="saved" />
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { NcButton, NcLoadingIcon, NcNoteCard } from '@nextcloud/vue'
import HarvestFeedModal from '../../modals/HarvestFeedModal.vue'
import { feedLastRunLabel, runRefusal } from '../../services/harvestFeedLabels.js'

const FEEDS = '/apps/opencatalogi/api/harvest/feeds'

/**
 * The Harvest feeds section of the admin settings: one card per feed with
 * its source, its last run, and the Run now, Switch off/on and open-in-
 * OpenRegister actions, plus New. A run is started by OpenRegister's sync
 * route; this app never runs a harvest itself.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
 */
export default {
	name: 'HarvestFeeds',
	components: {
		NcButton,
		NcLoadingIcon,
		NcNoteCard,
		HarvestFeedModal,
	},

	data() {
		return {
			feeds: [],
			statuses: {},
			refusals: {},
			busy: {},
			loading: false,
			loaded: false,
			error: '',
			modalOpen: false,
			editing: null,
		}
	},

	computed: {
		/** @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1 */
		sourcesUrl() {
			return generateUrl('/apps/openregister/sources')
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		/**
		 * Read the feeds, then each feed's status for its latest run.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
		 */
		async load() {
			this.loading = true
			try {
				const { data } = await axios.get(generateUrl(FEEDS))
				this.feeds = Array.isArray(data?.results) ? data.results : []
				this.error = ''
			} catch (e) {
				this.feeds = []
				this.error =
					e?.response?.data?.error
					?? this.t(
						'opencatalogi',
						'The harvest feeds could not be loaded.',
					)
			} finally {
				this.loading = false
				this.loaded = true
			}
			await Promise.all(this.feeds.map((feed) => this.loadStatus(feed)))
		},

		/**
		 * Read one feed's status. A failed read leaves the card on the
		 * source's own last-sync fields.
		 *
		 * @param {object} feed The feed.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
		 */
		async loadStatus(feed) {
			try {
				const { data } = await axios.get(
					generateUrl(FEEDS + '/{id}/status', { id: feed.id }),
				)
				this.statuses = { ...this.statuses, [feed.id]: data }
			} catch {
				// The card falls back to lastSyncDate and lastSyncStatus.
			}
		},

		/**
		 * The feed's own page in the app.
		 *
		 * @param {object} feed The feed.
		 * @return {string} The address.
		 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-2.2
		 */
		feedPageUrl(feed) {
			return generateUrl('/apps/opencatalogi/settings/harvest/{id}', {
				id: feed.id,
			})
		},

		/**
		 * The feed's source address or integriq slug.
		 *
		 * @param {object} feed The feed.
		 * @return {string} The source.
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
		 */
		sourceOf(feed) {
			return (
				feed?.config?.sourceUrl
				|| feed?.config?.sourceSlug
				|| this.t('opencatalogi', 'none')
			)
		},

		/**
		 * The Last run line of a card.
		 *
		 * @param {object} feed The feed.
		 * @return {string} The line.
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
		 */
		lastRunOf(feed) {
			return feedLastRunLabel(feed, this.statuses[feed.id]?.latestRun ?? null)
		},

		/**
		 * Start a run through OpenRegister's sync route, and show a refusal,
		 * such as `already-running`, on the card.
		 *
		 * @param {object} feed The feed.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
		 */
		async runNow(feed) {
			this.busy = { ...this.busy, [feed.id]: true }
			let refusal = ''
			try {
				await axios.post(
					generateUrl('/apps/openregister/api/sources/{id}/sync', {
						id: feed.id,
					}),
				)
			} catch (e) {
				refusal = runRefusal(e?.response?.data)
			} finally {
				this.busy = { ...this.busy, [feed.id]: false }
			}
			this.refusals = { ...this.refusals, [feed.id]: refusal }
			await this.loadStatus(feed)
		},

		/**
		 * Switch a feed off, or on again: `syncEnabled` on the source.
		 *
		 * @param {object} feed The feed.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
		 */
		async toggle(feed) {
			this.busy = { ...this.busy, [feed.id]: true }
			let refusal = ''
			try {
				await axios.put(generateUrl(FEEDS + '/{id}', { id: feed.id }), {
					syncEnabled: feed.syncEnabled === false,
				})
			} catch (e) {
				refusal =
					e?.response?.data?.error
					?? this.t('opencatalogi', 'That did not work. Try again.')
			} finally {
				this.busy = { ...this.busy, [feed.id]: false }
			}
			await this.load()
			this.refusals = { ...this.refusals, [feed.id]: refusal }
		},

		/**
		 * Open the feed modal for a new feed.
		 *
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
		 */
		create() {
			this.editing = null
			this.modalOpen = true
		},

		/**
		 * Open the feed modal on an existing feed.
		 *
		 * @param {object} feed The feed.
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
		 */
		edit(feed) {
			this.editing = feed
			this.modalOpen = true
		},

		/**
		 * Close the modal and read the feeds again.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.1
		 */
		saved() {
			this.modalOpen = false
			return this.load()
		},
	},
}
</script>

<style scoped>
.harvest-feeds__empty {
	color: var(--color-text-maxcontrast);
	margin: 0 0 12px;
}

.harvest-feeds__list {
	list-style: none;
	padding: 0;
	margin: 0 0 12px;
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.harvest-feeds__card {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: 12px 16px;
}

.harvest-feeds__name {
	margin: 0 0 4px;
	font-size: 1.1em;
}

.harvest-feeds__source,
.harvest-feeds__last-run {
	margin: 0 0 8px;
	overflow-wrap: anywhere;
}

.harvest-feeds__actions {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}
</style>
