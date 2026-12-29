/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The harvest feed form: the form read from a stored feed, the request body
 * a save sends, and the form field a service or OpenRegister refusal names.
 */

/** The type a new feed runs when the form names none. */
export const DEFAULT_TYPE = 'opencatalogi.dcat-jsonld'

/** The conflict policies the form offers, as `ConflictPolicy::STRATEGIES` names them. */
export const CONFLICT_CHOICES = [
	'manual-review',
	'overlay',
	'shadow-local',
	'reject-on-conflict',
]

/** The policy of a feed that names none: "Ask a person". */
export const DEFAULT_CONFLICT_CHOICE = 'manual-review'

/** The collision reasons a feed can set its own policy for, as `ConflictPolicy::OVERRIDABLE_REASONS` names them. */
export const CONFLICT_REASONS = ['local-edited', 'pre-existing-claim']

/** An override that follows the default policy. */
export const SAME_AS_DEFAULT = 'default'

/** The input kind per JSON schema type; any other type is text. */
const KINDS = { array: 'list', integer: 'integer', boolean: 'boolean' }

/** The config keys the form shows as its own fields, whatever the type. */
const BASE_CONFIG_KEYS = ['sourceUrl', 'sourceSlug', 'targetCatalog']

/**
 * A stored feed's per-reason overrides, every reason present.
 *
 * @param {object|null} feed The feed, with `conflictOverrides` as the service describes it.
 * @return {object} Reason => choice id, or SAME_AS_DEFAULT.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.2
 */
export function conflictOverridesOf(feed) {
	const stored =
		feed?.conflictOverrides && typeof feed.conflictOverrides === 'object'
			? feed.conflictOverrides
			: {}
	return Object.fromEntries(
		CONFLICT_REASONS.map((reason) => [
			reason,
			CONFLICT_CHOICES.includes(stored[reason])
				? stored[reason]
				: SAME_AS_DEFAULT,
		]),
	)
}

/**
 * A stored feed's policy, "Ask a person" when it names none the form offers.
 *
 * @param {object|null} feed The feed.
 * @return {string} The choice id.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.1
 */
export function conflictPolicyOf(feed) {
	return CONFLICT_CHOICES.includes(feed?.conflictPolicy)
		? feed.conflictPolicy
		: DEFAULT_CONFLICT_CHOICE
}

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
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.1
 */
export function feedForm(feed, currentUser) {
	const config = configOf(feed)
	return {
		type: feed?.type || DEFAULT_TYPE,
		title: feed?.title ?? '',
		sourceUrl: config.sourceUrl ?? '',
		sourceSlug: config.sourceSlug ?? '',
		targetCatalog: config.targetCatalog ?? null,
		...feedRunFields(feed, currentUser),
		extraConfig: extraConfigOf(config),
	}
}

/**
 * The form fields that say where a feed lands and how it runs.
 *
 * @param {object|null} feed - The saved feed, or nothing for a new one
 * @param {string|null} currentUser - The signed-in user, the default owner of the runs
 * @return {object} The target, mapping, schedule and conflict fields
 */
function feedRunFields(feed, currentUser) {
	return {
		targetSchema: idOrNull(feed?.targetSchema),
		mappingId: idOrNull(feed?.mappingId),
		schedule: feed?.schedule ?? '',
		runAs: feed?.runAs || currentUser || null,
		conflictPolicy: conflictPolicyOf(feed),
		conflictOverrides: conflictOverridesOf(feed),
		conflictRulesForeign: feed?.conflictRulesForeign === true,
	}
}

/**
 * The feed config a save sends: the stored config's other keys, the source
 * address or else the integriq slug, never both, and the catalogue.
 *
 * @param {object} form The form.
 * @param {object|null} feed The stored feed when editing.
 * @param {Array<object>} fields The selected type's own config fields.
 * @return {object} The config.
 */
function payloadConfig(form, feed, fields) {
	const own = typeConfig(form.extraConfig, fields)
	return {
		...withoutKeys(configOf(feed), [
			...BASE_CONFIG_KEYS,
			...fields.map((field) => field.key),
		]),
		...own,
		...sourceConfig(form),
		targetCatalog: form.targetCatalog ?? null,
	}
}

/**
 * The source the form names: its url, else its slug, else nothing.
 *
 * @param {object} form - The feed form
 * @return {{sourceUrl?: string, sourceSlug?: string}} The source setting
 */
function sourceConfig(form) {
	const url = trimmed(form.sourceUrl)
	const slug = trimmed(form.sourceSlug)
	if (url !== '') {
		return { sourceUrl: url }
	}
	if (slug !== '') {
		return { sourceSlug: slug }
	}
	return {}
}

/**
 * A copy of an object without some keys.
 *
 * @param {object} source The object.
 * @param {Array<string>} keys The keys to leave out.
 * @return {object} The copy.
 */
function withoutKeys(source, keys) {
	return Object.fromEntries(
		Object.entries(source).filter(([key]) => !keys.includes(key)),
	)
}

/**
 * The request body a save sends.
 *
 * @param {object} form The form.
 * @param {object|null} feed The stored feed when editing, so its other config keys survive.
 * @param {Array<object>} fields The selected type's own config fields, from `typeConfigFields()`.
 * @return {object} The body for `POST` or `PUT /api/harvest/feeds`.
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.1
 */
export function feedPayload(form, feed = null, fields = []) {
	return {
		type: form.type || DEFAULT_TYPE,
		title: trimmed(form.title),
		config: payloadConfig(form, feed, fields),
		targetSchema: form.targetSchema ?? null,
		mappingId: form.mappingId ?? null,
		schedule: trimmed(form.schedule),
		runAs: form.runAs ?? null,
		...conflictPayload(form),
	}
}

/**
 * The conflict fields a save sends: the policy, and the overrides unless the
 * stored table was set in OpenRegister, which the form leaves untouched.
 *
 * @param {object} form The form.
 * @return {object} `conflictPolicy`, and `conflictOverrides` when the form owns the table.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.1
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.2
 */
export function conflictPayload(form) {
	const fields = { conflictPolicy: form.conflictPolicy || DEFAULT_CONFLICT_CHOICE }
	if (form.conflictRulesForeign !== true) {
		fields.conflictOverrides = {
			...conflictOverridesOf({ conflictOverrides: form.conflictOverrides }),
		}
	}
	return fields
}

/** Source fields a refusal can name that the form shows under another field. */
const ALIASES = {
	config: 'sourceUrl',
	conflictRules: 'conflictOverrides',
	conflictStrategy: 'conflictPolicy',
}

/** The form fields a refusal can name directly. */
const KNOWN_FIELDS = [
	'conflictPolicy',
	'conflictOverrides',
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

/**
 * The form field a refusal names, so the modal shows it there. OpenRegister
 * and the service name fields by their source property; the config keys are
 * named bare or under `config`.
 *
 * @param {string|null|undefined} field The field the refusal names.
 * @return {string|null} The form field, or null when the refusal names none the form has.
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-1.2
 */
export function refusedField(field) {
	if (!field) {
		return null
	}
	const bare = String(field).replace(/^config[./]/, '')
	if (KNOWN_FIELDS.includes(bare)) {
		return bare
	}
	return ALIASES[bare] ?? null
}

/**
 * The schemas of one catalogue as options, labelled from OpenRegister's schemas.
 *
 * @param {object|null} catalog The catalogue, with its `schemas` ids.
 * @param {Array<object>} schemas OpenRegister's schemas.
 * @return {Array<{id: string, label: string}>} The options.
 * @spec openspec/changes/archive/2026-11-29-harvest-feed-intake/tasks.md#task-4.2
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

/**
 * A stored config's keys beyond the address, the slug and the catalogue, as
 * the type fields edit them: a list as comma-separated text, a switch as
 * its boolean.
 *
 * @param {object} config The stored config.
 * @return {object} Key => text or boolean.
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.3
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
 */
export function extraConfigOf(config) {
	const extra = {}
	for (const [key, value] of Object.entries(config ?? {})) {
		if (!BASE_CONFIG_KEYS.includes(key)) {
			extra[key] = Array.isArray(value)
				? value.join(', ')
				: typeof value === 'boolean'
					? value
					: String(value ?? '')
		}
	}
	return extra
}

/**
 * The kind of input a config property gets.
 *
 * @param {object} property The JSON schema property.
 * @return {'enum'|'list'|'integer'|'boolean'|'text'} The kind.
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
 */
function kindOf(property) {
	if (Array.isArray(property?.enum)) {
		return 'enum'
	}
	return KINDS[property?.type] ?? 'text'
}

/**
 * The selected type's own config fields, read from the config schema
 * OpenRegister lists for it, without the address, slug and catalogue the
 * form always shows.
 *
 * @param {object|null} type The type, as `GET /api/sources/types` lists it.
 * @return {Array<{key: string, kind: string, title: string, description: string, options: Array<string>, default: (boolean|string|number|undefined)}>} The fields.
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.3
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
 */
export function typeConfigFields(type) {
	const properties = type?.configSchema?.properties ?? {}
	return Object.entries(properties)
		.filter(([key]) => !BASE_CONFIG_KEYS.includes(key))
		.map(([key, property]) => ({
			key,
			kind: kindOf(property),
			title: String(property?.title || key),
			description: String(property?.description || ''),
			options: Array.isArray(property?.enum) ? property.enum.map(String) : [],
			default: property?.default,
		}))
}

/**
 * Whether the type reads from an integriq source slug as well as an address.
 *
 * @param {object|null} type The type.
 * @return {boolean} True when its config schema names `sourceSlug`.
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.3
 */
export function typeTakesSlug(type) {
	return Boolean(type?.configSchema?.properties?.sourceSlug)
}

/**
 * The type fields' values as the config stores them: a list split on commas,
 * a switch as its boolean once it was set, an empty field left out.
 *
 * @param {object} extra Key => text, as the form holds it.
 * @param {Array<object>} fields The type's own config fields.
 * @return {object} Key => value.
 * @spec openspec/changes/harvest-protocol-plugins/tasks.md#task-2.3
 * @spec openspec/changes/archive/2026-11-29-harvest-observability/tasks.md#task-1.2
 */
export function typeConfig(extra, fields) {
	const config = {}
	for (const field of fields ?? []) {
		Object.assign(config, configEntry(extra, field))
	}
	return config
}

/**
 * The config entry one type-specific field contributes: its value when the form holds one, else nothing.
 *
 * @param {object} extra - The extra config of the form
 * @param {{key: string, kind: string}} field - The field
 * @return {object} A one-entry object, or an empty one
 */
function configEntry(extra, field) {
	if (field.kind === 'boolean') {
		return typeof extra?.[field.key] === 'boolean'
			? { [field.key]: extra[field.key] }
			: {}
	}
	const text = trimmed(extra?.[field.key])
	return text === '' ? {} : { [field.key]: storedValue(field.kind, text) }
}

/**
 * A field's text as the config stores it: a list split on commas, a whole
 * number as a number when it reads as one.
 *
 * @param {string} kind The field's kind.
 * @param {string} text The trimmed text.
 * @return {string|number|Array<string>} The value.
 * @spec openspec/changes/archive/2026-11-28-woo-obligation-overview/tasks.md#task-1.2
 */
function storedValue(kind, text) {
	if (kind === 'list') {
		return text
			.split(',')
			.map((item) => item.trim())
			.filter(Boolean)
	}
	if (kind === 'integer' && /^\d+$/.test(text)) {
		return Number(text)
	}
	return text
}
