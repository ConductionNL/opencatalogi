/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The part of the local CnIndexPage patch that says the list is fetching (see CnIndexPage.vue next to it).
 *
 * The library shows its spinner only while a list has no rows yet. Once rows are on screen, a sort, another page, a
 * filter or a search fetches new rows while the old ones stay, unchanged, until the answer arrives: nothing shows that
 * the click did anything. This mixin marks the list's collection `aria-busy` for as long as that fetch runs, which
 * tells a screen reader and lets the patch's style dim the rows.
 *
 * The live-updates poll refetches the same rows in the background every 30 seconds. That fetch is not the user's, so
 * it does not mark the list busy while it runs. When its answer would move the rows on screen (a publication added,
 * removed or reordered), the old rows stay a moment longer, marked busy and dimmed, and the new rows replace them after
 * that: the list does not jump under a click. An answer that only changes values in rows already on screen updates
 * them in place.
 *
 * The page provides `listFetchedObjects`, the rows the library would show, and shows `listHeldObjects` instead while
 * that is set.
 *
 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-the-list-shows-that-it-is-fetching-plf-001
 */

/** How long the old rows stay, dimmed, before a background refetch that moves them replaces them (ms). */
export const LIVE_JUMP_HOLD_MS = 1000

/**
 * The keys of rows, in their order.
 *
 * @param {Array<object>|null|undefined} rows The rows.
 * @param {string} rowKey The property that identifies a row.
 * @return {Array<string>} One key per row.
 */
function rowKeys(rows, rowKey) {
	return (Array.isArray(rows) ? rows : []).map((row) =>
		String(row?.[rowKey] ?? row?.['@self']?.id ?? ''),
	)
}

/**
 * Whether two sets of rows show different rows, or the same rows in another order.
 *
 * @param {Array<object>} before The rows on screen.
 * @param {Array<object>} after The rows fetched.
 * @param {string} rowKey The property that identifies a row.
 * @return {boolean} True when the rows would move.
 */
export function rowsMove(before, after, rowKey) {
	const was = rowKeys(before, rowKey)
	const is = rowKeys(after, rowKey)
	return was.length !== is.length || was.some((key, index) => key !== is[index])
}

export default {
	data() {
		return {
			/** Whether the fetch that runs now is a live-update refetch. */
			listLiveRefetch: false,
			/** The live event the last fetch started after; a fetch that starts after a newer one is the poll's. */
			listSeenLiveEventAt: null,
			/** The rows kept on screen while a background refetch that moves them is announced, or null. */
			listHeldObjects: null,
			listHoldTimer: null,
		}
	},

	computed: {
		/**
		 * When the list's object store last received a live-update event, or null when it has none.
		 *
		 * @return {Date|null} The time of the last event.
		 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-the-list-shows-that-it-is-fetching-plf-001
		 */
		listLiveEventAt() {
			return this.selfObjectStore?.liveLastEventAt ?? null
		},

		/**
		 * Whether the list is busy over rows on screen: a fetch the user started, other than the first load, which
		 * has its spinner, or a background refetch that is about to move the rows.
		 *
		 * @return {boolean} True while the rows on screen are about to change.
		 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-the-list-shows-that-it-is-fetching-plf-001
		 */
		listRefetching() {
			if (this.listHeldObjects !== null) {
				return true
			}
			return (
				Boolean(this.effectiveLoading)
				&& !this.showInitialLoader
				&& !this.listLiveRefetch
			)
		},
	},

	watch: {
		// Sync, so a fetch is classified, and rows that would move are held, before the next render.
		effectiveLoading: { handler: 'classifyListFetch', flush: 'sync' },
		listFetchedObjects: { handler: 'holdMovingRows', flush: 'sync' },
		listRefetching: { handler: 'markListRefetching', flush: 'post' },
	},

	created() {
		this.listSeenLiveEventAt = this.listLiveEventAt
	},

	mounted() {
		this.markListRefetching(this.listRefetching)
	},

	beforeUnmount() {
		clearTimeout(this.listHoldTimer)
	},

	methods: {
		/**
		 * When a fetch starts, tell whether it is a live-update refetch: the live-updates plugin records its event
		 * just before it fetches, so a fetch that starts after an event not seen yet is the poll's. A fetch the user
		 * starts replaces any rows still held.
		 *
		 * @param {boolean} loading Whether the list is loading.
		 * @return {void}
		 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-the-list-shows-that-it-is-fetching-plf-001
		 */
		classifyListFetch(loading) {
			if (!loading) {
				this.listLiveRefetch = false
				return
			}
			this.listLiveRefetch = this.listLiveEventAt !== this.listSeenLiveEventAt
			this.listSeenLiveEventAt = this.listLiveEventAt
			if (!this.listLiveRefetch) {
				this.releaseHeldRows()
			}
		},

		/**
		 * When a background refetch brings rows that would move the ones on screen, keep the old rows, busy, for a
		 * moment before the new ones replace them.
		 *
		 * @param {Array<object>} fetched The rows the library would show now.
		 * @param {Array<object>} onScreen The rows it showed before.
		 * @return {void}
		 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-the-list-shows-that-it-is-fetching-plf-001
		 */
		holdMovingRows(fetched, onScreen) {
			if (!this.listLiveRefetch || this.listHeldObjects !== null) {
				return
			}
			if (!Array.isArray(onScreen) || onScreen.length === 0) {
				return
			}
			if (!rowsMove(onScreen, fetched, this.rowKey || 'id')) {
				return
			}
			this.listHeldObjects = onScreen
			this.listHoldTimer = setTimeout(
				() => this.releaseHeldRows(),
				LIVE_JUMP_HOLD_MS,
			)
		},

		/**
		 * Show the fetched rows in place of the held ones.
		 *
		 * @return {void}
		 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-the-list-shows-that-it-is-fetching-plf-001
		 */
		releaseHeldRows() {
			clearTimeout(this.listHoldTimer)
			this.listHoldTimer = null
			this.listHeldObjects = null
		},

		/**
		 * Mark the collection busy, or no longer busy. The library binds only the collection's class, so the attribute
		 * stays through its renders.
		 *
		 * @param {boolean} busy Whether the list fetches over rows.
		 * @return {void}
		 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-the-list-shows-that-it-is-fetching-plf-001
		 */
		markListRefetching(busy) {
			const collection = this.$refs.listScroll
			if (!(collection instanceof Element)) {
				return
			}
			if (busy) {
				collection.setAttribute('aria-busy', 'true')
			} else {
				collection.removeAttribute('aria-busy')
			}
		},
	},
}
