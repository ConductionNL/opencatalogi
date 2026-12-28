/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The organisations a catalog may belong to, read from OpenRegister's
 * Organisation API instead of opencatalogi's own `organization` schema
 * (openregister consolidate-organisation-on-or, task 5.2). A catalog keeps
 * the organisation's uuid in `organization`; adopting the organisation into
 * OpenRegister preserves that uuid, so the stored reference keeps resolving.
 *
 * @spec openspec/changes/organisations-from-openregister/specs/catalogs/spec.md#requirement-a-catalog-names-its-organisation-from-openregister
 */

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { reactive } from 'vue'

const SEARCH = '/apps/openregister/api/organisations/search'

/** The largest page the Organisation API answers. */
const PAGE = 100

const state = reactive({ list: [], loaded: false })
let pending = null

/**
 * The key a catalog stores for an organisation: its uuid, else its id.
 *
 * @param {object} organisation An organisation from OpenRegister.
 * @return {string} The key, '' when it has none.
 * @spec openspec/changes/organisations-from-openregister/specs/catalogs/spec.md#requirement-a-catalog-names-its-organisation-from-openregister
 */
export function organisationKey(organisation) {
	const key = organisation?.uuid ?? organisation?.id ?? ''
	return String(key)
}

/**
 * The organisation a stored reference names, matched on uuid or id as strings.
 *
 * @param {Array<object>} list The organisations.
 * @param {string|number|null} reference The catalog's `organization`.
 * @return {object|null} The organisation, or null when none matches.
 * @spec openspec/changes/organisations-from-openregister/specs/catalogs/spec.md#requirement-a-catalog-names-its-organisation-from-openregister
 */
export function findOrganisation(list, reference) {
	const wanted = String(reference ?? '')
	if (wanted === '') {
		return null
	}
	return list.find((organisation) => isNamedBy(organisation, wanted)) ?? null
}

/**
 * Whether a stored reference names this organisation, by its uuid or its id.
 *
 * @param {object} organisation An organisation from OpenRegister.
 * @param {string} wanted The reference, as a string.
 * @return {boolean} True when it names it.
 * @spec openspec/changes/organisations-from-openregister/specs/catalogs/spec.md#requirement-a-catalog-names-its-organisation-from-openregister
 */
function isNamedBy(organisation, wanted) {
	return (
		organisationKey(organisation) === wanted
		|| String(organisation?.id ?? '') === wanted
	)
}

/**
 * A select option for an organisation: its uuid and its name.
 *
 * @param {object} organisation An organisation from OpenRegister.
 * @return {{id: string, label: string}} The option.
 * @spec openspec/changes/organisations-from-openregister/specs/catalogs/spec.md#requirement-a-catalog-names-its-organisation-from-openregister
 */
export function organisationOption(organisation) {
	return {
		id: organisationKey(organisation),
		label: organisation?.name || organisationKey(organisation),
	}
}

/**
 * The organisations read so far; reactive, empty until fetchOrganisations() answered.
 *
 * @return {Array<object>} The organisations.
 * @spec openspec/changes/organisations-from-openregister/specs/catalogs/spec.md#requirement-a-catalog-names-its-organisation-from-openregister
 */
export function organisations() {
	return state.list
}

/**
 * Read the organisations from OpenRegister, once per page load unless forced.
 * A failed read leaves the list empty, so a catalog shows no organisation
 * rather than a stale one.
 *
 * @param {{force?: boolean}} [options] Whether to read again.
 * @return {Promise<Array<object>>} The organisations.
 * @spec openspec/changes/organisations-from-openregister/specs/catalogs/spec.md#requirement-a-catalog-names-its-organisation-from-openregister
 */
export async function fetchOrganisations(options = {}) {
	if (state.loaded && options.force !== true) {
		return state.list
	}
	await sharedRead()
	return state.list
}

/**
 * The read in flight, started when none is: callers that ask at the same time share one request.
 *
 * @return {Promise<void>} Settles once the list is stored.
 * @spec openspec/changes/organisations-from-openregister/specs/catalogs/spec.md#requirement-a-catalog-names-its-organisation-from-openregister
 */
function sharedRead() {
	pending ??= readOrganisations().then((list) => {
		state.list = list
		state.loaded = true
		pending = null
	})
	return pending
}

/**
 * One page of the Organisation API: its organisations, or null when it fails or answers no list.
 *
 * @param {number} offset The first organisation of the page.
 * @return {Promise<Array<object>|null>} The page, or null.
 * @spec openspec/changes/organisations-from-openregister/specs/catalogs/spec.md#requirement-a-catalog-names-its-organisation-from-openregister
 */
function readPage(offset) {
	return axios
		.get(generateUrl(SEARCH), { params: { _limit: PAGE, _offset: offset } })
		.then(({ data }) =>
			Array.isArray(data?.organisations) ? data.organisations : null,
		)
		.catch(() => null)
}

/**
 * Read every page of the Organisation API until one is short: the API caps a
 * page at 100, so a single read would miss the 101st organisation. A page that
 * fails ends the read and keeps what was read before it.
 *
 * @return {Promise<Array<object>>} The organisations.
 * @spec openspec/changes/organisations-from-openregister/specs/catalogs/spec.md#requirement-a-catalog-names-its-organisation-from-openregister
 */
async function readOrganisations() {
	const all = []
	for (let offset = 0; ; offset += PAGE) {
		const page = await readPage(offset)
		if (page === null) {
			break
		}
		all.push(...page)
		if (page.length < PAGE) {
			break
		}
	}
	return all
}
