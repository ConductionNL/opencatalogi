<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->
<!--
	Local addition to @conduction/nextcloud-vue 2.129.0 CnIndexPage, swapped in at build time by webpack.config.js
	(`libraryPatches`) so this release does not take a library update.

	It is the library's page, with its setup, render and options, plus the listRefetching mixin: while the list fetches
	over the rows on screen (a sort, another page, a filter, a search), the collection is `aria-busy` and its rows are
	dimmed, after a short delay so a quick answer does not flicker. The live-updates poll, which refetches the same rows
	in the background, does not dim them, unless its answer moves them: then the old rows stay a moment, dimmed, before
	the new ones replace them. Drop it, and its entry in webpack.config.js, once the
	library shows a fetch over existing rows itself.
-->
<script>
import LibraryIndexPage from '@conduction/nextcloud-vue/dist/esm/components/CnIndexPage/CnIndexPage.vue.js'
import listRefetching from './listRefetching.js'

/**
 * The library's index page, which shows that it fetches while rows are on screen. Spread rather than extended: Vue 3
 * does not take `setup` from `extends`.
 *
 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-the-list-shows-that-it-is-fetching-plf-001
 */
export default {
	...LibraryIndexPage,
	mixins: [...(LibraryIndexPage.mixins || []), listRefetching],
	computed: {
		...LibraryIndexPage.computed,
		/** The rows the library fetched, before any are held. */
		listFetchedObjects: LibraryIndexPage.computed.effectiveObjects,
		/**
		 * The rows the library shows: the fetched ones, unless rows that a background refetch moves are held.
		 *
		 * @return {Array<object>} The rows on screen.
		 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-the-list-shows-that-it-is-fetching-plf-001
		 */
		effectiveObjects() {
			return this.listHeldObjects ?? this.listFetchedObjects
		},
	},
}
</script>

<style>
/*
 * The rows on screen while the list fetches others: dimmed and not clickable after a moment, back at once when the
 * answer is in. pointer-events waits for the same delay as the opacity, so a quick answer does not eat a click.
 */
.cn-index-page__main[aria-busy='true'] {
	cursor: progress;
}

.cn-index-page__main[aria-busy='true'] .cn-data-table tbody,
.cn-index-page__main[aria-busy='true'] .cn-card-grid,
.cn-index-page__main[aria-busy='true'] .cn-object-list {
	opacity: 0.5;
	pointer-events: none;
	transition:
		opacity 150ms ease 200ms,
		pointer-events 0s 200ms;
	transition-behavior: allow-discrete;
}

@media (prefers-reduced-motion: reduce) {
	.cn-index-page__main[aria-busy='true'] .cn-data-table tbody,
	.cn-index-page__main[aria-busy='true'] .cn-card-grid,
	.cn-index-page__main[aria-busy='true'] .cn-object-list {
		transition-duration: 0s;
	}
}
</style>
