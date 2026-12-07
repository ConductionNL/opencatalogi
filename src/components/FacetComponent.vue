<!--
  - SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
  - SPDX-License-Identifier: EUPL-1.2
-->
<template>
	<div class="facet-component">
		<!-- Loading state for facetable discovery -->
		<div v-if="searchStore.isFacetsLoading" class="facet-loading">
			<NcLoadingIcon :size="20" />
			<span>{{ t('opencatalogi', 'Discovering facets...') }}</span>
		</div>

		<!-- No facets available state -->
		<div v-else-if="!searchStore.hasFacetableFields" class="no-facets">
			<NcNoteCard type="info">
				{{ t('opencatalogi', 'No facets available for current search') }}
			</NcNoteCard>
		</div>

		<!-- Facet management interface -->
		<div v-else class="facet-management">
			<h4 class="facet-section-title">
				{{ t('opencatalogi', 'Available facets') }}
			</h4>

			<!-- Metadata facets (@self) -->
			<div
				v-if="Object.keys(searchStore.availableMetadataFacets).length > 0"
				class="facet-category">
				<h5 class="facet-category-title">
					{{ t('opencatalogi', 'Metadata facets') }}
				</h5>
				<div class="facet-controls">
					<div
						v-for="(
							fieldInfo, fieldName
						) in searchStore.availableMetadataFacets"
						:key="`meta-${fieldName}`"
						class="facet-control">
						<NcCheckboxRadioSwitch
							:modelValue="isActiveFacet(`@self.${fieldName}`)"
							:title="
								fieldInfo.description || `Filter by ${fieldName}`
							"
							@update:modelValue="
								(enabled) =>
									toggleFacet(
										`@self.${fieldName}`,
										fieldInfo,
										enabled,
									)
							">
							{{ getFieldDisplayName(fieldName, fieldInfo) }}
							<span v-if="fieldInfo.has_labels" class="facet-badge">{{
								t('opencatalogi', 'With labels')
							}}</span>
						</NcCheckboxRadioSwitch>

						<!-- Facet type selection for multi-type fields -->
						<div
							v-if="
								isActiveFacet(`@self.${fieldName}`)
								&& fieldInfo.facet_types
								&& fieldInfo.facet_types.length > 1
							"
							class="facet-type-selector">
							<NcSelect
								:modelValue="
									getActiveFacetTypeOption(
										`@self.${fieldName}`,
										fieldInfo.facet_types,
									)
								"
								:options="getFacetTypeOptions(fieldInfo.facet_types)"
								label="label"
								:inputLabel="t('opencatalogi', 'Facet type')"
								:placeholder="t('opencatalogi', 'Select facet type')"
								@update:modelValue="
									(option) =>
										option
										&& updateFacetType(
											`@self.${fieldName}`,
											option.value,
											fieldInfo,
										)
								" />
						</div>

						<!-- Date histogram interval selection -->
						<div
							v-if="
								isActiveFacet(`@self.${fieldName}`)
								&& getActiveFacetType(`@self.${fieldName}`)
									=== 'date_histogram'
							"
							class="facet-config">
							<NcSelect
								:modelValue="
									getActiveFacetIntervalOption(
										`@self.${fieldName}`,
										fieldInfo.intervals,
									)
								"
								:options="getIntervalOptions(fieldInfo.intervals)"
								label="label"
								:inputLabel="
									t('opencatalogi', 'Date histogram interval')
								"
								:placeholder="t('opencatalogi', 'Select interval')"
								@update:modelValue="
									(option) =>
										option
										&& updateFacetInterval(
											`@self.${fieldName}`,
											option.value,
										)
								" />
						</div>
					</div>
				</div>
			</div>

			<!-- Object field facets -->
			<div
				v-if="Object.keys(searchStore.availableObjectFieldFacets).length > 0"
				class="facet-category">
				<h5 class="facet-category-title">
					{{ t('opencatalogi', 'Content facets') }}
				</h5>
				<div class="facet-controls">
					<div
						v-for="(
							fieldInfo, fieldName
						) in searchStore.availableObjectFieldFacets"
						:key="`obj-${fieldName}`"
						class="facet-control">
						<NcCheckboxRadioSwitch
							:modelValue="isActiveFacet(fieldName)"
							:title="
								fieldInfo.description || `Filter by ${fieldName}`
							"
							@update:modelValue="
								(enabled) =>
									toggleFacet(fieldName, fieldInfo, enabled)
							">
							{{ getFieldDisplayName(fieldName, fieldInfo) }}
							<span class="facet-info">
								({{
									n(
										'opencatalogi',
										'{count} item',
										'{count} items',
										fieldInfo.appearance_rate,
										{ count: fieldInfo.appearance_rate },
									)
								}})
							</span>
						</NcCheckboxRadioSwitch>

						<!-- Facet type selection for multi-type fields -->
						<div
							v-if="
								isActiveFacet(fieldName)
								&& fieldInfo.facet_types
								&& fieldInfo.facet_types.length > 1
							"
							class="facet-type-selector">
							<NcSelect
								:modelValue="
									getActiveFacetTypeOption(
										fieldName,
										fieldInfo.facet_types,
									)
								"
								:options="getFacetTypeOptions(fieldInfo.facet_types)"
								label="label"
								:inputLabel="t('opencatalogi', 'Facet type')"
								:placeholder="t('opencatalogi', 'Select facet type')"
								@update:modelValue="
									(option) =>
										option
										&& updateFacetType(
											fieldName,
											option.value,
											fieldInfo,
										)
								" />
						</div>
					</div>
				</div>
			</div>

			<!-- Active facets summary -->
			<div v-if="searchStore.hasActiveFacets" class="active-facets-summary">
				<h5 class="facet-category-title">
					{{ t('opencatalogi', 'Active facets') }}
					<NcButton
						variant="tertiary"
						:aria-label="t('opencatalogi', 'Clear all facets')"
						@click="clearAllFacets">
						<template #icon>
							<Close :size="16" />
						</template>
						{{ t('opencatalogi', 'Clear all') }}
					</NcButton>
				</h5>
				<div class="active-facets-list">
					<div
						v-for="(
							facetConfig, fieldName
						) in searchStore.getActiveFacets"
						:key="`active-${fieldName}`"
						class="active-facet-item">
						<span class="active-facet-name">{{
							getFieldDisplayName(fieldName.replace('@self.', ''), {})
						}}</span>
						<span class="active-facet-type"
							>({{ facetConfig.type }})</span
						>
						<NcButton
							variant="tertiary-no-background"
							:aria-label="t('opencatalogi', 'Remove facet')"
							@click="removeFacet(fieldName)">
							<template #icon>
								<Close :size="14" />
							</template>
						</NcButton>
					</div>
				</div>
			</div>
		</div>
	</div>
</template>

<script setup>
import { n, t } from '@nextcloud/l10n'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcLoadingIcon,
	NcNoteCard,
	NcSelect,
} from '@nextcloud/vue'
import Close from 'vue-material-design-icons/Close.vue'
/**
 * FacetComponent — renders and toggles an individual facet filter.
 *
 * @spec openspec/specs/search/spec.md
 */
import { useSearchStore } from '../store/modules/search.ts'

// Store
const searchStore = useSearchStore()

// Methods
/**
 *
 * @param fieldName
 */
function isActiveFacet(fieldName) {
	return Object.hasOwn(searchStore.getActiveFacets, fieldName)
}

/**
 *
 * @param fieldName
 */
function getActiveFacetType(fieldName) {
	const facetConfig = searchStore.getActiveFacets[fieldName]
	return facetConfig ? facetConfig.type : null
}

/**
 *
 * @param fieldName
 */
function getActiveFacetInterval(fieldName) {
	const facetConfig = searchStore.getActiveFacets[fieldName]
	return facetConfig?.config?.interval || 'month'
}

/**
 *
 * @param fieldName
 * @param fieldInfo
 * @param enabled
 */
function toggleFacet(fieldName, fieldInfo, enabled) {
	if (enabled) {
		// Determine default facet type
		const defaultType = fieldInfo.facet_types?.[0] || 'terms'
		const config = {}

		// Add default configuration based on type
		if (defaultType === 'date_histogram') {
			config.interval = fieldInfo.intervals?.[0] || 'month'
		}

		searchStore.toggleActiveFacet(fieldName, defaultType, true, config)
	} else {
		searchStore.toggleActiveFacet(fieldName, '', false)
	}

	// Don't trigger search here - the store method already does it
}

/**
 *
 * @param fieldName
 * @param newType
 * @param fieldInfo
 */
function updateFacetType(fieldName, newType, fieldInfo) {
	const config = {}

	// Add type-specific configuration
	if (newType === 'date_histogram') {
		config.interval = fieldInfo.intervals?.[0] || 'month'
	}

	searchStore.toggleActiveFacet(fieldName, newType, true, config)

	// Don't trigger search here - the store method already does it
}

/**
 *
 * @param fieldName
 * @param interval
 */
function updateFacetInterval(fieldName, interval) {
	const currentConfig = searchStore.getActiveFacets[fieldName]
	if (currentConfig) {
		const newConfig = { ...currentConfig.config, interval }
		searchStore.toggleActiveFacet(fieldName, currentConfig.type, true, newConfig)

		// Don't trigger search here - the store method already does it
	}
}

/**
 *
 * @param fieldName
 */
function removeFacet(fieldName) {
	searchStore.toggleActiveFacet(fieldName, '', false)

	// Don't trigger search here - the store method already does it
}

/**
 *
 */
function clearAllFacets() {
	searchStore.clearAllActiveFacets()

	// Don't trigger search here - the store method already does it
}

/**
 *
 * @param facetTypes
 */
function getFacetTypeOptions(facetTypes) {
	return facetTypes.map((type) => ({
		value: type,
		label: type.replace('_', ' ').replace(/\b\w/g, (l) => l.toUpperCase()),
	}))
}

/**
 *
 * @param intervals
 */
function getIntervalOptions(intervals) {
	const defaultIntervals = ['day', 'week', 'month', 'year']
	const availableIntervals = intervals || defaultIntervals

	return availableIntervals.map((interval) => ({
		value: interval,
		label: interval.charAt(0).toUpperCase() + interval.slice(1),
	}))
}

/**
 * NcSelect v9 is modelled on the whole option object, not on the option's
 * `value`. Passing the bare type string (what the store holds) makes
 * vue-select render `String(selected['label'])` → the literal word "undefined".
 * This maps the stored facet type back onto its option object.
 *
 * @param {string} fieldName - The facet field name, e.g. `@self.register`.
 * @param {Array<string>} facetTypes - The facet types declared for the field.
 * @return {object|null} The matching option object, or null when none is active.
 */
function getActiveFacetTypeOption(fieldName, facetTypes) {
	const current = getActiveFacetType(fieldName)
	return (
		getFacetTypeOptions(facetTypes || []).find(
			(option) => option.value === current,
		) || null
	)
}

/**
 * Same mapping as `getActiveFacetTypeOption`, for the date-histogram interval.
 *
 * @param {string} fieldName - The facet field name.
 * @param {Array<string>} intervals - The intervals declared for the field.
 * @return {object|null} The matching option object, or null when none matches.
 */
function getActiveFacetIntervalOption(fieldName, intervals) {
	const current = getActiveFacetInterval(fieldName)
	return (
		getIntervalOptions(intervals).find((option) => option.value === current)
		|| null
	)
}

/**
 *
 * @param fieldName
 * @param fieldInfo
 */
function getFieldDisplayName(fieldName, fieldInfo) {
	// Use description if available, otherwise format field name
	if (fieldInfo.description) {
		return fieldInfo.description
	}

	// Format field names nicely
	return fieldName
		.replace(/[@._]/g, ' ')
		.replace(/\b\w/g, (l) => l.toUpperCase())
		.trim()
}
</script>

<style scoped>
.facet-component {
	padding: 16px 0;
}

.facet-loading {
	display: flex;
	align-items: center;
	gap: 8px;
	padding: 16px;
	color: var(--color-text-maxcontrast);
}

.no-facets {
	padding: 16px 0;
}

.facet-section-title {
	font-size: 16px;
	font-weight: 600;
	margin: 0 0 16px 0;
	color: var(--color-main-text);
}

.facet-category {
	margin-bottom: 24px;
}

.facet-category-title {
	font-size: 14px;
	font-weight: 600;
	margin: 0 0 12px 0;
	color: var(--color-text-maxcontrast);
	display: flex;
	align-items: center;
	justify-content: space-between;
}

.facet-controls {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.facet-control {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.facet-badge {
	font-size: 11px;
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-text);
	padding: 2px 6px;
	border-radius: 10px;
	margin-inline-start: 8px;
}

.facet-info {
	font-size: 12px;
	color: var(--color-text-maxcontrast);
	margin-inline-start: 8px;
}

.facet-type-selector,
.facet-config {
	margin-inline-start: 24px;
	margin-top: 8px;
}

.active-facets-summary {
	margin-top: 24px;
	padding-top: 16px;
	border-top: 1px solid var(--color-border);
}

.active-facets-list {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.active-facet-item {
	display: flex;
	align-items: center;
	gap: 8px;
	padding: 6px 12px;
	background: var(--color-background-hover);
	border-radius: 6px;
	font-size: 13px;
}

.active-facet-name {
	font-weight: 500;
}

.active-facet-type {
	color: var(--color-text-maxcontrast);
	font-size: 11px;
}

.debug-info {
	background: var(--color-background-hover);
	border: 1px solid var(--color-border);
	border-radius: 6px;
	padding: 12px;
	margin-bottom: 16px;
	font-size: 12px;
	color: var(--color-text-maxcontrast);
}

.debug-info p {
	margin: 4px 0;
}

/* Responsive adjustments */
@media (max-width: 768px) {
	.facet-component {
		padding: 12px 0;
	}

	.facet-section-title {
		font-size: 14px;
	}

	.facet-category-title {
		font-size: 13px;
	}
}
</style>
