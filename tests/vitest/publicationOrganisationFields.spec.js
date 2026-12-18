/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The publication page names the publisher and the responsible organisation
 * apart (publications-name-their-responsible-organisation, REQ-PRO-001): the
 * Publication Data widget includes `organization` and `responsibleOrganization`,
 * and both are organisation references the shipped schema declares, so the
 * widget shows each by its organisation's name.
 *
 * @spec openspec/changes/archive/2026-11-29-publications-name-their-responsible-organisation/tasks.md#task-1.3
 */

import * as fs from 'fs'
import * as path from 'path'
import { describe, expect, it } from 'vitest'

const ROOT = path.resolve(__dirname, '../..')
const readJson = (file) => JSON.parse(fs.readFileSync(file, 'utf8'))

/**
 * Every Data widget with id pub-data in the manifest.
 *
 * @param {object} node A manifest node.
 * @param {Array<object>} found The widgets found so far.
 * @return {Array<object>} The widgets.
 */
function dataWidgets(node, found = []) {
	if (Array.isArray(node)) {
		node.forEach((child) => dataWidgets(child, found))
	} else if (node && typeof node === 'object') {
		if (node.id === 'pub-data' && node.type === 'data') {
			found.push(node)
		}
		Object.values(node).forEach((child) => dataWidgets(child, found))
	}
	return found
}

describe('the publication page names both organisations', () => {
	const [widget] = dataWidgets(readJson(path.join(ROOT, 'src/manifest.json')))
	const include = widget.content.include

	it('includes the publisher and the responsible organisation', () => {
		expect(include).toContain('organization')
		expect(include).toContain('responsibleOrganization')
	})

	it('names properties the schema declares as organisation references', () => {
		const base = readJson(
			path.join(ROOT, 'lib/Settings/publication_register.json'),
		)
		const fragment = readJson(
			path.join(
				ROOT,
				'lib/Settings/register.d/publications-name-their-responsible-organisation.json',
			),
		)
		const organization =
			base.components.schemas.publication.properties.organization
		const responsible =
			fragment.components.schemas.publication.properties
				.responsibleOrganization

		expect(organization.$ref).toBe('nc-organisation')
		expect(responsible.$ref).toBe('nc-organisation')
	})
})
