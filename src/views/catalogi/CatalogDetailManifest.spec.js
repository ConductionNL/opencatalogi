/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The catalog detail page is manifest configuration: a detail page on the
 * catalog schema that still offers every function of the old custom view.
 *
 * @spec openspec/changes/declarative-pages-catalog-detail/specs/catalogs/spec.md#requirement-the-catalog-detail-page-is-manifest-configuration-cat-mf-001
 */

import { readFileSync } from 'fs'
import { join } from 'path'
import manifest from '../../manifest.json'

// The registry module mounts the whole component library, so its wiring is
// read from source; the handler itself is tested in catalogDetailActions.spec.js.
const registrySource = readFileSync(join(__dirname, '../../registry.js'), 'utf8')
const mainSource = readFileSync(join(__dirname, '../../main.js'), 'utf8')

const page = manifest.pages.find((entry) => entry.id === 'CatalogDetail')
const config = page.config
const widget = (id) => config.widgets.find((entry) => entry.id === id)
const action = (id) => config.headerActions.find((entry) => entry.id === id)
const includes = (id) => widget(id).content.include

describe('CatalogDetail page', () => {
	it('is a detail page on the catalog schema, not a custom view', () => {
		expect(page.route).toBe('/catalogi/:id')
		expect(page.type).toBe('detail')
		expect(page.component).toBeUndefined()
		expect(config.register).toBe('@resolve:catalog_register')
		expect(config.schema).toBe('@resolve:catalog_schema')
		expect(config.idParam).toBe('@route.id')
		expect(
			manifest.pages.some(
				(entry) => entry.component === 'CatalogDetailPageView',
			),
		).toBe(false)
		expect(registrySource).not.toContain('CatalogDetailPageView')
	})

	it('shows a header strip and declared sidebar tabs', () => {
		expect(config.headerFields.map((field) => field.key)).toEqual([
			'slug',
			'status',
			'listed',
		])
		expect(config.sidebar.tabs.map((tab) => tab.id)).toEqual(['audit'])
	})

	it('keeps Back and View publications as links', () => {
		expect(action('back').href).toBe('/apps/opencatalogi/catalogi')
		expect(action('view-publications').href).toBe(
			'/apps/opencatalogi/publications/@object.slug',
		)
	})

	it('offers Edit to administrators only, through a registered handler', () => {
		expect(action('edit-catalog')).toMatchObject({
			type: 'handler',
			handler: 'editCatalog',
			adminOnly: true,
		})
		expect(registrySource).toContain('...createCatalogDetailHandlers({')
	})

	it('shows the metadata, configuration and description of the old page', () => {
		expect(includes('catalog-data')).toEqual(
			expect.arrayContaining(['title', 'summary', 'slug', 'status', 'listed']),
		)
		expect(includes('catalog-configuration')).toEqual([
			'registers',
			'schemas',
			'hasWooSitemap',
			'hasOoapi',
		])
		expect(includes('catalog-description')).toEqual(['description'])
	})

	it('shows the Feed consumers widget to administrators only', () => {
		expect(widget('catalog-feed-consumers')).toMatchObject({
			type: 'catalog-feed-consumers',
			visibleWhen: { readerGroups: ['admin'] },
		})
		expect(mainSource).toContain(
			"registerDashboardWidget('catalog-feed-consumers', {",
		)
	})

	it('places every declared widget in the layout', () => {
		const placed = config.layout.map((cell) => cell.widgetId).sort()
		expect(placed).toEqual(config.widgets.map((entry) => entry.id).sort())
	})

	it('sends an unknown or hidden catalog back to the catalog list', () => {
		expect(config.notFoundRoute).toBe('Catalogs')
		expect(manifest.pages.some((entry) => entry.id === 'Catalogs')).toBe(true)
	})
})
