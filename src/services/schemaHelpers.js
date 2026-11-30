import { objectStore } from '../store/store.js'

/**
 * The schema of an object, with its properties: inline on the object, else
 * looked up by id, uuid or slug among the known schemas.
 *
 * @param {object} publication The object.
 * @return {object|null} The schema, or null when it cannot be resolved.
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
 */
export function resolveSchema(publication) {
	const ref = publication?.['@self']?.schema ?? publication?.schema
	if (!ref) return null

	if (typeof ref === 'object' && ref.properties) {
		return ref
	}

	const id = typeof ref === 'object' ? (ref.id ?? ref.uuid ?? ref.slug) : ref
	if (id == null) return null

	const schemas = objectStore?.availableSchemas
	if (!Array.isArray(schemas)) return null

	return (
		schemas.find(
			(s) =>
				String(s.id) === String(id)
				|| String(s.uuid) === String(id)
				|| String(s.slug) === String(id),
		) || null
	)
}
