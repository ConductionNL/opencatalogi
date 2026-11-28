/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The harvest feed form: the form read from a stored feed, the request body
 * a save sends, and the form field a service or OpenRegister refusal names.
 */

/** The type a new feed runs when the form names none. */
export const DEFAULT_TYPE = 'opencatalogi.dcat-jsonld'

/**
 * The form for a stored feed, or an empty form for a new one.
 *
 * @param {object|null} feed The feed, as OpenRegister serialises its source.
 * @param {string} currentUser The uid of the administrator filling in the form.
 * @return {object} The form.
 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-4.2
 */
export function feedForm(feed, currentUser) {
	const config = feed?.config && typeof feed.config === 'object' ? feed.config : {}
	return {
		type: feed?.type || DEFAULT_TYPE,
		title: feed?.title ?? '',
		sourceUrl: config.sourceUrl ?? '',
		sourceSlug: config.sourceSlug ?? '',
		targetCatalog: config.targetCatalog ?? null,
		targetSchema:
			feed?.targetSchema !== null && feed?.targetSchema !== undefined
				? String(feed.targetSchema)
				: null,
		mappingId:
			feed?.mappingId !== null && feed?.mappingId !== undefined
				? String(feed.mappingId)
				: null,
		schedule: feed?.schedule ?? '',
		runAs: feed?.runAs || currentUser || null,
	}
}

/**
 * The request body a save sends: the source address or the integriq slug,
 * never both, and the stored config's other keys kept.
 *
 * @param {object} form The form.
 * @param {object|null} feed The stored feed when editing, so its other config keys survive.
 * @return {object} The body for `POST` or `PUT /api/harvest/feeds`.
 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-4.2
 */
export function feedPayload(form, feed = null) {
	const config = {
		...(feed?.config && typeof feed.config === 'object' ? feed.config : {}),
	}
	delete config.sourceUrl
	delete config.sourceSlug
	const url = String(form.sourceUrl ?? '').trim()
	const slug = String(form.sourceSlug ?? '').trim()
	if (url !== '') {
		config.sourceUrl = url
	} else if (slug !== '') {
		config.sourceSlug = slug
	}
	config.targetCatalog = form.targetCatalog ?? null

	const body = {
		type: form.type || DEFAULT_TYPE,
		title: String(form.title ?? '').trim(),
		config,
		targetSchema: form.targetSchema ?? null,
		mappingId: form.mappingId ?? null,
		schedule: String(form.schedule ?? '').trim(),
		runAs: form.runAs ?? null,
	}
	return body
}

/**
 * The form field a refusal names, so the modal shows it there. OpenRegister
 * and the service name fields by their source property; the config keys are
 * named bare or under `config`.
 *
 * @param {string|null|undefined} field The field the refusal names.
 * @return {string|null} The form field, or null when the refusal names none the form has.
 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-4.2
 */
export function refusedField(field) {
	if (!field) {
		return null
	}
	const bare = String(field).replace(/^config[./]/, '')
	const known = [
		'type',
		'title',
		'sourceUrl',
		'sourceSlug',
		'targetCatalog',
		'targetSchema',
		'mappingId',
		'schedule',
		'runAs',
	]
	if (known.includes(bare)) {
		return bare
	}
	if (bare === 'config') {
		return 'sourceUrl'
	}
	return null
}

/**
 * The schemas of one catalogue as options, labelled from OpenRegister's schemas.
 *
 * @param {object|null} catalog The catalogue, with its `schemas` ids.
 * @param {Array<object>} schemas OpenRegister's schemas.
 * @return {Array<{id: string, label: string}>} The options.
 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-4.2
 */
export function schemaOptions(catalog, schemas) {
	const ids = (Array.isArray(catalog?.schemas) ? catalog.schemas : []).map(
		(schema) =>
			String(
				typeof schema === 'object' && schema !== null ? schema.id : schema,
			),
	)
	return ids.map((id) => {
		const schema = (schemas ?? []).find(
			(candidate) => String(candidate.id) === id,
		)
		return { id, label: schema?.title || schema?.slug || id }
	})
}
