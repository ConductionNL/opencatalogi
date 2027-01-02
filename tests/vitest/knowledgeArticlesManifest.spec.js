/**
 * SPDX-FileCopyrightText: 2026 Conduction / OpenCatalogi Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The knowledge articles list is a declarative manifest page. These tests pin
 * what it declares for an article an editor adds: the add button, the draft
 * default the form saves with, and the Draft column the list shows. The
 * browser flow needs a running Nextcloud; the declaration is what the page
 * renders from.
 *
 * @spec openspec/specs/service-catalogue-admin-screens/spec.md
 */

import { describe, expect, it } from 'vitest'
import fragment from '../../src/manifest.d/service-catalogue-admin-screens.json'

const page = fragment.pages.find((candidate) => candidate.id === 'KnowledgeArticles')
const { config } = page
const column = (key) => config.columns.find((candidate) => candidate.key === key)

describe('the knowledge articles list (SCA-003)', () => {
	it('is an index page of the knowledge article schema with its own menu entry', () => {
		expect(page.type).toBe('index')
		expect(page.route).toBe('/knowledge-articles')
		expect(config.schema).toBe('@resolve:knowledge_article_schema')

		const entry = fragment.menu.find((item) => item.id === 'KnowledgeArticlesMenu')
		expect(entry.route).toBe('KnowledgeArticles')
	})

	it('lets an editor add an article and saves it as a draft', () => {
		expect(config.addLabel).toBe('New knowledge article')
		expect(config.actionToggles.showAdd).toBe(true)
		expect(config.createDefaults).toEqual({ draft: true })
	})

	it('lists the title, whether it is a draft and when it changed', () => {
		expect(config.columns.map((candidate) => candidate.key)).toEqual([
			'title',
			'draft',
			'helpfulCount',
			'@self.updated',
		])
		expect(column('draft').label).toBe('Draft')
		expect(column('@self.updated').format).toBe('date-time')
	})
})
