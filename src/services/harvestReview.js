/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The harvest review queue (boards OcReviewHarvest and OcHarvestConflict).
 * Every list and every decision is OpenRegister's: this module reads the
 * conflict sync records of this app's sources and sends the resolutions to
 * OpenRegister's resolve routes. It stores nothing itself (REQ-HCP-003).
 */

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

/** The application this app's harvest sources belong to. */
export const APPLICATION = 'opencatalogi'

/** OpenRegister's resolution actions, by what the person chooses. */
export const ACTIONS = {
	keep: 'keep-local',
	harvested: 'use-harvested',
	merge: 'merge',
	drop: 'discard',
}

/** The actions offered for a selection; merge is decided one conflict at a time. */
export const BULK_ACTIONS = [ACTIONS.keep, ACTIONS.harvested, ACTIONS.drop]

/** A field choice in a merge. */
export const SIDES = { ours: 'local', harvested: 'harvested' }

const SOURCES = '/apps/openregister/api/sources'

/**
 * The list in an OpenRegister answer, whether wrapped in `results` or not.
 *
 * @param {unknown} data The answer body.
 * @return {Array} The list, empty when there is none.
 */
function listOf(data) {
	if (Array.isArray(data?.results)) {
		return data.results
	}
	return Array.isArray(data) ? data : []
}

/**
 * This app's sources out of OpenRegister's source list.
 *
 * @param {Array<object>} sources Every source the caller may read.
 * @return {Array<object>} The OpenCatalogi sources.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.1
 */
export function reviewSources(sources) {
	return (sources ?? []).filter((source) => source?.application === APPLICATION)
}

/**
 * Read this app's sources. OpenRegister scopes the list to the caller's organisation.
 *
 * @return {Promise<Array<object>>} The sources.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.1
 */
export async function fetchReviewSources() {
	const { data } = await axios.get(generateUrl(SOURCES), {
		params: { application: APPLICATION, _limit: 500 },
	})
	return reviewSources(listOf(data))
}

/**
 * Read a source's conflicts. OpenRegister lists only those on objects the caller may update.
 *
 * @param {string|number} sourceId The source.
 * @return {Promise<Array<object>>} The conflict records, each with `mappedData`.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.1
 */
export async function fetchConflicts(sourceId) {
	const { data } = await axios.get(
		generateUrl(SOURCES + '/{id}/sync-records', { id: sourceId }),
		{ params: { status: 'conflict' } },
	)
	return listOf(data)
}

/**
 * Read the local publication a conflict collides with.
 *
 * @param {object} source The source, with `targetRegister` and `targetSchema`.
 * @param {string} uuid The object's uuid.
 * @return {Promise<object|null>} The object, or null when it cannot be read.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.1
 */
export async function fetchLocalObject(source, uuid) {
	if (!uuid || !source?.targetRegister || !source?.targetSchema) {
		return null
	}
	try {
		const { data } = await axios.get(localObjectUrl(source, uuid))
		return data ?? null
	} catch {
		return null
	}
}

/**
 * The url of one local object in the source's target register and schema.
 *
 * @param {object} source - The source, with its target register and schema
 * @param {string} uuid - The object's uuid
 * @return {string} The url
 */
function localObjectUrl(source, uuid) {
	return generateUrl('/apps/openregister/api/objects/{register}/{schema}/{id}', {
		register: source.targetRegister,
		schema: source.targetSchema,
		id: uuid,
	})
}

/**
 * Read the catalogue slugs, so a row can link to its publication.
 *
 * @return {Promise<Map<string, string>>} Slug per catalogue id; empty when the list cannot be read.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.1
 */
export async function fetchCatalogSlugs() {
	try {
		const { data } = await axios.get(
			generateUrl('/apps/opencatalogi/api/catalogi'),
			{ params: { _limit: 100 } },
		)
		return new Map(
			listOf(data)
				.filter((catalog) => catalog?.id !== undefined && catalog?.slug)
				.map((catalog) => [String(catalog.id), String(catalog.slug)]),
		)
	} catch {
		return new Map()
	}
}

/**
 * The title a harvested dataset carries, as far as the record tells.
 *
 * @param {object} record The sync record.
 * @return {string} The title, else the external id.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.1
 */
export function datasetTitleOf(record) {
	const mapped = record?.mappedData
	if (mapped && typeof mapped.title === 'string' && mapped.title !== '') {
		return mapped.title
	}
	return rawTitleOf(record?.rawData) ?? String(record?.externalId ?? '')
}

/**
 * The title in a record's raw data, under the keys feeds use, or null when there is none.
 *
 * @param {object|undefined} raw - The raw data of the record
 * @return {string|null} The title
 */
function rawTitleOf(raw) {
	for (const key of ['title', 'dct:title', 'http://purl.org/dc/terms/title']) {
		const value = raw?.[key]
		if (typeof value === 'string' && value !== '') {
			return value
		}
		if (typeof value?.['@value'] === 'string') {
			return value['@value']
		}
	}
	return null
}

/**
 * The route to a publication, when its catalogue's slug is known.
 *
 * @param {object} source The source; its `config.targetCatalog` names the catalogue.
 * @param {string} uuid The publication.
 * @param {Map<string, string>} slugs Slug per catalogue id.
 * @return {object|null} The route, or null.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.1
 */
export function publicationRoute(source, uuid, slugs) {
	const catalog = source?.config?.targetCatalog
	const slug =
		catalog === undefined || catalog === null
			? undefined
			: slugs?.get(String(catalog))
	if (!slug || !uuid) {
		return null
	}
	return {
		name: 'PublicationDetail',
		params: { catalogSlug: slug, id: String(uuid) },
	}
}

/**
 * A row's title: the local publication's title, else the harvested dataset's.
 *
 * @param {object|null} local The local object, or null.
 * @param {string} dataset The dataset title.
 * @return {string} The title.
 */
function rowTitle(local, dataset) {
	return local && typeof local.title === 'string' && local.title !== ''
		? local.title
		: dataset
}

/**
 * One table row per conflict, over every source: the records exactly as the routes return them.
 *
 * @param {Array<object>} sources The sources.
 * @param {Map<string, Array<object>>} conflicts Conflict records per source id.
 * @param {Map<string, object|null>} locals The local object per uuid.
 * @param {Map<string, string>} slugs Slug per catalogue id.
 * @return {Array<object>} The rows.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.1
 */
export function reviewRows(sources, conflicts, locals, slugs) {
	const rows = []
	for (const source of sources) {
		for (const record of conflicts.get(String(source.id)) ?? []) {
			rows.push(reviewRow({ source, record }, { locals, slugs }))
		}
	}
	return rows
}

/**
 * One row of the review list: a conflicting record with its source and local object.
 *
 * @param {{source: object, record: object}} entry - The feed and the conflicting record that came from it
 * @param {{locals: Map<string, object>, slugs: object}} lookups - The local objects by uuid and the catalog slugs, for the publication route
 * @return {object} The row
 */
function reviewRow({ source, record }, { locals, slugs }) {
	const local = record.objectUuid ? (locals.get(record.objectUuid) ?? null) : null
	const dataset = datasetTitleOf(record)
	return {
		...rowIdentity(source, record),
		title: rowTitle(local, dataset),
		dataset,
		route: publicationRoute(source, record.objectUuid, slugs),
		record,
		source,
		local,
	}
}

/**
 * The fields of a review row that come from the source and the record alone.
 *
 * @param {object} source - The feed the record came from
 * @param {object} record - The conflicting record
 * @return {object} The key, ids, feed name, reason and date
 */
function rowIdentity(source, record) {
	return {
		key: String(source.id) + ':' + String(record.id),
		sourceId: String(source.id),
		recordId: record.id,
		feed: source.title || String(source.id),
		reason: record.conflictReason ?? null,
		since: record.updated ?? record.created ?? null,
	}
}

/**
 * The properties a person never decides on: the source's protected fields, the
 * provenance properties OpenRegister sets, and object metadata.
 *
 * @param {object} source The source.
 * @return {Set<string>} The property names.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2
 */
export function hiddenFields(source) {
	const hidden = new Set(['id', 'uuid'])
	for (const field of source?.protectedFields ?? []) {
		if (typeof field === 'string' && field !== '') {
			hidden.add(field)
		}
	}
	for (const key of ['externalIdProperty', 'sourceProperty']) {
		const field = source?.provenance?.[key]
		if (typeof field === 'string' && field !== '') {
			hidden.add(field)
		}
	}
	return hidden
}

/**
 * Whether two property values are the same.
 *
 * @param {unknown} a One value.
 * @param {unknown} b The other.
 * @return {boolean} True when equal.
 */
function same(a, b) {
	const norm = (value) => (value === undefined || value === '' ? null : value)
	return JSON.stringify(norm(a)) === JSON.stringify(norm(b))
}

/**
 * The properties where the local and the harvested value differ, protected and
 * provenance properties left out.
 *
 * @param {object} record The conflict record, with `mappedData`.
 * @param {object|null} local The local object.
 * @param {object} source The source.
 * @return {Array<{name: string, ours: unknown, theirs: unknown}>} The differing properties.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2
 */
export function differingFields(record, local, source) {
	const mapped = record?.mappedData
	if (!mapped || typeof mapped !== 'object') {
		return []
	}
	const hidden = hiddenFields(source)
	return Object.keys(mapped)
		.filter(
			(name) =>
				!hidden.has(name) && !name.startsWith('@') && !name.startsWith('_'),
		)
		.filter((name) => !same(local?.[name], mapped[name]))
		.map((name) => ({ name, ours: local?.[name] ?? null, theirs: mapped[name] }))
}

/**
 * A value as text for the side-by-side view.
 *
 * @param {unknown} value The value.
 * @return {string} The text.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2
 */
export function valueText(value) {
	if (value === null || value === undefined || value === '') {
		return ''
	}
	if (
		Array.isArray(value)
		&& value.every((item) => typeof item !== 'object' || item === null)
	) {
		return value.join(', ')
	}
	return typeof value === 'object' ? JSON.stringify(value) : String(value)
}

/**
 * The merge's field choices: every differing property, ours unless the person picked harvested.
 *
 * @param {Array<{name: string}>} fields The differing properties.
 * @param {object} picks The person's choice per property name.
 * @return {object} Property => local or harvested.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2
 */
export function mergeFields(fields, picks) {
	const chosen = {}
	for (const field of fields) {
		chosen[field.name] =
			picks?.[field.name] === SIDES.harvested ? SIDES.harvested : SIDES.ours
	}
	return chosen
}

/**
 * The text of a refused resolution.
 *
 * @param {object} error The axios error.
 * @param {function(string, string): string} t The translate function.
 * @return {string} The message.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2
 */
export function refusalMessage(error, t) {
	const status = error?.response?.status
	if (status === 403) {
		return t('opencatalogi', 'You may not change this publication')
	}
	if (status === 409) {
		return t('opencatalogi', 'This conflict was already decided')
	}
	const said = error?.response?.data?.error
	return typeof said === 'string' && said !== ''
		? said
		: t('opencatalogi', 'The decision could not be saved')
}

/**
 * Resolve one conflict through OpenRegister's resolve route.
 *
 * @param {string|number} sourceId The source.
 * @param {string|number} recordId The sync record.
 * @param {string} action One of ACTIONS.
 * @param {object} [fields] A merge's field choices.
 * @return {Promise<object>} The settled record.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.2
 */
export async function resolveConflict(sourceId, recordId, action, fields) {
	const body = action === ACTIONS.merge ? { action, fields } : { action }
	const { data } = await axios.post(resolveUrl(sourceId, recordId), body)
	return data
}

/**
 * OpenRegister's resolve route of one sync record.
 *
 * @param {string|number} sourceId The source.
 * @param {string|number} recordId The sync record.
 * @return {string} The URL.
 */
function resolveUrl(sourceId, recordId) {
	return generateUrl(SOURCES + '/{id}/sync-records/{recordId}/resolve', {
		id: sourceId,
		recordId,
	})
}

/**
 * The bulk requests for a selection: one per source, each a list of {recordId, action}.
 *
 * @param {Array<object>} rows The selected rows.
 * @param {string} action One of BULK_ACTIONS.
 * @return {Map<string, Array<{recordId: (string|number), action: string}>>} Resolutions per source id.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.3
 */
export function bulkResolutions(rows, action) {
	if (!BULK_ACTIONS.includes(action)) {
		throw new Error('A merge is decided one conflict at a time')
	}
	const bySource = new Map()
	for (const row of rows) {
		if (!bySource.has(row.sourceId)) {
			bySource.set(row.sourceId, [])
		}
		bySource.get(row.sourceId).push({ recordId: row.recordId, action })
	}
	return bySource
}

/**
 * Split a bulk answer into the settled keys and the failures with their reason.
 *
 * @param {string} sourceId The source the answer is for.
 * @param {Array<{recordId: (string|number), status: number, error?: string}>} results OpenRegister's per-item results.
 * @return {{settled: Array<string>, failed: Array<{key: string, error: string}>}} The outcome.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.3
 */
export function bulkOutcome(sourceId, results) {
	const settled = []
	const failed = []
	for (const result of results ?? []) {
		const key = String(sourceId) + ':' + String(result.recordId)
		if (result.status >= 200 && result.status < 300) {
			settled.push(key)
		} else {
			failed.push({ key, error: String(result.error ?? '') })
		}
	}
	return { settled, failed }
}

/**
 * Apply one action to a selection through OpenRegister's bulk resolve route, per source.
 * A source whose whole request fails marks its items failed with that reason.
 *
 * @param {Array<object>} rows The selected rows.
 * @param {string} action One of BULK_ACTIONS.
 * @return {Promise<{settled: Array<string>, failed: Array<{key: string, error: string}>}>} The outcome.
 * @spec openspec/changes/archive/2026-11-29-harvest-conflict-policies/tasks.md#task-2.3
 */
export async function resolveSelection(rows, action) {
	const outcome = { settled: [], failed: [] }
	for (const [sourceId, resolutions] of bulkResolutions(rows, action)) {
		const part = await resolveSource(sourceId, resolutions)
		outcome.settled.push(...part.settled)
		outcome.failed.push(...part.failed)
	}
	return outcome
}

/**
 * Send one source's resolutions and sort them into settled and failed.
 *
 * @param {string} sourceId - The source id
 * @param {Array<{recordId: string}>} resolutions - The resolutions to send
 * @return {Promise<{settled: Array, failed: Array}>} What the server settled and what failed
 */
async function resolveSource(sourceId, resolutions) {
	try {
		const { data } = await axios.post(
			generateUrl(SOURCES + '/{id}/sync-records/resolve', { id: sourceId }),
			{ resolutions },
		)
		return bulkOutcome(sourceId, listOf(data))
	} catch (error) {
		return {
			settled: [],
			failed: failedResolutions({ sourceId, resolutions }, error),
		}
	}
}

/**
 * Every resolution of a source marked failed, with the server's reason when it gave one.
 *
 * @param {{sourceId: string, resolutions: Array<{recordId: string}>}} sent - The source id and the resolutions that were sent
 * @param {object} error - The failed request
 * @return {Array<{key: string, error: string}>} The failures
 */
function failedResolutions({ sourceId, resolutions }, error) {
	const said = error?.response?.data?.error
	return resolutions.map((item) => ({
		key: sourceId + ':' + String(item.recordId),
		error: typeof said === 'string' ? said : '',
	}))
}
