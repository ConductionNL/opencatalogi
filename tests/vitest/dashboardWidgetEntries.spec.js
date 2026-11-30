// @vitest-environment jsdom
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Nextcloud Dashboard widgets: the dashboardWidgets entry registers every
 * widget id with OCA.Dashboard without loading the widgets, and the widgets
 * module mounts the drawn widget's component with the Dashboard's title and
 * the l10n helpers, linking the library stylesheet once.
 *
 * @spec openspec/specs/dashboard/spec.md
 */

import fs from 'fs'
import path from 'path'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { DASHBOARD_WIDGET_IDS } from '../../src/dashboardWidgetIds.js'

const ROOT = path.resolve(__dirname, '../..')
const apps = []

vi.mock('vue', () => ({
	createApp: vi.fn((component, props) => {
		const app = { component, props, mixin: vi.fn(), mount: vi.fn() }
		apps.push(app)
		return app
	}),
}))

vi.mock('../../src/views/widgets/CatalogiWidget.vue', () => ({
	default: { name: 'CatalogiWidget' },
}))
vi.mock('../../src/views/widgets/MostViewedPublicationsWidget.vue', () => ({
	default: { name: 'MostViewedPublicationsWidget' },
}))
vi.mock('../../src/views/widgets/RetentionWidget.vue', () => ({
	default: { name: 'RetentionWidget' },
}))
vi.mock('../../src/views/widgets/UnpublishedAttachmentsWidget.vue', () => ({
	default: { name: 'UnpublishedAttachmentsWidget' },
}))
vi.mock('../../src/views/widgets/UnpublishedPublicationsWidget.vue', () => ({
	default: { name: 'UnpublishedPublicationsWidget' },
}))

const WIDGETS = [
	['opencatalogi_catalogi_widget', 'CatalogiWidget', 'CatalogWidget.php'],
	[
		'opencatalogi_unpublished_publications_widget',
		'UnpublishedPublicationsWidget',
		'UnpublishedPublicationsWidget.php',
	],
	[
		'opencatalogi_unpublished_attachments_widget',
		'UnpublishedAttachmentsWidget',
		'UnpublishedAttachmentsWidget.php',
	],
	[
		'opencatalogi_most_viewed_publications_widget',
		'MostViewedPublicationsWidget',
		'MostViewedPublicationsWidget.php',
	],
	['opencatalogi_retention_widget', 'RetentionWidget', 'RetentionWidget.php'],
]

beforeEach(() => {
	vi.resetModules()
	apps.length = 0
	document.head.innerHTML = ''
	delete window.__opencatalogiDashboardWidgets
})

afterEach(() => {
	delete window.OCA
})

describe('dashboardWidgets entry', () => {
	let callbacks

	beforeEach(async () => {
		callbacks = new Map()
		window.OCA = {
			Dashboard: { register: vi.fn((id, cb) => callbacks.set(id, cb)) },
		}
		await import('../../src/dashboardWidgets.js')
	})

	it('registers every widget id once without loading the widgets', async () => {
		expect([...callbacks.keys()]).toEqual(DASHBOARD_WIDGET_IDS)
		expect(apps).toHaveLength(0)

		// A second copy of the script (five load() calls) registers nothing again.
		vi.resetModules()
		await import('../../src/dashboardWidgets.js')
		expect(window.OCA.Dashboard.register).toHaveBeenCalledTimes(
			DASHBOARD_WIDGET_IDS.length,
		)
	})

	it.each(WIDGETS)(
		'loads the widgets and mounts %s as %s',
		async (id, componentName) => {
			const el = document.createElement('div')

			await callbacks.get(id)(el, { widget: { title: 'My widget title' } })

			expect(apps).toHaveLength(1)
			const [app] = apps
			expect(app.component.name).toBe(componentName)
			expect(app.props).toEqual({ title: 'My widget title' })
			const { methods } = app.mixin.mock.calls[0][0]
			expect(Object.keys(methods).sort()).toEqual(['n', 't'])
			expect(methods.t('opencatalogi', 'Hi {who}', { who: 'Ann' })).toBe(
				'Hi Ann',
			)
			expect(
				methods.n('opencatalogi', '{count} item', '{count} items', 2),
			).toBe('2 items')
			expect(app.mount).toHaveBeenCalledExactlyOnceWith(el)
		},
	)

	it('imports nothing from Vue or the library, so it does not pull the shared chunks', () => {
		const source = fs.readFileSync(
			path.join(ROOT, 'src', 'dashboardWidgets.js'),
			'utf8',
		)
		expect(source).not.toMatch(
			/from '@conduction\/nextcloud-vue|from '@nextcloud\/vue|from 'vue'|from 'pinia'/,
		)
	})

	it('registers exactly the ids the widgets module mounts', async () => {
		const { mountedWidgetIds } = await import('../../src/dashboardWidgetsApp.js')
		expect([...mountedWidgetIds].sort()).toEqual(
			[...DASHBOARD_WIDGET_IDS].sort(),
		)
	})
})

describe('dashboardWidgetsApp', () => {
	it('links the library stylesheet once, however many widgets mount', async () => {
		const { mountDashboardWidget } =
			await import('../../src/dashboardWidgetsApp.js')

		expect(
			mountDashboardWidget(
				'opencatalogi_catalogi_widget',
				document.createElement('div'),
				{ widget: { title: 'A' } },
				'abc',
			),
		).toBe(true)
		expect(
			mountDashboardWidget(
				'opencatalogi_retention_widget',
				document.createElement('div'),
				{ widget: { title: 'B' } },
				'abc',
			),
		).toBe(true)

		const links = document.head.querySelectorAll('link[rel="stylesheet"]')
		expect(links).toHaveLength(1)
		expect(links[0].getAttribute('href')).toMatch(
			/opencatalogi\/css\/nextcloud-vue\.css\?v=abc$/,
		)
	})

	it('mounts nothing for an id it does not know', async () => {
		const { mountDashboardWidget } =
			await import('../../src/dashboardWidgetsApp.js')

		expect(
			mountDashboardWidget(
				'someone_else_widget',
				document.createElement('div'),
			),
		).toBe(false)
		expect(apps).toHaveLength(0)
		expect(document.head.querySelectorAll('link')).toHaveLength(0)
	})
})

describe.each(WIDGETS)('%s PHP widget', (id, componentName, phpFile) => {
	it('has load() queue only the registrar, not the shared chunks or the library stylesheet', () => {
		const php = fs.readFileSync(
			path.join(ROOT, 'lib', 'Dashboard', phpFile),
			'utf8',
		)
		const load = php.slice(
			php.indexOf('public function load()'),
			php.indexOf('}//end load()'),
		)
		expect(load).toMatch(/-dashboardWidgets'\)/)
		expect(load).not.toMatch(/shared-nc-vue|shared-vendor|'nextcloud-vue'\)/)
		expect(php).toContain(`'${id}'`)
	})
})
