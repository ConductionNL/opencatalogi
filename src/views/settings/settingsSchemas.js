/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

/**
 * How the admin settings page reads the schemas a register lists: as schema
 * objects or as bare ids. Pure functions.
 */

/**
 * Whether a listed schema is a schema object with an id and a title.
 *
 * @param {*} schema - The listed schema
 * @return {boolean} True when it is a schema object
 */
export function isSchemaObject(schema) {
	return Boolean(schema && typeof schema === 'object' && schema.id && schema.title)
}

/**
 * Whether a register lists schema objects rather than only ids.
 *
 * @param {Array|undefined} schemas - The register's schemas
 * @return {boolean} True when it lists at least one schema object
 */
export function hasSchemaObjects(schemas) {
	return (
		Array.isArray(schemas) && schemas.length > 0 && schemas.some(isSchemaObject)
	)
}

/**
 * The fallback schema of a configured id: the id with a generic title.
 *
 * @param {string} schemaId - The configured schema id
 * @return {{id: string, title: string}} The schema
 */
function fallbackSchema(schemaId) {
	return {
		id: schemaId,
		title: `Schema ${schemaId}`, // Fallback title.
	}
}

/**
 * The listed schema of a configured id: the fallback when the register
 * lists the id as a number, the matching schema object otherwise.
 *
 * @param {Array} schemas - The register's schemas
 * @param {string} schemaId - The configured schema id
 * @return {object|null|undefined} The schema, when listed
 */
function listedSchema(schemas, schemaId) {
	// Handle both schema IDs (numbers) and schema objects.
	if (schemas.some((s) => typeof s === 'number')) {
		// Schemas are just IDs, check if our schemaId is in the array.
		return schemas.includes(parseInt(schemaId)) ? fallbackSchema(schemaId) : null
	}
	// Schemas are objects, find the matching one.
	return schemas.filter(isSchemaObject).find((s) => s.id.toString() === schemaId)
}

/**
 * The schema to show for a configured id. A schema the register does not
 * list (an orphaned schema, see SettingsService::reconcileRegisterSchemaLinks)
 * is surfaced anyway: leaving the select empty makes saveAll() write an empty
 * string back and silently destroy a working configuration.
 *
 * @param {Array} schemas - The register's schemas
 * @param {string} schemaId - The configured schema id
 * @return {{id: string|number, title: string}} The schema
 */
export function configuredSchema(schemas, schemaId) {
	return listedSchema(schemas, schemaId) || fallbackSchema(schemaId)
}

/**
 * The listed schema object whose title is the object type's name, ignoring
 * case.
 *
 * @param {Array} schemas - The register's schemas
 * @param {string} type - The object type
 * @return {object|undefined} The schema
 */
export function schemaNamedLike(schemas, type) {
	return schemas
		.filter(isSchemaObject)
		.find((schema) => schema.title.toLowerCase() === type.toLowerCase())
}

/**
 * The select options of a register's schemas: bare ids as generic schema
 * options, else the schema objects by title.
 *
 * @param {Array} schemas - The register's schemas
 * @return {Array<{label: string, value: string}>} The options
 */
export function schemaOptionsOf(schemas) {
	// Handle both schema IDs (numbers) and schema objects.
	if (schemas.some((s) => typeof s === 'number')) {
		// Schemas are just IDs, create options with ID as both label and value.
		return schemas
			.filter((schemaId) => typeof schemaId === 'number')
			.map((schemaId) => ({
				label: `Schema ${schemaId}`,
				value: schemaId.toString(),
			}))
	}
	// Schemas are objects: only include valid schema objects.
	return schemas.filter(isSchemaObject).map((schema) => ({
		label: schema.title,
		value: schema.id.toString(),
	}))
}

/**
 * The single register group `CnRegisterMapping` draws for the object types:
 * one register shared by every type, a schema per type.
 *
 * @param {Array<string>} objectTypes - The object types the settings list
 * @param {string} name - The group's heading
 * @return {Array<object>} The groups, empty when there are no object types
 * @spec openspec/changes/archive/2026-11-30-admin-settings/tasks.md#task-11-implement-the-admin-settings-vue-components
 */
export function registerMappingGroups(objectTypes, name) {
	if (!Array.isArray(objectTypes) || objectTypes.length === 0) {
		return []
	}
	return [
		{
			name,
			registerConfigKey: 'register',
			types: objectTypes.map((type) => ({
				slug: type,
				label: type.charAt(0).toUpperCase() + type.slice(1),
				configKey: `${type}_schema`,
			})),
		},
	]
}

/**
 * The page's selection in the shape `CnRegisterMapping` reads:
 * `{ register, <type>_schema }`, every id a string ('' when unset).
 *
 * @param {Array<string>} objectTypes - The object types
 * @param {object} configuration - The per-type configuration (`{ type: { schema: { value } } }`)
 * @param {{value: string}|null} selectedRegister - The selected register
 * @return {object} The mapping configuration
 * @spec openspec/changes/archive/2026-11-30-admin-settings/tasks.md#task-11-implement-the-admin-settings-vue-components
 */
export function registerMappingConfiguration(
	objectTypes,
	configuration,
	selectedRegister,
) {
	const mapping = {
		register: selectedRegister ? String(selectedRegister.value) : '',
	}
	;(objectTypes || []).forEach((type) => {
		const schema =
			configuration && configuration[type] ? configuration[type].schema : null
		mapping[`${type}_schema`] = schema ? String(schema.value) : ''
	})
	return mapping
}

/**
 * The settings to store from a saved mapping: per object type the
 * openregister source, the mapping's register and the type's schema ('' when
 * none is chosen). Null when the mapping names no register.
 *
 * @param {Array<string>} objectTypes - The object types
 * @param {object} mapping - What `CnRegisterMapping` emitted on save
 * @return {object|null} The settings payload
 * @spec openspec/changes/archive/2026-11-30-admin-settings/tasks.md#task-11-implement-the-admin-settings-vue-components
 */
export function registerMappingPayload(objectTypes, mapping) {
	const registerId = mapping && mapping.register ? String(mapping.register) : ''
	if (registerId === '') {
		return null
	}
	const payload = {}
	;(objectTypes || []).forEach((type) => {
		const schemaId = mapping[`${type}_schema`]
		payload[`${type}_source`] = 'openregister'
		payload[`${type}_register`] = registerId
		payload[`${type}_schema`] = schemaId ? String(schemaId) : ''
	})
	return payload
}
