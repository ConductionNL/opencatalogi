<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->
<!--
	Local addition to @conduction/nextcloud-vue 2.129.0 CnColumnFilterPopover, swapped in at build time by
	webpack.config.js (`libraryPatches`) so this release does not take a library update.

	It extends the library's panel, keeping its props, state, focus handling and every kind of filter, and draws the
	same panel with one addition: an enum filter whose definition carries a `range` (see the columnFilters patch) gets
	a from and to date under its options. The dates take part only while one of the chosen options is one the range is
	for; otherwise they are disabled and say why. An enum option with an `icon` shows it before its label, in its
	`variant`'s colour. Drop it, and its entry in webpack.config.js, once the library offers a range on an enum filter
	and an option's icon.
-->
<template>
	<Teleport to="body" :disabled="!teleport">
		<div
			ref="panel"
			class="cn-column-filter"
			role="dialog"
			:aria-labelledby="headingId"
			:style="panelStyle"
			data-testid="cn-column-filter"
			@keydown.esc.stop.prevent="close"
			@keydown.enter="onEnter">
			<p :id="headingId" class="cn-column-filter__heading">
				{{ headingText }}
			</p>

			<!-- enum and reference: a checkbox list of real inputs -->
			<template v-if="def.kind === 'enum' || def.kind === 'reference'">
				<label
					v-if="def.kind === 'reference'"
					class="cn-column-filter__field">
					<span class="cn-column-filter__label">{{ searchLabel }}</span>
					<input
						v-model="query"
						class="cn-column-filter__input"
						type="search"
						data-testid="cn-column-filter-search"
						@input="onSearchInput" />
				</label>
				<p
					v-if="def.kind === 'reference' && referenceLoading"
					class="cn-column-filter__hint"
					role="status">
					{{ loadingLabel }}
				</p>
				<p
					v-else-if="def.kind === 'reference' && referenceError"
					class="cn-column-filter__hint"
					role="status">
					{{ referenceError }}
				</p>
				<fieldset class="cn-column-filter__options">
					<legend class="cn-column-filter__sr-only">
						{{ headingText }}
					</legend>
					<label
						v-for="option in listOptions"
						:key="option.value"
						class="cn-column-filter__option">
						<input
							type="checkbox"
							:value="option.value"
							:checked="draft.values.includes(option.value)"
							data-testid="cn-column-filter-option"
							@change="toggleValue(option.value)" />
						<CnIcon
							v-if="option.icon"
							:name="option.icon"
							:size="20"
							class="cn-column-filter__option-icon"
							:class="
								option.variant
									? `cn-column-filter__option-icon--${option.variant}`
									: ''
							"
							aria-hidden="true"
							data-testid="cn-column-filter-option-icon" />
						<span>{{ option.label }}</span>
					</label>
					<p
						v-if="listOptions.length === 0 && !referenceLoading"
						class="cn-column-filter__hint">
						{{ noOptionsLabel }}
					</p>
				</fieldset>

				<!-- The date range of an enum filter, for the options it applies to. -->
				<fieldset
					v-if="def.range"
					class="cn-column-filter__date-range"
					:disabled="!rangeEnabled"
					data-testid="cn-column-filter-date-range">
					<legend class="cn-column-filter__date-range-legend">
						{{ def.range.label }}
					</legend>
					<div class="cn-column-filter__range">
						<label class="cn-column-filter__field">
							<span class="cn-column-filter__label">{{
								fromLabel
							}}</span>
							<input
								v-model="draft.from"
								class="cn-column-filter__input"
								type="date"
								:aria-describedby="rangeHintId"
								data-testid="cn-column-filter-from" />
						</label>
						<label class="cn-column-filter__field">
							<span class="cn-column-filter__label">{{
								toLabel
							}}</span>
							<input
								v-model="draft.to"
								class="cn-column-filter__input"
								type="date"
								:aria-describedby="rangeHintId"
								data-testid="cn-column-filter-to" />
						</label>
					</div>
					<p :id="rangeHintId" class="cn-column-filter__hint">
						{{ rangeEnabled ? def.range.hint : def.range.disabledHint }}
					</p>
				</fieldset>
			</template>

			<!-- boolean: yes, no, any -->
			<fieldset
				v-else-if="def.kind === 'boolean'"
				class="cn-column-filter__options">
				<legend class="cn-column-filter__sr-only">
					{{ headingText }}
				</legend>
				<label
					v-for="option in booleanOptions"
					:key="option.value"
					class="cn-column-filter__option">
					<input
						type="radio"
						:name="headingId + '-bool'"
						:value="option.value"
						:checked="draft.value === option.value"
						data-testid="cn-column-filter-option"
						@change="draft.value = option.value" />
					<span>{{ option.label }}</span>
				</label>
			</fieldset>

			<!-- number and date: from and to -->
			<div
				v-else-if="def.kind === 'number' || def.kind === 'date'"
				class="cn-column-filter__range">
				<label class="cn-column-filter__field">
					<span class="cn-column-filter__label">{{ fromLabel }}</span>
					<input
						v-model="draft.from"
						class="cn-column-filter__input"
						:type="def.kind === 'date' ? 'date' : 'number'"
						data-testid="cn-column-filter-from" />
				</label>
				<label class="cn-column-filter__field">
					<span class="cn-column-filter__label">{{ toLabel }}</span>
					<input
						v-model="draft.to"
						class="cn-column-filter__input"
						:type="def.kind === 'date' ? 'date' : 'number'"
						data-testid="cn-column-filter-to" />
				</label>
			</div>

			<!-- string: contains (OpenRegister `[like]`, case-insensitive) -->
			<label v-else class="cn-column-filter__field">
				<span class="cn-column-filter__label">{{ containsLabel }}</span>
				<input
					v-model="draft.value"
					class="cn-column-filter__input"
					type="text"
					data-testid="cn-column-filter-text" />
			</label>

			<div class="cn-column-filter__actions">
				<button
					type="button"
					class="cn-column-filter__button"
					data-testid="cn-column-filter-clear"
					@click="clear">
					{{ clearLabel }}
				</button>
				<button
					type="button"
					class="cn-column-filter__button cn-column-filter__button--primary"
					data-testid="cn-column-filter-apply"
					@click="apply">
					{{ applyLabel }}
				</button>
			</div>
		</div>
	</Teleport>
</template>

<script>
import LibraryPopover from '@conduction/nextcloud-vue/dist/esm/components/CnDataTable/CnColumnFilterPopover.vue.js'
import CnIcon from '@conduction/nextcloud-vue/dist/esm/components/CnIcon/CnIcon.vue.js'

/**
 * The library's header filter panel, with a date range under an enum filter's options and an option's icon.
 *
 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
 * @spec openspec/changes/publications-list-feedback/specs/publications/spec.md#requirement-the-status-filter-shows-each-statuss-icon-plf-003
 */
export default {
	name: 'CnColumnFilterPopover',

	components: { CnIcon },

	extends: LibraryPopover,

	computed: {
		/**
		 * Whether the date range takes part: one of the chosen options is one it is for.
		 *
		 * @return {boolean} True when the dates apply.
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
		 */
		rangeEnabled() {
			const ranged = Array.isArray(this.def.range?.for)
				? this.def.range.for
				: []
			return this.draft.values.some((value) => ranged.includes(value))
		},

		/**
		 * The id of the line under the dates, which describes them.
		 *
		 * @return {string} The id.
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
		 */
		rangeHintId() {
			return `${this.headingId}-range-hint`
		},
	},

	methods: {
		/**
		 * The state this panel applies: the library's, and for an enum with a range its dates while they apply.
		 *
		 * @return {object} The state.
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
		 */
		draftState() {
			if (this.def.kind !== 'enum' || !this.def.range) {
				return LibraryPopover.methods.draftState.call(this)
			}
			return {
				values: [...this.draft.values],
				from: this.rangeEnabled ? this.draft.from : '',
				to: this.rangeEnabled ? this.draft.to : '',
			}
		},

		/**
		 * Clear the filter, its dates included.
		 *
		 * @return {void}
		 * @spec openspec/changes/publications-table-header-filters/specs/publications/spec.md#requirement-the-status-filter-narrows-to-a-date-range-phf-006
		 */
		clear() {
			if (this.def.kind !== 'enum' || !this.def.range) {
				LibraryPopover.methods.clear.call(this)
				return
			}
			this.$emit('apply', { values: [], from: '', to: '' })
		},
	},
}
</script>

<style scoped>
/* The library panel's own styles: scoped there, so this panel carries them. */
.cn-column-filter {
	z-index: 10000;
	display: flex;
	flex-direction: column;
	gap: 8px;
	box-sizing: border-box;
	max-height: 60vh;
	overflow-y: auto;
	padding: 12px;
	background: var(--color-main-background);
	color: var(--color-main-text);
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-large, 8px);
	box-shadow: 0 2px 8px var(--color-box-shadow);
	font-weight: normal;
	text-align: start;
}

.cn-column-filter__heading {
	margin: 0;
	font-weight: bold;
}

.cn-column-filter__options {
	display: flex;
	flex-direction: column;
	gap: 4px;
	margin: 0;
	padding: 0;
	border: none;
}

.cn-column-filter__option {
	display: flex;
	align-items: center;
	gap: 8px;
	min-height: 32px;
	cursor: pointer;
}

/* An option's icon, in the colour its rows show it in. */
.cn-column-filter__option-icon {
	display: inline-flex;
	flex-shrink: 0;
}

.cn-column-filter__option-icon--success {
	color: var(--color-element-success);
}

.cn-column-filter__option-icon--warning {
	color: var(--color-element-warning);
}

.cn-column-filter__option-icon--error {
	color: var(--color-element-error);
}

.cn-column-filter__option-icon--info {
	color: var(--color-element-info);
}

/* From above to: a date input is about 158px wide, two side by side overflow the
   280px panel and made it scroll sideways. */
.cn-column-filter__range {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.cn-column-filter__field {
	display: flex;
	flex: 1 1 0;
	flex-direction: column;
	gap: 4px;
	min-width: 0;
}

.cn-column-filter__label {
	font-size: var(--font-size-small, 13px);
	color: var(--color-text-maxcontrast);
}

.cn-column-filter__input {
	width: 100%;
	min-width: 0;
	box-sizing: border-box;
	margin: 0;
}

.cn-column-filter__hint {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.cn-column-filter__actions {
	display: flex;
	justify-content: flex-end;
	gap: 8px;
}

.cn-column-filter__button {
	min-height: 34px;
	padding: 0 12px;
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-main-background);
	color: var(--color-main-text);
	cursor: pointer;
}

.cn-column-filter__button--primary {
	border-color: var(--color-primary-element);
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
}

.cn-column-filter__button:focus-visible,
.cn-column-filter__input:focus-visible,
.cn-column-filter__option input:focus-visible {
	outline: 2px solid var(--color-primary-element);
	outline-offset: 2px;
}

.cn-column-filter__sr-only {
	position: absolute;
	width: 1px;
	height: 1px;
	overflow: hidden;
	clip-path: inset(50%);
	white-space: nowrap;
}

/* The date range: set apart from the options by a rule, the dates side by side. */
.cn-column-filter__date-range {
	display: flex;
	flex-direction: column;
	gap: 6px;
	margin: 0;
	padding: 8px 0 0;
	border: none;
	border-top: 1px solid var(--color-border);
}

.cn-column-filter__date-range-legend {
	float: inline-start;
	width: 100%;
	padding: 0;
	font-weight: bold;
}

.cn-column-filter__date-range .cn-column-filter__hint {
	font-size: var(--font-size-small, 13px);
}
</style>
