/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Catalogs page is manifest configuration: an index page on the catalog
 * schema that still offers every function of the old custom view.
 *
 * @spec openspec/changes/declarative-pages-catalogs/specs/catalogs/spec.md#requirement-the-catalogs-page-is-manifest-configuration-cat-mf-002
 */

import { readFileSync } from 'fs'
import { join } from 'path'
import manifest from '../../manifest.json'

// The registry module mounts the whole component library, so its wiring is
// read from source; the handlers are tested in catalogIndexActions.spec.js.
const registrySource = readFileSync(join(__dirname, '../../registry.js'), 'utf8')

const page = manifest.pages.find((entry) => entry.id === 'Catalogs')
const config = page.config
const action = (id) => config.actions.find((entry) => entry.id === id)

describe('Catalogs page', () => {
	it('is an index page on the catalog schema, not a custom view', () => {
		expect(page.route).toBe('/catalogi')
		expect(page.type).toBe('index')
		expect(page.component).toBeUndefined()
		expect(config.register).toBe('@resolve:catalog_register')
		expect(config.schema).toBe('@resolve:catalog_schema')
		expect(manifest.pages.some((entry) => entry.component === 'CatalogsIndexView')).toBe(false)
		expect(registrySource).not.toContain('CatalogsIndexView')
	})

	it('shows title, status, registers, schemas and organisation through formatters', () => {
		expect(config.columns.map((column) => [column.key, column.formatter])).toEqual([
			['title', undefined],
			['listed', 'catalogListing'],
			['registers', 'catalogCount'],
			['schemas', 'catalogCount'],
			['organization', 'catalogOrganisation'],
		])
	})

	it('offers View, Edit, View Catalog, Copy and Delete in that order, Delete destructive', () => {
		expect(config.actions.map((entry) => entry.label)).toEqual([
			'View',
			'Edit',
			'View Catalog',
			'Copy',
			'Delete',
		])
		expect(config.actions.map((entry) => entry.destructive === true)).toEqual([
			false,
			false,
			false,
			false,
			true,
		])
		expect(action('view')).toMatchObject({ handler: 'navigate', route: 'CatalogDetail' })
	})

	it('keeps Edit, Copy, Delete and Add for administrators', () => {
		const admin = { readerGroups: ['admin'] }

		expect(action('edit').visibleWhen).toEqual(admin)
		expect(action('copy').visibleWhen).toEqual(admin)
		expect(action('delete').visibleWhen).toEqual(admin)
		expect(action('view').visibleWhen).toBeUndefined()
		expect(action('view-catalog').visibleWhen).toBeUndefined()
		expect(config.headerActions).toEqual([
			expect.objectContaining({ handler: 'addCatalog', visibleWhen: admin }),
		])
		expect(config.actionToggles.showAdd).toBe(false)
	})

	it('tells everyone who is not an administrator that the page is read-only', () => {
		expect(config.notice).toMatchObject({
			variant: 'info',
			visibleWhen: { not: { readerGroups: ['admin'] } },
		})
	})

	it('names only handlers the registry provides', () => {
		const handlers = [...config.actions, ...config.headerActions]
			.map((entry) => entry.handler)
			.filter((handler) => handler !== 'navigate')

		expect(handlers).toEqual([
			'editCatalog',
			'openCatalogPublications',
			'copyCatalog',
			'deleteCatalog',
			'addCatalog',
		])
		expect(registrySource).toContain('createCatalogIndexHandlers')
		expect(registrySource).toContain('createCatalogDetailHandlers')
	})
})
