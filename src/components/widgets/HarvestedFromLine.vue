<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<p
		v-if="derivedFrom"
		class="harvested-from"
		data-testid="publication-harvested-from">
		{{ t('opencatalogi', 'Harvested from') }}
		<a
			v-if="feedName"
			:href="feedsUrl"
			data-testid="publication-harvested-from-link"
			>{{ feedName }}</a
		>
		<span v-else data-testid="publication-harvested-from-unknown">{{
			t('opencatalogi', 'a harvest feed')
		}}</span>
	</p>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { adminTabUrl } from '../../views/settings/settingsTabs.js'

/**
 * The "Harvested from" line of a publication a harvest feed brought in: the
 * feed's name, linking to its card in the admin settings. Nothing for a
 * publication without `derivedFrom`. A reader who may not list the feeds
 * (they are admin-only) sees that it was harvested, without the name.
 *
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.3
 */
export default {
	name: 'HarvestedFromLine',

	props: {
		/** The publication, as the detail page holds it. */
		object: {
			type: Object,
			default: null,
		},
	},

	data() {
		return {
			feedName: '',
		}
	},

	computed: {
		/** @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.3 */
		derivedFrom() {
			const value = this.object?.derivedFrom
			return typeof value === 'string' ? value.trim() : ''
		},

		/**
		 * The Harvesting tab of the admin page, which holds the harvest feeds.
		 *
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.3
		 * @spec openspec/specs/admin-settings/spec.md#requirement-the-admin-page-splits-into-tabs
		 */
		feedsUrl() {
			return adminTabUrl(
				generateUrl('/settings/admin/opencatalogi'),
				'harvest',
			)
		},
	},

	watch: {
		derivedFrom: {
			immediate: true,
			/**
			 * Read the feed's name again when the page shows another publication.
			 *
			 * @return {void}
			 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.3
			 */
			handler() {
				this.loadFeedName()
			},
		},
	},

	methods: {
		/**
		 * Find the name of the feed whose source uuid the publication carries.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.3
		 */
		async loadFeedName() {
			this.feedName = ''
			const uuid = this.derivedFrom
			if (uuid === '') {
				return
			}
			try {
				const { data } = await axios.get(
					generateUrl('/apps/opencatalogi/api/harvest/feeds'),
				)
				const feeds = Array.isArray(data?.results) ? data.results : []
				const feed = feeds.find((candidate) => candidate?.uuid === uuid)
				if (uuid === this.derivedFrom) {
					this.feedName = feed?.title || ''
				}
			} catch {
				// Not an administrator, or the feeds are unreadable: say only that it was harvested.
			}
		},
	},
}
</script>

<style scoped>
.harvested-from {
	margin: 0 0 8px;
}
</style>
