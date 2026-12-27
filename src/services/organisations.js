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
	if (reference === null || reference === undefined || reference === '') {
		return null
	}
	const wanted = String(reference)
	return (
		list.find(
			(organisation) =>
				organisationKey(organisation) === wanted
				|| String(organisation?.id ?? '') === wanted,
		) ?? null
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
 * @param {{force?: boolean}} options Whether to read again.
 * @return {Promise<Array<object>>} The organisations.
 * @spec openspec/changes/organisations-from-openregister/specs/catalogs/spec.md#requirement-a-catalog-names-its-organisation-from-openregister
 */
export async function fetchOrganisations({ force = false } = {}) {
	if (state.loaded && !force) {
		return state.list
	}
	if (pending === null) {
		pending = axios
			.get(generateUrl(SEARCH), { params: { _limit: PAGE } })
			.then(({ data }) => {
				state.list = Array.isArray(data?.organisations)
					? data.organisations
					: []
			})
			.catch(() => {
				state.list = []
			})
			.finally(() => {
				state.loaded = true
				pending = null
			})
	}
	await pending
	return state.list
}
