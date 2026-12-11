/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The publication window of an object of any schema: which of its properties hold the publication (P) and depublication (D) date, where it stands between them, and what publishing or depublishing it writes.
 *
 *   Concept     P not set and D not in the past
 *   Scheduled   P > now
 *   Published   P ≤ now and (D not set or D > now)
 *   Depublished D set and D ≤ now, whatever P is
 *
 * Dates compare as moments, as the server and the read rules do: a date without a time is its first moment, UTC. A date that cannot be read counts as not set.
 *
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
 */

import { resolveSchema } from './schemaHelpers.js'

/** The property names each date may have, the English one first. */
const FIELD_NAMES = {
	publication: ['publicationDate', 'publicatiedatum'],
	depublication: ['depublicationDate', 'depublicatiedatum'],
}

/**
 * A date value as a timestamp, or null when it is empty or cannot be read.
 *
 * @param {string|null|undefined} value The stored value.
 * @return {number|null} The moment, in milliseconds.
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
 */
function moment(value) {
	if (value === null || value === undefined || value === '') return null
	const time = Date.parse(String(value))
	return Number.isNaN(time) ? null : time
}

/**
 * The properties of an object's schema that hold its publication and depublication date, each null when the schema declares neither name.
 *
 * @param {object} obj The object.
 * @return {{publication: string|null, depublication: string|null}} The property names.
 *
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
 */
export function publicationDateFields(obj) {
	return schemaDateFields(resolveSchema(obj))
}

/**
 * The properties of a schema that hold the publication and depublication date, each null when the schema declares neither name.
 *
 * @param {?object} schema The schema, with its `properties`.
 * @return {{publication: string|null, depublication: string|null}} The property names.
 *
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
 */
export function schemaDateFields(schema) {
	const props = schema?.properties
	const declared = (names) =>
		(props && typeof props === 'object'
			? names.find((name) => Boolean(props[name]))
			: undefined) ?? null

	return {
		publication: declared(FIELD_NAMES.publication),
		depublication: declared(FIELD_NAMES.depublication),
	}
}

/**
 * Where an object stands in its publication window.
 *
 * @param {object} obj The object.
 * @param {number} now The moment to measure at, in milliseconds.
 * @param {{publication: string|null, depublication: string|null}} [fields] Its date properties.
 * @return {'concept'|'scheduled'|'published'|'depublished'} The status.
 *
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
 */
export function publicationWindowStatus(
	obj,
	now,
	fields = publicationDateFields(obj),
) {
	const published = fields.publication ? moment(obj?.[fields.publication]) : null
	const depublished = fields.depublication
		? moment(obj?.[fields.depublication])
		: null

	if (depublished !== null && depublished <= now) return 'depublished'
	if (published === null) return 'concept'
	if (published > now) return 'scheduled'
	return 'published'
}

/**
 * What depublishing an object writes, or null when it is left alone: its schema has no depublication date, or it is a concept or already depublished. A published object gets the date as its depublication date. A scheduled one gets it too when it falls after its publication date; one on or before it would leave a window that never opens, so both dates are cleared instead and the object goes back to concept.
 *
 * @param {object} obj The object.
 * @param {string} date The depublication date, YYYY-MM-DD.
 * @param {number} now The moment to measure at, in milliseconds.
 * @return {object|null} The properties to write.
 *
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
 */
export function depublishPatch(obj, date, now) {
	const fields = publicationDateFields(obj)
	if (!fields.depublication) return null

	const status = publicationWindowStatus(obj, now, fields)
	if (status === 'published') {
		return { [fields.depublication]: date }
	}
	if (status !== 'scheduled') return null

	return moment(date) > moment(obj[fields.publication])
		? { [fields.depublication]: date }
		: { [fields.publication]: null, [fields.depublication]: null }
}

/**
 * What publishing an object writes, or null when its schema has no publication date: the date as its publication date (kept as it is when `date` is null), and an empty depublication date when the schema has one.
 *
 * @param {object} obj The object.
 * @param {string|null} date The publication date, YYYY-MM-DD, or null to keep it.
 * @return {object|null} The properties to write.
 *
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
 */
export function publishPatch(obj, date) {
	const fields = publicationDateFields(obj)
	if (!fields.publication) return null

	const patch = date === null ? {} : { [fields.publication]: date }
	if (fields.depublication) {
		patch[fields.depublication] = null
	}
	return patch
}

/**
 * Whether a row offers Publish: its schema has a publication date and it is not published yet.
 *
 * @param {object} obj The row.
 * @param {number} now The moment to measure at, in milliseconds.
 * @return {boolean} True when it does.
 *
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-a-row-can-be-published-or-depublished-on-its-own-psa-005
 */
export function canPublish(obj, now) {
	const fields = publicationDateFields(obj)
	return (
		Boolean(fields.publication)
		&& publicationWindowStatus(obj, now, fields) !== 'published'
	)
}

/**
 * Whether a row offers Depublish: its schema has a depublication date and it is published or scheduled.
 *
 * @param {object} obj The row.
 * @param {number} now The moment to measure at, in milliseconds.
 * @return {boolean} True when it does.
 *
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-a-row-can-be-published-or-depublished-on-its-own-psa-005
 */
export function canDepublish(obj, now) {
	const fields = publicationDateFields(obj)
	return (
		Boolean(fields.depublication)
		&& ['published', 'scheduled'].includes(
			publicationWindowStatus(obj, now, fields),
		)
	)
}

/**
 * Today as YYYY-MM-DD, the way the mass dialogs write it.
 *
 * @return {string} Today.
 * @spec openspec/changes/publications-selection-actions/specs/publication-selection-actions/spec.md#requirement-publish-and-depublish-work-on-any-schema-with-publication-date-fields-psa-004
 */
export function todayDate() {
	return new Date().toISOString().slice(0, 10)
}
