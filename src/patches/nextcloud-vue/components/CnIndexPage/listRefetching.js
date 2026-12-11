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
 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-the-list-shows-that-it-is-fetching-plf-001
 */

export default {
	computed: {
		/**
		 * Whether the list fetches while rows are on screen: loading, but not the first load, which has its spinner.
		 *
		 * @return {boolean} True while it fetches over rows.
		 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-the-list-shows-that-it-is-fetching-plf-001
		 */
		listRefetching() {
			return Boolean(this.effectiveLoading) && !this.showInitialLoader
		},
	},

	watch: {
		listRefetching: { handler: 'markListRefetching', flush: 'post' },
	},

	mounted() {
		this.markListRefetching(this.listRefetching)
	},

	methods: {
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
