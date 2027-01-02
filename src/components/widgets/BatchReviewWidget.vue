<!--
  - SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<div class="woo-batch-review" data-testid="woo-batch-review">
		<NcNoteCard v-if="lastRejection" type="warning" data-testid="woo-batch-rejection">
			{{
				t('opencatalogi', 'Sent back by {by} on {at}: {reason}', {
					by: lastRejection.by || '',
					at: lastRejection.at ? new Date(lastRejection.at).toLocaleDateString() : '',
					reason: lastRejection.reason || '',
				})
			}}
		</NcNoteCard>
		<BatchReviewPanel
			v-if="inReview"
			:batchId="batchId"
			:caseReference="batch.caseReference || ''"
			@changed="onChanged" />
	</div>
</template>

<script>
import { emit } from '@nextcloud/event-bus'
import { translate as t } from '@nextcloud/l10n'
import { NcNoteCard } from '@nextcloud/vue'
import BatchReviewPanel from '../review/BatchReviewPanel.vue'
import { injectedObjectContext } from './objectContext.js'

/**
 * The review part of a WOO batch's detail page: the reason the batch was last
 * sent back while it is in progress again, and the reviewer's panel while it
 * is ready for review. A review move reads the page's record again over
 * `cn:page:refresh`, so the header actions and data follow the new status.
 *
 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-a-rejected-batch-or-document-goes-back-to-its-author-with-the-reason-req-wrv-002
 */
export default {
	name: 'BatchReviewWidget',
	components: { BatchReviewPanel, NcNoteCard },
	inject: {
		cnObjectContext: { default: null },
		cnDetailObjectContext: { default: null },
	},

	computed: {
		/** @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-a-rejected-batch-or-document-goes-back-to-its-author-with-the-reason-req-wrv-002 */
		batch() {
			return injectedObjectContext(this).object || {}
		},

		/** @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-a-rejected-batch-or-document-goes-back-to-its-author-with-the-reason-req-wrv-002 */
		batchId() {
			const ctx = injectedObjectContext(this)
			return String(ctx.objectId || this.batch.id || '')
		},

		/** @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-a-rejected-batch-or-document-goes-back-to-its-author-with-the-reason-req-wrv-002 */
		inReview() {
			return this.batchId !== '' && this.batch.status === 'ready_for_review'
		},

		/** @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-a-rejected-batch-or-document-goes-back-to-its-author-with-the-reason-req-wrv-002 */
		lastRejection() {
			const rejections = Array.isArray(this.batch.rejections) ? this.batch.rejections : []
			return this.batch.status === 'in_progress' && rejections.length > 0
				? rejections[rejections.length - 1]
				: null
		},
	},

	methods: {
		t,

		/**
		 * A review move changed the batch: read the page's record again.
		 *
		 * @return {void}
		 * @spec openspec/changes/archive/2026-11-29-woo-review-surface/specs/woo-transparency/spec.md#requirement-a-rejected-batch-or-document-goes-back-to-its-author-with-the-reason-req-wrv-002
		 */
		onChanged() {
			emit('cn:page:refresh', {})
		},
	},
}
</script>
