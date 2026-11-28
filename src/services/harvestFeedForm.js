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
 * The stored feed's config, or an empty one.
 *
 * @param {object|null} feed The feed.
 * @return {object} The config.
 */
function configOf(feed) {
	return feed?.config && typeof feed.config === 'object' ? feed.config : {}
}

/**
 * An id as the pickers hold it: a string, or null when there is none.
 *
 * @param {string|number|null|undefined} value The stored id.
 * @return {string|null} The id.
 */
function idOrNull(value) {
	return value === null || value === undefined ? null : String(value)
}

/**
 * Trim a text field.
 *
 * @param {string|number|null|undefined} value The field.
 * @return {string} The trimmed text.
 */
function trimmed(value) {
	return String(value ?? '').trim()
}

/**
 * The form for a stored feed, or an empty form for a new one.
 *
 * @param {object|null} feed The feed, as OpenRegister serialises its source.
 * @param {string} currentUser The uid of the administrator filling in the form.
 * @return {object} The form.
 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-4.2
 */
export function feedForm(feed, currentUser) {
	const config = configOf(feed)
	return {
		type: feed?.type || DEFAULT_TYPE,
		title: feed?.title ?? '',
		sourceUrl: config.sourceUrl ?? '',
		sourceSlug: config.sourceSlug ?? '',
		targetCatalog: config.targetCatalog ?? null,
		targetSchema: idOrNull(feed?.targetSchema),
		mappingId: idOrNull(feed?.mappingId),
		schedule: feed?.schedule ?? '',
		runAs: feed?.runAs || currentUser || null,
	}
}

/**
 * The feed config a save sends: the stored config's other keys, the source
 * address or else the integriq slug, never both, and the catalogue.
 *
 * @param {object} form The form.
 * @param {object|null} feed The stored feed when editing.
 * @return {object} The config.
 */
function payloadConfig(form, feed) {
	const config = { ...configOf(feed) }
	delete config.sourceUrl
	delete config.sourceSlug
	const url = trimmed(form.sourceUrl)
	const slug = trimmed(form.sourceSlug)
	if (url !== '') {
		config.sourceUrl = url
	} else if (slug !== '') {
		config.sourceSlug = slug
	}
	config.targetCatalog = form.targetCatalog ?? null
	return config
}

/**
 * The request body a save sends.
 *
 * @param {object} form The form.
 * @param {object|null} feed The stored feed when editing, so its other config keys survive.
 * @return {object} The body for `POST` or `PUT /api/harvest/feeds`.
 * @spec openspec/changes/harvest-feed-intake/tasks.md#task-4.2
 */
export function feedPayload(form, feed = null) {
	return {
		type: form.type || DEFAULT_TYPE,
		title: trimmed(form.title),
		config: payloadConfig(form, feed),
		targetSchema: form.targetSchema ?? null,
		mappingId: form.mappingId ?? null,
		schedule: trimmed(form.schedule),
		runAs: form.runAs ?? null,
	}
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
