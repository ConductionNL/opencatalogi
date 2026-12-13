/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The organisations the publication form offers in its Organisation picker:
 * the ones the user is a member of, or every organisation for an
 * administrator (REQ-SHO-102). The rights of a publication follow the
 * organisation it names, so offering one the user does not belong to would
 * only lead to a refused save.
 */

import { getRequestToken } from '@nextcloud/auth'
import { generateUrl } from '@nextcloud/router'

/** The most organisations one search page answers with (OpenRegister's cap). */
const PAGE = 100

/**
 * The picker options of a list of OpenRegister organisations: id is the
 * organisation's uuid (what `publication.organization` stores), label its
 * name. Rows without a uuid are left out; the list is sorted by label.
 *
 * @param {Array<object>|undefined} organisations The organisations.
 * @return {Array<{id: string, label: string}>} The options.
 * @spec openspec/changes/archive/2026-12-07-publications-reference-the-shared-organisation/tasks.md#task-6.2
 */
export function organisationOptions(organisations) {
	const seen = new Set()
	const options = []
	for (const organisation of Array.isArray(organisations) ? organisations : []) {
		const id = String(organisation?.uuid ?? organisation?.id ?? '')
		if (id === '' || seen.has(id)) continue
		seen.add(id)
		options.push({ id, label: String(organisation?.name || id) })
	}
	return options.sort((a, b) => a.label.localeCompare(b.label))
}

/**
 * The JSON answer of one OpenRegister organisations route.
 *
 * @param {string} path The route path, query included.
 * @return {Promise<object>} The answer.
 */
async function getJson(path) {
	const response = await fetch(generateUrl(path), {
		headers: {
			Accept: 'application/json',
			requesttoken: getRequestToken() || '',
		},
	})
	if (!response.ok) {
		throw new Error(`HTTP ${response.status}`)
	}
	return response.json()
}

/**
 * Every organisation, page by page, for an administrator.
 *
 * @return {Promise<Array<object>>} The organisations.
 */
async function allOrganisations() {
	const all = []
	for (let offset = 0; ; offset += PAGE) {
		const data = await getJson(
			`/apps/openregister/api/organisations/search?_limit=${PAGE}&_offset=${offset}`,
		)
		const page = Array.isArray(data?.organisations) ? data.organisations : []
		all.push(...page)
		if (page.length < PAGE) return all
	}
}

/**
 * The organisations the publication form offers: the user's own, or all of
 * them for an administrator. A failed read offers none rather than all.
 *
 * @param {boolean} isAdmin Whether the user is an administrator.
 * @return {Promise<Array<{id: string, label: string}>>} The options.
 * @spec openspec/changes/archive/2026-12-07-publications-reference-the-shared-organisation/tasks.md#task-6.2
 */
export async function fetchPublicationOrganisations(isAdmin) {
	try {
		if (isAdmin) {
			return organisationOptions(await allOrganisations())
		}
		const data = await getJson('/apps/openregister/api/organisations')
		return organisationOptions(data?.results)
	} catch {
		return []
	}
}
