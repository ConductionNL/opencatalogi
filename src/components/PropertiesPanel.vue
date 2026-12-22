<template>
	<div class="properties-section">
		<CnPropertiesTab
			:schema="resolvedSchema"
			:item="currentObject || {}"
			:formData="formData"
			:selectedProperty="selectedProperty"
			:propertyOverrides="propertyOverrides"
			:isNew="isNew"
			@update:selectedProperty="$emit('update:selected-property', $event)"
			@update:propertyValue="$emit('update:property-value', $event)">
			<template #row-actions="{ propertyKey, resolvedValue }">
				<NcButton
					v-if="canDropProperty(propertyKey, resolvedValue)"
					:title="getDropPropertyTooltip(propertyKey)"
					variant="tertiary-no-background"
					size="small"
					class="drop-property-btn"
					:aria-label="getDropPropertyTooltip(propertyKey)"
					@click.stop="$emit('drop-property', propertyKey)">
					<template #icon>
						<Close :size="16" />
					</template>
				</NcButton>
			</template>
		</CnPropertiesTab>
	</div>
</template>

<script>
import { CnPropertiesTab } from '@conduction/nextcloud-vue'
import { NcButton } from '@nextcloud/vue'
import Close from 'vue-material-design-icons/Close.vue'

/**
 * @spec openspec/specs/generic-object-modals/spec.md
 */
export default {
	name: 'PropertiesPanel',
	components: {
		NcButton,
		CnPropertiesTab,
		Close,
	},

	props: {
		resolvedSchema: { type: Object, default: null },
		currentObject: { type: Object, default: null },
		formData: { type: Object, required: true },
		selectedProperty: { type: String, default: null },
		propertyOverrides: { type: Object, default: () => ({}) },
		canDropProperty: { type: Function, required: true },
		getDropPropertyTooltip: { type: Function, required: true },
		isNew: { type: Boolean, default: false },
	},

	emits: ['update:selected-property', 'update:property-value', 'drop-property'],
}
</script>

<style scoped>
/*
 * The library sizes the label and value cells at 30% and 70% next to a fixed actions column. In an auto-laid-out
 * table that adds up to more than the dialog, so the table ran past its right edge. A fixed layout takes the header's
 * widths instead: the 150px label column, the actions column, and the value column fills the rest.
 */
.properties-section :deep(.cn-advanced-form-dialog__table) {
	table-layout: fixed;
}

/* Nextcloud's server.css makes every table nowrap, so a long value ran under the row's actions instead of wrapping. */
.properties-section :deep(.cn-advanced-form-dialog__value-cell) {
	white-space: normal;
}
</style>
