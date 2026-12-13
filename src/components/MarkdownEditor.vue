<!--
  - SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<div class="markdown-editor-wrapper">
		<VMdEditor v-model="content" :height="height" :disabled="disabled" />
	</div>
</template>

<script>
import { defineAsyncComponent } from 'vue'

/**
 * @spec openspec/specs/generic-object-modals/spec.md
 */
export default {
	name: 'MarkdownEditor',
	components: {
		// Loaded when a markdown field renders, not on every page boot.
		VMdEditor: defineAsyncComponent(
			() =>
				import(
					/* webpackChunkName: "markdown-editor" */ './markdownEditorSetup.js'
				),
		),
	},

	props: {
		modelValue: {
			type: String,
			default: '',
		},

		height: {
			type: String,
			default: '400px',
		},

		disabled: {
			type: Boolean,
			default: false,
		},
	},

	// Vue 3 v-model: the `value`/`input` pair of Vue 2 became
	// `modelValue`/`update:modelValue`. Keeping the old names would leave every
	// `v-model` on this component silently dead.
	emits: ['update:modelValue'],
	data() {
		return {
			content: this.modelValue || '',
		}
	},

	watch: {
		modelValue: {
			/**
			 * @param newVal
			 * @spec openspec/changes/retrofit-2026-05-26-object-table-listing/tasks.md#task-4
			 */
			handler(newVal) {
				if (newVal !== this.content) {
					this.content = newVal || ''
				}
			},

			immediate: true,
		},

		/**
		 * @param newVal
		 * @spec openspec/changes/retrofit-2026-05-26-object-table-listing/tasks.md#task-4
		 */
		content(newVal) {
			this.$emit('update:modelValue', newVal)
		},
	},

	/** @spec openspec/changes/retrofit-2026-05-26-object-table-listing/tasks.md#task-4 */
	mounted() {
		this.$nextTick(() => {
			if (this.modelValue && this.modelValue !== this.content) {
				this.content = this.modelValue
			}
		})
	},
}
</script>

<style scoped>
.markdown-editor-wrapper {
	text-align: start;
}
</style>
