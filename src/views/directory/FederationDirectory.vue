<script>
// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Data layer + admin surface for the Directory page. Replaces the
// manifest's earlier `component: "CnFederationStatus"` binding which
// mounted the presentational widget without a `:nodes` prop and stuck
// on the empty state. Modal-open flags use a `federation…` prefix to
// avoid colliding with the legacy AddDirectoryModal / EditListing keys.

import { CnPagination } from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcActionButton, NcActions, NcButton, NcDateTime } from '@nextcloud/vue'
import DeleteOutline from 'vue-material-design-icons/DeleteOutline.vue'
import DotsHorizontal from 'vue-material-design-icons/DotsHorizontal.vue'
import PencilOutline from 'vue-material-design-icons/PencilOutline.vue'
import Sync from 'vue-material-design-icons/Sync.vue'
import FederationAddDirectoryModal from '../../modals/directory/FederationAddDirectoryModal.vue'
import FederationDeleteListingModal from '../../modals/directory/FederationDeleteListingModal.vue'
import FederationEditListingModal from '../../modals/directory/FederationEditListingModal.vue'
import { useIsAdmin } from '../../composables/useIsAdmin.js'
import { listingSyncStatus } from '../../services/listingSyncStatus.js'
import { navigationStore } from '../../store/store.js'

/**
 * The status of a listing's last HTTP status code: up for 2xx, down for
 * 5xx, degraded otherwise.
 *
 * @param {number} statusCode - The status code
 * @return {string} The status
 */
function statusOfCode(statusCode) {
	if (statusCode >= 200 && statusCode < 300) return 'up'
	if (statusCode >= 500) return 'down'
	return 'degraded'
}

/** The label of each known integration level, translated when shown. */
const INTEGRATION_LEVEL_LABELS = {
	search: () => t('opencatalogi', 'Federated search'),
	sync: () => t('opencatalogi', 'Full sync'),
	none: () => t('opencatalogi', 'Disabled'),
}

/**
 * Fetch one page of peer listings.
 *
 * @param {{page: number, limit: number}} pageRef - The page and its size
 * @return {Promise<object>} The answer
 * @throws {Error} With the HTTP status when the answer is not ok
 */
async function fetchListingsPage({ page, limit }) {
	const base = generateUrl('/apps/opencatalogi/api/listings')
	const url = `${base}?_page=${page}&_limit=${limit}`
	const res = await fetch(url, {
		headers: { Accept: 'application/json' },
	})
	if (!res.ok) {
		throw new Error(`HTTP ${res.status}`)
	}
	return res.json()
}

export default {
	name: 'FederationDirectory',
	components: {
		NcButton,
		NcActions,
		NcActionButton,
		NcDateTime,
		CnPagination,
		PencilOutline,
		DeleteOutline,
		DotsHorizontal,
		Sync,
		FederationAddDirectoryModal,
		FederationEditListingModal,
		FederationDeleteListingModal,
	},

	/** @spec openspec/changes/archive/2026-11-24-federation-connection-last-success/specs/federation/spec.md#requirement-an-administrator-re-syncs-one-listing-from-its-row-req-fls-003 */
	setup() {
		// Sync now is admin-only (REQ-FLS-003); the endpoint is an
		// AuthorizedAdminSetting route, so non-admins must not see the action.
		const { isAdmin } = useIsAdmin()
		return { isAdmin }
	},

	data() {
		return {
			syncingId: null,
			listings: [],
			loading: false,
			error: null,
			editingListing: null,
			deletingListing: null,
			// Pagination state — mirrors FederationSearch shape so the same
			// `<CnPagination>` bindings work here without divergence.
			page: 1,
			pages: 1,
			total: 0,
			limit: 20,
		}
	},

	computed: {
		/**
		 * The active navigation-store modal key, watched so the directory list
		 * reloads once an add/edit/delete modal closes.
		 *
		 * @return {string|null} The active modal key.
		 * @spec openspec/specs/dashboard/spec.md#requirement-directory-management-ui-dir-012
		 */
		modalState() {
			return navigationStore.modal
		},

		/** @spec exclude review-driven UI hardening for WOO-511 federation directory affordances */
		summary() {
			const counts = { up: 0, degraded: 0, down: 0, unknown: 0 }
			for (const l of this.listings) {
				counts[this.statusFor(l)]++
			}
			return counts
		},
	},

	watch: {
		/**
		 * @param next
		 * @param prev
		 * @spec exclude review-driven UI hardening for WOO-511 federation directory affordances
		 */
		modalState(next, prev) {
			const dirModals = [
				'federationAddDirectory',
				'federationEditListing',
				'federationDeleteListing',
			]
			if (dirModals.includes(prev) && next !== prev) {
				if (prev === 'federationEditListing') this.editingListing = null
				if (prev === 'federationDeleteListing') this.deletingListing = null
				this.load()
			}
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		t,
		/** @spec exclude review-driven UI hardening for WOO-511 federation directory affordances */
		async load() {
			this.loading = true
			this.error = null
			try {
				const data = await fetchListingsPage({
					page: this.page,
					limit: this.limit,
				})
				this.applyListingsPage(data)
			} catch (e) {
				this.error = e.message || String(e)
				this.listings = []
			} finally {
				this.loading = false
			}
		},

		/**
		 * Take a listings page answer: its listings and its pagination. The
		 * API already returns page/pages/total/limit; keep them in sync so
		 * CnPagination reflects the server-side reality (and so a stale page
		 * number after a delete doesn't linger).
		 *
		 * @param {object} data - The answer
		 * @return {void}
		 */
		applyListingsPage(data) {
			this.listings = data.results || []
			this.page = data.page || 1
			this.pages = data.pages || 1
			this.total = data.total || 0
			this.limit = data.limit || 20
		},

		/**
		 * The sync status shown on a listing row: last success, last attempt
		 * when it differs, and the error of a failed last attempt.
		 *
		 * @param {object} listing The listing.
		 * @return {object} See listingSyncStatus().
		 * @spec openspec/changes/archive/2026-11-24-federation-connection-last-success/specs/federation/spec.md#requirement-the-directory-page-shows-when-each-connection-last-worked-req-fls-002
		 */
		syncStatusFor(listing) {
			return listingSyncStatus(listing)
		},

		/**
		 * Screen-reader status text beside the status dot: the status label
		 * plus the last successful sync (REQ-FLS-002).
		 *
		 * @param {object} listing The listing.
		 * @return {string} The status text.
		 * @spec openspec/changes/archive/2026-11-24-federation-connection-last-success/specs/federation/spec.md#requirement-the-directory-page-shows-when-each-connection-last-worked-req-fls-002
		 */
		statusTextFor(listing) {
			const status = this.syncStatusFor(listing)
			const label = this.statusLabelFor(listing)
			return label + ', ' + lastSyncPhrase(status)
		},

		/**
		 * Run the single-listing sync for one row and reload the list so the
		 * row shows the result (REQ-FLS-003). Administrators only.
		 *
		 * @param {object} listing The listing to synchronise.
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-24-federation-connection-last-success/specs/federation/spec.md#requirement-an-administrator-re-syncs-one-listing-from-its-row-req-fls-003
		 */
		async syncNow(listing) {
			if (!this.isAdmin || this.syncingId !== null) return
			this.syncingId = listing.id
			try {
				await requestListingSync(listing)
				showSuccess(
					t('opencatalogi', 'Synchronised {name}', {
						name: listingName(listing),
					}),
				)
			} catch {
				showError(
					t('opencatalogi', 'Could not synchronise {name}', {
						name: listingName(listing),
					}),
				)
			} finally {
				this.syncingId = null
				await this.load()
			}
		},

		/** @spec exclude presentation-only pagination */
		onPageChange(newPage) {
			this.page = newPage
			this.load()
		},

		/** @spec exclude presentation-only pagination */
		onPageSizeChange(newSize) {
			this.limit = newSize
			this.page = 1
			this.load()
		},

		/**
		 * @param listing
		 * @spec exclude review-driven UI hardening for WOO-511 federation directory affordances
		 */
		statusFor(listing) {
			if (listing.available === false) return 'down'
			if (typeof listing.statusCode === 'number') {
				return statusOfCode(listing.statusCode)
			}
			return 'unknown'
		},

		/**
		 * @param listing
		 * @spec exclude review-driven UI hardening for WOO-511 federation directory affordances
		 */
		statusLabelFor(listing) {
			const map = {
				up: t('opencatalogi', 'available'),
				degraded: t('opencatalogi', 'degraded'),
				down: t('opencatalogi', 'unreachable'),
				unknown: t('opencatalogi', 'unknown'),
			}
			return map[this.statusFor(listing)]
		},

		/**
		 * @param listing
		 * @spec exclude review-driven UI hardening for WOO-511 federation directory affordances
		 */
		messageFor(listing) {
			if (listing.available === false)
				return t('opencatalogi', 'Peer is unreachable')
			if (
				typeof listing.statusCode === 'number'
				&& (listing.statusCode < 200 || listing.statusCode >= 300)
			) {
				return t('opencatalogi', 'HTTP status:') + ' ' + listing.statusCode
			}
			return ''
		},

		/** @spec exclude review-driven UI hardening for WOO-511 federation directory affordances */
		openAdd() {
			navigationStore.setModal('federationAddDirectory')
		},

		/**
		 * @param listing
		 * @spec exclude review-driven UI hardening for WOO-511 federation directory affordances
		 */
		openEdit(listing) {
			this.editingListing = listing
			navigationStore.setModal('federationEditListing')
		},

		/**
		 * @param listing
		 * @spec exclude review-driven UI hardening for WOO-511 federation directory affordances
		 */
		openDelete(listing) {
			this.deletingListing = listing
			navigationStore.setModal('federationDeleteListing')
		},

		/**
		 * @param listing
		 * @spec exclude review-driven UI hardening for WOO-511 federation directory affordances
		 */
		integrationLevelFor(listing) {
			const raw = listing.integrationLevel
			if (raw === undefined || raw === null || raw === '')
				return t('opencatalogi', 'not set')
			return Object.hasOwn(INTEGRATION_LEVEL_LABELS, raw)
				? INTEGRATION_LEVEL_LABELS[raw]()
				: raw
		},
	},
}

/**
 * When a listing last synchronised: never, or the last successful sync in
 * the viewer's locale.
 *
 * @param {{neverSucceeded: boolean, lastSuccessAt?: string}} status The listing's sync status.
 * @return {string} The phrase.
 */
function lastSyncPhrase(status) {
	if (status.neverSucceeded) {
		return t('opencatalogi', 'never synchronised successfully')
	}
	return t('opencatalogi', 'last successful sync {time}', {
		time: new Date(status.lastSuccessAt).toLocaleString(),
	})
}

/**
 * Ask the server to synchronise one listing.
 *
 * @param {object} listing The listing.
 * @return {Promise<object>} The response.
 */
function requestListingSync(listing) {
	return axios.post(generateUrl('/apps/opencatalogi/api/listings/sync'), {
		id: listing.id,
	})
}

/**
 * The name a sync message uses for a listing: its title, else its directory.
 *
 * @param {object} listing The listing.
 * @return {string} The name.
 */
function listingName(listing) {
	return listing.title || listing.directory
}
</script>

<template>
	<div class="federation-directory">
		<header class="federation-directory__header">
			<h2 class="federation-directory__title">
				{{ t('opencatalogi', 'Directory') }}
			</h2>
			<NcButton variant="primary" @click="openAdd">
				{{ t('opencatalogi', 'Add directory') }}
			</NcButton>
		</header>

		<div
			class="federation-directory__summary"
			data-testid="federation-directory-summary">
			<span
				class="federation-directory__summary-item federation-directory__summary-item--up">
				<span
					aria-hidden="true"
					class="federation-directory__dot federation-directory__dot--up" />
				{{ summary.up }} {{ t('opencatalogi', 'available') }}
			</span>
			<span
				class="federation-directory__summary-item federation-directory__summary-item--degraded">
				<span
					aria-hidden="true"
					class="federation-directory__dot federation-directory__dot--degraded" />
				{{ summary.degraded }} {{ t('opencatalogi', 'degraded') }}
			</span>
			<span
				class="federation-directory__summary-item federation-directory__summary-item--down">
				<span
					aria-hidden="true"
					class="federation-directory__dot federation-directory__dot--down" />
				{{ summary.down }} {{ t('opencatalogi', 'unreachable') }}
			</span>
			<span
				v-if="summary.unknown > 0"
				class="federation-directory__summary-item federation-directory__summary-item--unknown">
				<span
					aria-hidden="true"
					class="federation-directory__dot federation-directory__dot--unknown" />
				{{ summary.unknown }} {{ t('opencatalogi', 'unknown') }}
			</span>
		</div>

		<p v-if="loading" class="federation-directory__hint">
			{{ t('opencatalogi', 'Loading federated peers…') }}
		</p>
		<p v-else-if="error" class="federation-directory__error">
			{{ t('opencatalogi', 'Failed to load directory:') }} {{ error }}
		</p>

		<p v-else-if="listings.length === 0" class="federation-directory__hint">
			{{
				t(
					'opencatalogi',
					"No federation peers registered. Use 'Add directory' to connect to a peer instance.",
				)
			}}
		</p>

		<ul v-else class="federation-directory__list">
			<li
				v-for="listing in listings"
				:key="listing.id"
				class="federation-directory__node"
				:class="'federation-directory__node--' + statusFor(listing)">
				<span
					aria-hidden="true"
					class="federation-directory__dot"
					:class="'federation-directory__dot--' + statusFor(listing)" />
				<span class="hidden-visually">{{ statusTextFor(listing) }}</span>
				<div class="federation-directory__node-info">
					<div class="federation-directory__node-name">
						{{
							listing.title
							|| listing.directory
							|| t('opencatalogi', 'Unnamed instance')
						}}
					</div>
					<div class="federation-directory__node-url">
						{{ listing.directory }}
					</div>
					<div
						v-if="messageFor(listing)"
						class="federation-directory__node-message">
						{{ messageFor(listing) }}
					</div>
				</div>
				<div
					class="federation-directory__node-sync"
					data-testid="federation-directory-sync">
					<span class="federation-directory__field-label">
						{{ t('opencatalogi', 'Last successful sync') }}
					</span>
					<span
						v-if="syncStatusFor(listing).neverSucceeded"
						class="federation-directory__field-value">
						{{ t('opencatalogi', 'Never synchronised successfully') }}
					</span>
					<NcDateTime
						v-else
						class="federation-directory__field-value"
						:timestamp="
							Date.parse(syncStatusFor(listing).lastSuccessAt)
						" />
					<template v-if="syncStatusFor(listing).lastAttemptAt">
						<span class="federation-directory__field-label">
							{{ t('opencatalogi', 'Last attempt') }}
						</span>
						<NcDateTime
							class="federation-directory__field-value"
							:timestamp="
								Date.parse(syncStatusFor(listing).lastAttemptAt)
							" />
					</template>
					<span
						v-if="syncStatusFor(listing).error"
						class="federation-directory__node-error">
						{{ t('opencatalogi', 'Error:') }}
						{{ syncStatusFor(listing).error }}
					</span>
				</div>
				<div class="federation-directory__node-integration">
					<span class="federation-directory__field-label">
						{{ t('opencatalogi', 'Integration level') }}
					</span>
					<span class="federation-directory__field-value">
						{{ integrationLevelFor(listing) }}
					</span>
				</div>
				<div class="federation-directory__node-actions">
					<NcActions
						:forceMenu="false"
						:menuName="t('opencatalogi', 'Actions')"
						:aria-label="
							t('opencatalogi', 'Actions for {name}', {
								name: listing.title || listing.directory,
							})
						">
						<template #icon>
							<DotsHorizontal :size="20" />
						</template>
						<NcActionButton
							v-if="isAdmin"
							:closeAfterClick="true"
							:disabled="syncingId !== null"
							@click="syncNow(listing)">
							<template #icon>
								<Sync :size="20" />
							</template>
							{{
								syncingId === listing.id
									? t('opencatalogi', 'Synchronising…')
									: t('opencatalogi', 'Sync now')
							}}
						</NcActionButton>
						<NcActionButton
							:closeAfterClick="true"
							@click="openEdit(listing)">
							<template #icon>
								<PencilOutline :size="20" />
							</template>
							{{ t('opencatalogi', 'Edit') }}
						</NcActionButton>
						<NcActionButton
							:closeAfterClick="true"
							@click="openDelete(listing)">
							<template #icon>
								<DeleteOutline :size="20" />
							</template>
							{{ t('opencatalogi', 'Remove') }}
						</NcActionButton>
					</NcActions>
				</div>
			</li>
		</ul>

		<!-- Always render — CnPagination hides itself when a single page fits.
		     Mirrors the FederationSearch pattern for cross-page consistency. -->
		<CnPagination
			v-if="!loading && !error"
			:currentPage="page"
			:totalPages="pages"
			:totalItems="total"
			:currentPageSize="limit"
			@page-changed="onPageChange"
			@page-size-changed="onPageSizeChange" />

		<FederationAddDirectoryModal />
		<FederationEditListingModal :listing="editingListing" />
		<FederationDeleteListingModal :listing="deletingListing" />
	</div>
</template>

<style scoped>
.federation-directory {
	padding: 20px;
}

.federation-directory__header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	margin-bottom: 16px;
	/*
	 * 56px clears NcAppNavigationToggle — per-header pattern documented at
	 * nextcloud-vue/src/components/CnPageRenderer/CnPageRenderer.vue:993.
	 * This is a deliberately scoped copy of .viewHeaderTitleIndented for the
	 * manifest-v2 directory shell; same 8-char CSS delta, same regression
	 * envelope.
	 *
	 * (Reworded 2026-08-11: the previous phrasing put the words "@visual" and
	 * "exclude" next to each other in ordinary prose. gate-26's
	 * _VISUAL_EXCLUDE_RE scans the whole file text and does not require the
	 * marker to be a directive, so that sentence was silently waiving this
	 * page — a real, routed, shipped component — from visual coverage.
	 * Measured: neutering those two words alone turned gate-26 from PASS into
	 * "FAIL — 1" naming this file. The page is now covered for real by
	 * tests/e2e/spec-coverage/page-components.spec.ts.)
	 */
	padding-inline-start: 56px;
}

.federation-directory__title {
	margin: 0;
}

.federation-directory__summary {
	display: flex;
	gap: 16px;
	margin: 8px 0 16px;
	font-size: 13px;
}

.federation-directory__summary-item {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	color: var(--color-text-maxcontrast);
}

.federation-directory__dot {
	display: inline-block;
	width: 10px;
	height: 10px;
	border-radius: 50%;
	background: var(--color-background-darker);
}

.federation-directory__dot--up {
	background: var(--color-success);
}

.federation-directory__dot--degraded {
	background: var(--color-warning);
}

.federation-directory__dot--down {
	background: var(--color-error);
}

.federation-directory__dot--unknown {
	background: var(--color-text-lighter);
}
/* WCAG 4.1.2 — pair `aria-hidden` dots with sr-only status text (F12). */
.hidden-visually {
	position: absolute !important;
	width: 1px;
	height: 1px;
	padding: 0;
	margin: -1px;
	overflow: hidden;
	clip-path: inset(50%);
	white-space: nowrap;
	border: 0;
}

.federation-directory__hint {
	color: var(--color-text-maxcontrast);
}

.federation-directory__error {
	color: var(--color-error);
}

.federation-directory__list {
	list-style: none;
	padding: 0;
	margin: 0;
	border-top: 1px solid var(--color-border);
}

.federation-directory__node {
	display: flex;
	align-items: center;
	gap: 12px;
	padding: 12px 8px;
	border-bottom: 1px solid var(--color-border);
}

.federation-directory__node-info {
	flex: 1;
	min-width: 0;
}

.federation-directory__node-name {
	font-weight: 600;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.federation-directory__node-url {
	font-size: 12px;
	color: var(--color-text-lighter);
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.federation-directory__node-message {
	font-size: 12px;
	color: var(--color-warning);
	margin-top: 2px;
}

.federation-directory__node-integration {
	flex: 0 0 auto;
	display: flex;
	flex-direction: column;
	align-items: flex-end;
	margin-inline: 12px;
	min-width: 100px;
}

.federation-directory__node-sync {
	flex: 0 1 220px;
	display: flex;
	flex-direction: column;
	margin-inline: 12px;
	min-width: 0;
}

.federation-directory__node-error {
	font-size: 12px;
	color: var(--color-error-text);
	margin-top: 2px;
	overflow-wrap: anywhere;
}

.federation-directory__field-label {
	font-size: 11px;
	text-transform: uppercase;
	letter-spacing: 0.5px;
	color: var(--color-text-lighter);
}

.federation-directory__field-value {
	font-size: 13px;
	color: var(--color-text-maxcontrast);
}

.federation-directory__node-actions {
	flex: 0 0 auto;
}
</style>
