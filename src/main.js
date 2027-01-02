// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.

import {
	buildManifest,
	CnFileManager,
	CnPageRenderer,
	CnRelationshipGraph,
	CnTreeView,
	createLeanWebHistory,
	defaultPageTypes,
	registerBuiltinDashboardWidgets,
	registerDashboardWidget,
	registerIcons,
	registerTranslations,
} from '@conduction/nextcloud-vue'
import enUS from '@kangc/v-md-editor/lib/lang/en-US.js'
import { showError } from '@nextcloud/dialogs'
import {
	loadTranslations,
	translatePlural as n,
	translate as t,
} from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { createApp, h } from 'vue'
import { createRouter, createWebHistory } from 'vue-router'
import App from './App.vue'
import AnnualReportWidget from './components/widgets/AnnualReportWidget.vue'
import AuditTrailWidget from './components/widgets/AuditTrailWidget.vue'
import BatchReviewWidget from './components/widgets/BatchReviewWidget.vue'
import CatalogFeedConsumersWidget from './components/widgets/CatalogFeedConsumersWidget.vue'
import MetadataSuggestionsWidget from './components/widgets/MetadataSuggestionsWidget.vue'
import NationalAnnounceWidget from './components/widgets/NationalAnnounceWidget.vue'
import PlainSummaryDraftWidget from './components/widgets/PlainSummaryDraftWidget.vue'
import PublicationAttachmentsWidget from './components/widgets/PublicationAttachmentsWidget.vue'
import PublicationLanguagesWidget from './components/widgets/PublicationLanguagesWidget.vue'
import PublicationQualityWidget from './components/widgets/PublicationQualityWidget.vue'
import PublicationTablesWidget from './components/widgets/PublicationTablesWidget.vue'
import PublicationVisibilityWidget from './components/widgets/PublicationVisibilityWidget.vue'
import PublishedFilesWidget from './components/widgets/PublishedFilesWidget.vue'
import ThemePreviewWidget from './components/widgets/ThemePreviewWidget.vue'
import appIcons from './icons.js'
import bundledManifest from './manifest.json'
import menuLayout from './menu-layout.json'
import pinia from './pinia.js'
import customComponents from './registry.js'
import { createDocumentQueueHandlers } from './services/documentQueueHandlers.js'
import { resolveManifestSentinelsSync } from './services/manifestSentinels.js'
import { translateActionLabels } from './services/translateActionLabels.js'
import { whenLibraryTranslated } from './utils/whenLibraryTranslated.js'

// gridstack v12 sizes dashboard items with `width: var(--gs-column-width)`.
// Without this stylesheet every dashboard item renders 0 px wide, with no
// error and correct heights — the height comes from JS, the width from CSS.
import 'gridstack/dist/gridstack.min.css'
// Library CSS is not imported here: the build copies it to css/nextcloud-vue.css
// and each page that loads the -shared-nc-vue chunk links it, so the browser
// keeps it parsed between loads instead of the bundle inserting ~1.1 MB of text.
// The runtime public path is now set by webpack itself (`output.publicPath:
// 'auto'` in webpack.config.js), which derives it from the loading script's own
// URL. That covers ALL SEVEN entry points; the previous
// `__webpack_public_path__ = generateFilePath(...)` assignment lived here only,
// so settings.js and the five dashboard-widget entries were never covered.

// nc-vue declares `sideEffects: ["**/*.css"]`, which lets webpack drop the bare
// side-effect imports that register the built-in `stat` and `object-table`
// dashboard widgets. Without this explicit call they render
// "Widget not available" at runtime with no error — `chart` survives only
// because it is registered inline, and that asymmetry is the tell.
registerBuiltinDashboardWidgets()

// Register detail-page widget keys into the shared dashboard widget catalog
// so CnDetailPage's config-grid body (which resolves `config.widgets[].type`
// via this catalog, not the app's customComponents map) can render them.
// CnWidgetGrid's page-level `widgetKey` path ALSO falls back to this same
// catalog (after cnRegistry/BUILT_IN_WIDGETS), so registering here is the one
// mechanism that works for both render paths. Note: this app never passes a
// `registry` prop to CnAppRoot (only `customComponents`, a different inject),
// so `theme-preview` / `tree-view` / `relationship-graph` were previously
// unresolved on the page-level path too — this registration fixes that as
// a side effect.
registerDashboardWidget('audit-trail', {
	renderer: AuditTrailWidget,
	form: null,
	defaultContent: {},
	displayName: 'Audit trail',
	icon: 'History',
	surfaces: ['detail-page'],
})
// The Announce action on the publication page (woo-national-delivery-repair,
// REQ-WND-004): the only screen that calls POST /api/publications/announce.
registerDashboardWidget('national-announce', {
	renderer: NationalAnnounceWidget,
	form: null,
	defaultContent: {},
	displayName: 'Official notice',
	icon: 'Bullhorn',
	surfaces: ['detail-page'],
})
// Publish now, withdraw with a reason, publish again
// (publications-publish-and-withdraw-action, REQ-PPW-001..004): the screen
// for GET .../visibility and POST .../publish, .../withdraw.
// The Feed consumers of a catalog on its detail page, for administrators
// (declarative-pages-catalog-detail; REQ-FCC-001, REQ-FCC-004).
registerDashboardWidget('catalog-feed-consumers', {
	renderer: CatalogFeedConsumersWidget,
	form: null,
	defaultContent: {},
	displayName: 'Feed consumers',
	icon: 'KeyChain',
	surfaces: ['detail-page'],
})
registerDashboardWidget('publication-visibility', {
	renderer: PublicationVisibilityWidget,
	form: null,
	defaultContent: {},
	displayName: 'Publication status',
	icon: 'EyeOutline',
	surfaces: ['detail-page'],
})
// The pending metadata suggestions with Accept, Reject and Ask Hermiq
// (woo-metadata-suggestions, REQ-WMS-002..004): the screen for
// GET/POST .../metadata-suggestions and POST /api/metadata-suggestions/{id}/accept|reject.
registerDashboardWidget('metadata-suggestions', {
	renderer: MetadataSuggestionsWidget,
	form: null,
	defaultContent: {},
	displayName: 'Metadata suggestions',
	icon: 'LightbulbOnOutline',
	surfaces: ['detail-page'],
})
// Per enabled language what is translated, with Translate in the editor
// (publication-translations REQ-PTR-004, board OcPublication).
registerDashboardWidget('publication-languages', {
	renderer: PublicationLanguagesWidget,
	form: null,
	defaultContent: {},
	displayName: 'Languages',
	icon: 'Translate',
	surfaces: ['detail-page'],
})
// Draft a plain language summary with the text assistant and accept it
// (publication-plain-language-and-translation, REQ-PPL-002).
registerDashboardWidget('plain-summary-draft', {
	renderer: PlainSummaryDraftWidget,
	form: null,
	defaultContent: {},
	displayName: 'Plain language summary',
	icon: 'FileDocument',
	surfaces: ['detail-page'],
})
// The metadata-quality score and the missing fields, before publishing
// (capability-rows-close-gaps task 2.5, PQM-001): the screen for
// GET /api/catalogs/{slug}/publications/{id}/quality.
registerDashboardWidget('publication-quality', {
	renderer: PublicationQualityWidget,
	form: null,
	defaultContent: {},
	displayName: 'Metadata quality',
	icon: 'ChartBar',
	surfaces: ['detail-page'],
})
// Generate annual report on the publications report (woo-annual-report,
// REQ-WAR-002): renders OpenRegister's woo-jaarverslag template, offered only
// when OpenRegister can generate it (GET /api/reports/annual).
registerDashboardWidget('annual-report', {
	renderer: AnnualReportWidget,
	form: null,
	defaultContent: {},
	displayName: 'Woo annual report',
	icon: 'FileChart',
	surfaces: ['app-dashboard'],
})
// The publication's attachments with Add attachment, which opens the app's
// upload dialog (publication-attachment-upload-dialog, board OcAddAttachment).
registerDashboardWidget('publication-attachments', {
	renderer: PublicationAttachmentsWidget,
	form: null,
	defaultContent: { maxDisplay: 100 },
	displayName: 'Attachments',
	icon: 'FolderOutline',
	surfaces: ['detail-page'],
})
// The published files of a WOO batch: the reading room link and, per file,
// whether the publish wrote its title into it (declarative-pages-woo-batch-detail).
registerDashboardWidget('published-files', {
	renderer: PublishedFilesWidget,
	form: null,
	defaultContent: {},
	displayName: 'Published files',
	icon: 'FileDocumentCheckOutline',
	surfaces: ['detail-page'],
})
// The review part of a WOO batch: why it was last sent back, and the
// reviewer's panel while it is ready for review (REQ-WRV-002).
registerDashboardWidget('batch-review', {
	renderer: BatchReviewWidget,
	form: null,
	defaultContent: {},
	displayName: 'Review',
	icon: 'ShieldAccountOutline',
	surfaces: ['detail-page'],
})
// The publication's published tables: Publish as table on CSV attachments and
// the editable data dictionary of each table (REQ-ODT-001, REQ-ODT-003).
registerDashboardWidget('publication-tables', {
	renderer: PublicationTablesWidget,
	form: null,
	defaultContent: {},
	displayName: 'Tables',
	icon: 'TableColumn',
	surfaces: ['detail-page'],
})
// `theme-preview` is registered with the local `ThemePreviewWidget` adapter,
// not the library's `CnThemePreview` directly: CnThemePreview requires a
// non-empty `pickers` prop with no default, and ThemeDetail's manifest entry
// carries no `content.pickers` (the Theme schema has no colour fields to seed
// it from) — mounting the raw component there crashed with
// `TypeError: this.pickers is not iterable`. The adapter guarantees a valid
// pickers/defaults/value shape (falling back to a catalog-brand default set)
// so the widget always renders instead of crashing silently.
registerDashboardWidget('theme-preview', {
	renderer: ThemePreviewWidget,
	form: null,
	defaultContent: {},
	displayName: 'Theme preview',
	icon: 'Palette',
	surfaces: ['detail-page'],
})
registerDashboardWidget('tree-view', {
	renderer: CnTreeView,
	form: null,
	defaultContent: {},
	displayName: 'Tree view',
	icon: 'FileTree',
	surfaces: ['detail-page'],
})
registerDashboardWidget('relationship-graph', {
	renderer: CnRelationshipGraph,
	form: null,
	defaultContent: {},
	displayName: 'Relationship graph',
	icon: 'Graph',
	surfaces: ['detail-page'],
})
// `file-manager` (CnFileManager) is imported for parity with registry.js's
// customComponents map, though no current manifest page references it — the
// `integration` widget type (OpenRegister files leaf) supersedes it. Kept
// registered so any future manifest entry resolves it, without importing
// CnFileManager twice across the two module-scope registries.
registerDashboardWidget('file-manager', {
	renderer: CnFileManager,
	form: null,
	defaultContent: {},
	displayName: 'File manager',
	icon: 'Folder',
	surfaces: ['detail-page'],
})

// Register library-side icon set + lib translations once at bootstrap.
registerIcons(appIcons)
// With the app id, a library that reads its strings from opencatalogi's own
// l10n/<lang>.js (or fetches only the reader's catalogue) can do so; the
// mount waits for a returned promise, because t() is not reactive.
let libraryTranslationsReady = null
try {
	libraryTranslationsReady = registerTranslations({ appId: 'opencatalogi' })
} catch (e) {
	// Non-fatal — lib translations fall back to English source.
	// eslint-disable-next-line no-console
	console.warn(
		'[opencatalogi] registerTranslations failed; falling back to English',
		e,
	)
}

// Fire-and-forget translation load. Some Nextcloud installs only allow
// the JS/CSS allowlist through Apache and rewrite everything else to
// index.php — there's no route for /custom_apps/<app>/l10n/<locale>.json
// so the request 404s. Boot MUST not depend on this resolving.
/**
 *
 */
function tryLoadTranslations() {
	try {
		const result = loadTranslations('opencatalogi', () => {})
		if (result && typeof result.then === 'function') {
			result.then(
				() => {},
				() => {},
			)
		}
	} catch {
		// no-op
	}
}

// Shallow-clone CnPageRenderer because the lib's barrel exports are
// non-extensible (webpack ESM module records). Vue 2's `Vue.extend()`
// adds an internal `_Ctor` cache to the component definition; mutating
// a non-extensible export throws "Cannot add property _Ctor, object is
// not extensible". Cloning gives Vue Router an extensible
// component-options object without altering the lib's internals.
const RoutePageRenderer = { ...CnPageRenderer }

// `require.context` is a WEBPACK build-time API, not CommonJS `require`: the
// bundler rewrites this call at compile time and no `require` exists at
// runtime. eslint's browser globals therefore report `no-undef` correctly —
// the code is right and the linter is right. Scoped to this one identifier so
// a genuinely undefined name elsewhere in the file still fails.
/* global require */
const fragmentCtx = require.context('./manifest.d/', false, /\.json$/)
const fragments = fragmentCtx
	.keys()
	.sort()
	.map((key) => fragmentCtx(key))
const mergedManifest = buildManifest(bundledManifest, fragments, menuLayout)

/**
 * Translate each page's `config.notFoundRouteLabel`. CnPageRenderer spreads
 * config onto the page as is, so a label set there would otherwise stay in
 * English inside the library's translated "Back to {page}".
 *
 * @param {object} manifest The manifest.
 * @return {object} A new manifest with the labels translated.
 */
function translateNotFoundRouteLabels(manifest) {
	const pages = Array.isArray(manifest.pages) ? manifest.pages : []
	return { ...manifest, pages: pages.map(withTranslatedNotFoundLabel) }
}

/**
 * One page with its `config.notFoundRouteLabel` translated, when it has one.
 *
 * @param {object} page The manifest page.
 * @return {object} The page, or a copy with the label translated.
 */
function withTranslatedNotFoundLabel(page) {
	const label = page?.config?.notFoundRouteLabel
	if (typeof label !== 'string') {
		return page
	}
	return {
		...page,
		config: { ...page.config, notFoundRouteLabel: t('opencatalogi', label) },
	}
}

const resolvedManifest = translateActionLabels(
	translateNotFoundRouteLabels(resolveManifestSentinelsSync(mergedManifest)),
	(key) => t('opencatalogi', key),
)

/**
 * Build the vue-router config from the manifest. Each manifest page becomes
 * one route; the route's `name` IS `page.id` (per the lib's manifest contract).
 * Routes whose path declares a `:` parameter receive `props: true` so the
 * underlying custom component receives the route param.
 *
 * @param {object} manifest The bundled manifest (with `pages[]`).
 * @return {Array<object>} vue-router 4 routes config.
 */
function routesFromManifest(manifest) {
	const routes = manifest.pages.map((page) => ({
		name: page.id,
		path: page.route,
		component: RoutePageRenderer,
		props: page.route.includes(':'),
	}))
	// Catch-all redirect to dashboard, preserving prior router behaviour.
	//
	// ⚠️ vue-router 4 REMOVED the bare `path: '*'` wildcard. It does not throw
	// and it does not warn in a production build — the route simply never
	// matches, so an unknown hash renders the app shell with an empty <main>.
	// The v4 spelling is a named catch-all param.
	routes.push({ path: '/:pathMatch(.*)*', redirect: '/' })
	return routes
}

/**
 * The router base for THIS page load.
 *
 * ⚠️ `generateUrl('/apps/opencatalogi')` alone is not enough. Nextcloud serves
 * the app under BOTH `/apps/opencatalogi/...` and
 * `/index.php/apps/opencatalogi/...`, but `generateUrl()` returns only the form
 * the instance is configured for. A visitor arriving on the other form — a
 * bookmark, an emailed deep link, an integration that hardcodes `/index.php` —
 * falls outside the router base, vue-router cannot resolve the path, and the
 * catch-all redirects to `/`. They land on the dashboard with no error: the
 * deep link is silently swallowed.
 *
 * Hash routing never had this, because the route travelled in the fragment and
 * the path prefix was irrelevant. This app's own e2e suite uses BOTH spellings
 * — `/index.php/apps/opencatalogi` in `_nav.ts` and the visual spec,
 * `/apps/opencatalogi` in `docs-screenshots.spec.ts` — so either would break
 * without this.
 *
 * @return {string} The base path vue-router should strip from the URL.
 */
function routerBase() {
	const match = window.location.pathname.match(/^(.*\/apps\/opencatalogi)(?:\/|$)/)
	return match ? match[1] : generateUrl('/apps/opencatalogi')
}

const router = createRouter({
	// The lean history saves the scroll position without a forced layout when the page is left.
	history: createLeanWebHistory(createWebHistory, routerBase()),
	routes: routesFromManifest(resolvedManifest),
})

tryLoadTranslations()

// Pass shallow copies of the registry maps to CnAppRoot. The lib exports
// `defaultPageTypes` (and consumers' `customComponents`) FROZEN in some bundle
// shapes, so any consumer that mutates them throws. Cloning here yields
// extensible objects without changing the values the lib resolves at render
// time.
const pageTypesProp = { ...defaultPageTypes }
const customComponentsProp = {
	...customComponents,
	// The WOO queue's Redact card action needs the batch id of the address.
	...createDocumentQueueHandlers({
		push: (location) => router.push(location),
		currentParams: () => router.currentRoute.value.params,
		generateUrl,
		open: (url) => window.open(url, '_blank', 'noopener'),
		notify: (message) => showError(message),
	}),
}

const app = createApp({
	render: () =>
		h(App, {
			manifest: resolvedManifest,
			customComponents: customComponentsProp,
			pageTypes: pageTypesProp,
		}),
})

// Vue 3 has no `Vue.prototype`; per-app globals live on
// `app.config.globalProperties`.
app.config.globalProperties.$vMdEditorLang = 'en-US'
app.config.globalProperties.$vMdEditorLangConfig = { 'en-US': enUS }

app.mixin({ methods: { t, n } })
app.use(pinia)
app.use(router)

// ⚠️ Vue 2's `$mount('#content')` REPLACED the matched element; Vue 3's
// `mount()` renders INSIDE it. `templates/index.php` emits
// `<div id="opencatalogi">`, but this bootstrap mounted on `#content` — which
// is Nextcloud core's OWN wrapper from `layout.user.php`. Under Vue 2 that
// replaced core's wrapper and the app's own div was simply never used; under
// Vue 3 the same selector would nest the whole app inside core's chrome and
// leave `#opencatalogi` empty. Mount on the app's own, uniquely named host.
whenLibraryTranslated(libraryTranslationsReady, () => app.mount('#opencatalogi'))
