<!--
  - SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<div class="woo-published-files" data-testid="woo-batch-published-files">
		<p v-if="readingRoomUrl" class="woo-published-files__reading-room">
			<a :href="readingRoomUrl" target="_blank" rel="noopener noreferrer">
				{{ t('opencatalogi', 'Public reading room') }}
			</a>
		</p>
		<ul v-if="rows.length > 0" data-testid="woo-batch-embedded-titles">
			<li
				v-for="row in rows"
				:key="row.name"
				:class="{ 'woo-published-files__row--skipped': !row.written }"
				data-testid="woo-batch-embedded-title">
				<strong>{{ row.name }}</strong>: {{ row.label }}
			</li>
		</ul>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { embeddedTitleRows } from '../../services/embeddedTitleStatus.js'
import { injectedObjectContext } from './objectContext.js'

/**
 * The published files of one WOO batch on its detail page: the reading room
 * link and, per file, whether the publish wrote its title into the file. The
 * rows are computed from the batch's nested `wooPublication`, so no object
 * list can show them (declarative-pages-woo-batch-detail, design.md).
 *
 * @spec openspec/changes/declarative-pages-woo-batch-detail/specs/woo-transparency/spec.md#requirement-the-woo-batch-detail-is-manifest-configuration-wbd-mf-001
 */
export default {
	name: 'PublishedFilesWidget',
	inject: {
		cnObjectContext: { default: null },
		cnDetailObjectContext: { default: null },
	},

	computed: {
		/** @spec openspec/changes/declarative-pages-woo-batch-detail/specs/woo-transparency/spec.md#requirement-the-woo-batch-detail-is-manifest-configuration-wbd-mf-001 */
		publication() {
			const object = injectedObjectContext(this).object
			return (object && object.wooPublication) || null
		},

		/** @spec openspec/changes/declarative-pages-woo-batch-detail/specs/woo-transparency/spec.md#requirement-the-woo-batch-detail-is-manifest-configuration-wbd-mf-001 */
		readingRoomUrl() {
			return (this.publication && this.publication.readingRoomUrl) || ''
		},

		/** @spec openspec/changes/declarative-pages-woo-batch-detail/specs/woo-transparency/spec.md#requirement-the-woo-batch-detail-is-manifest-configuration-wbd-mf-001 */
		rows() {
			return embeddedTitleRows(this.publication)
		},
	},

	methods: { t },
}
</script>

<style scoped>
.woo-published-files ul {
	padding: 0;
	list-style: none;
}

.woo-published-files__row--skipped {
	color: var(--color-warning-text);
}
</style>
