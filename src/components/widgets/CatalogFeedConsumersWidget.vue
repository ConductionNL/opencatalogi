<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<FeedConsumersPanel v-if="catalogSlug" :catalogSlug="catalogSlug" />
</template>

<script>
import { defineAsyncComponent } from 'vue'
import { injectedObjectContext } from './objectContext.js'

// Administrators alone see this widget, so the panel's code is loaded only
// when it renders.
const FeedConsumersPanel = defineAsyncComponent(
	() => import('../catalogi/FeedConsumersPanel.vue'),
)

/**
 * CatalogFeedConsumersWidget — mounts the Feed consumers panel of the open
 * catalog under the manifest `catalog-feed-consumers` widget key. The catalog
 * detail page shows it to administrators only (`visibleWhen.readerGroups`);
 * the Feed consumers endpoints keep their own check.
 *
 * @spec openspec/changes/declarative-pages-catalog-detail/specs/catalogs/spec.md#requirement-the-catalog-detail-page-is-manifest-configuration-cat-mf-001
 */
export default {
	name: 'CatalogFeedConsumersWidget',
	components: { FeedConsumersPanel },
	inject: {
		cnObjectContext: { default: null },
		cnDetailObjectContext: { default: null },
	},

	props: {
		/** Widget content blob from the manifest; this widget reads none. */
		content: { type: Object, default: () => ({}) },
	},

	computed: {
		/**
		 * The slug of the open catalog, which the Feed consumers endpoints are addressed by.
		 *
		 * @return {string}
		 * @spec openspec/changes/declarative-pages-catalog-detail/specs/catalogs/spec.md#requirement-the-catalog-detail-page-is-manifest-configuration-cat-mf-001
		 */
		catalogSlug() {
			const catalog = injectedObjectContext(this).object || {}
			return String(catalog.slug || catalog['@self']?.slug || '')
		},
	},
}
</script>
