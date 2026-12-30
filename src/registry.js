// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Custom-component registry for opencatalogi's manifest-driven app shell.
//
// Mirrors the openconnector pattern (post chain-C cutover): a single flat
// `{ComponentName: Component}` map, passed to CnAppRoot as `customComponents`.
// CnAppRoot resolves both `type: "custom"` page references and `widgetKey`
// widget references through this same map.
//
// What's in here:
//   1. DashboardView — custom analytics dashboard (charts + recent activity
//      + per-catalog stats). Could be type:"dashboard" with widget
//      composition once chart widgets land.
//   2. CatalogDetailPageView — bespoke header (catalog stats + slug + edit
//      actions) + sidebar tabs. Lib gap: header-component slot resolution
//      from manifest, granular sidebar-tab declaration.
//   3. CnFederationStatus — federation discovery + per-node availability
//      page for /directory. Lib-provided.
//   4. Detail-page widgets (theme-preview, tree-view, relationship-graph,
//      file-manager) — referenced by widgetKey in manifest pages.
//
// Resolution order at runtime (handled by CnAppRoot/CnPageRenderer):
//   1. Built-in page types          (CnIndexPage, CnDetailPage, …)
//   2. Built-in widget types        (object-table, form-renderer, …)
//   3. This map                     ← consumer-injected components
//
// References:
//   - hydra ADR-036 (5-kind registry; collapsed back to bare shape here
//     because the lookup path reads the bare value)
//   - openconnector/src/registry.js — same pattern

import {
	CnFederationStatus,
	CnFileManager,
	CnRelationshipGraph,
	CnTreeView,
	lazyComponent,
} from '@conduction/nextcloud-vue'
import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import ThemePreviewWidget from './components/widgets/ThemePreviewWidget.vue'
import FlowDetailSidebar from './views/flows/FlowDetailSidebar.vue'
import { saveBlob } from './services/annualReport.js'
import { createCaseTypeActionHandlers } from './services/caseTypeActions.js'
import { createConnectionHandlers } from './services/connectionRegistry.js'
import { createPublicationActionHandlers } from './services/publicationActions.js'
import { createWooBatchHandlers } from './services/publicationBatches.js'
import { createRetentionActionHandlers } from './services/retentionActions.js'
import { navigationStore, objectStore } from './store/store.js'

// Page components load on first render (PERF-HANDOFF lever 2): each view is
// its own chunk, so the eager entry no longer carries every page (and the
// library modules only they use, such as CnIndexPage through CatalogiIndex).
// `lazyComponent` keeps the loaded definition in a ref, so CnPageRenderer
// reads the props a page declares once it has arrived (resolveLazyComponent)
// and forwards its title, icon and other lifted props as before.
const DashboardView = lazyComponent(
	() => import('./views/dashboard/Dashboard.vue'),
	'DashboardView',
)
const CatalogsIndexView = lazyComponent(
	() => import('./views/catalogi/CatalogiIndex.vue'),
	'CatalogsIndexView',
)
const CatalogDetailPageView = lazyComponent(
	() => import('./views/catalogi/CatalogDetailPage.vue'),
	'CatalogDetailPageView',
)
const CatalogPublicationsIndex = lazyComponent(
	() => import('./views/publications/CatalogPublicationsIndex.vue'),
	'CatalogPublicationsIndex',
)
const WooBatchDetailView = lazyComponent(
	() => import('./views/woo/WooBatchDetail.vue'),
	'WooBatchDetailView',
)
const WooRedactionView = lazyComponent(
	() => import('./views/disclosure/Redaction.vue'),
	'WooRedactionView',
)
const HarvestFeedDetailView = lazyComponent(
	() => import('./views/settings/HarvestFeedDetail.vue'),
	'HarvestFeedDetailView',
)
const HarvestReviewView = lazyComponent(
	() => import('./views/harvest/HarvestReview.vue'),
	'HarvestReviewView',
)
const FederationDirectory = lazyComponent(
	() => import('./views/directory/FederationDirectory.vue'),
	'FederationDirectory',
)
const FederationSearch = lazyComponent(
	() => import('./views/search/FederationSearch.vue'),
	'FederationSearch',
)
const FederatedPublicationView = lazyComponent(
	() => import('./views/federation/FederatedPublicationView.vue'),
	'FederatedPublicationView',
)

export default {
	// Header-action handler: the Integrations page's Add integration
	// (adopt-connection-registry). A FUNCTION, because it leaves the app for
	// integriq's Connections overview and a header action's `navigate` only
	// pushes a route inside this app. CnIndexPage resolves a handler name
	// against this map.
	...createConnectionHandlers({
		generateUrl,
		assign: (url) => window.location.assign(url),
	}),

	// Row and bulk action handlers of the Publications index.
	...createPublicationActionHandlers({
		objectStore,
		navigationStore,
		showError,
		t,
	}),

	// Row-action handler of the Products and services page.
	...createCaseTypeActionHandlers({ navigationStore }),

	// Row, bulk and header handlers of the Retention review page.
	...createRetentionActionHandlers({
		navigationStore,
		generateUrl,
		axios,
		save: saveBlob,
	}),

	// Create override of the Woo batches index (REQ-CVS-004): Add takes a
	// case reference and the server opens the batch with the case's documents.
	...createWooBatchHandlers({ axios, generateUrl }),

	// --- Flows (ADR-110 Decision 4). Only the SIDEBAR is an app component;
	//     the list is an index over the `flows` source, the canvas the shared
	//     `flow` page type. CnFlowSidebar has to mount in the NC app
	//     sidebar for the canvas to keep full width. ---
	FlowDetailSidebar,

	// --- Page components (referenced by `component` in manifest pages). ---
	DashboardView,
	CatalogsIndexView,
	CatalogDetailPageView,
	CatalogPublicationsIndex,
	WooBatchDetailView,
	WooRedactionView,
	HarvestFeedDetailView,
	HarvestReviewView,
	CnFederationStatus,
	FederationDirectory,
	FederationSearch,
	FederatedPublicationView,

	// --- Detail-page widgets (referenced by `widgetKey` in manifest pages). ---
	// NOTE: this map is passed to CnAppRoot as the `customComponents` prop,
	// which provides `cnCustomComponents` — a DIFFERENT inject than
	// `cnRegistry` (fed by a `registry` prop this app never sets). CnWidgetGrid
	// (the page-level `widgets[]`/`widgetKey` renderer) only ever resolves a
	// key against `cnRegistry` → BUILT_IN_WIDGETS → the shared dashboard
	// widget catalog — never against this map. The four keys below are
	// therefore NOT resolved by CnWidgetGrid from here; they render only
	// because main.js also registers them into the shared catalog via
	// `registerDashboardWidget`, which IS in CnWidgetGrid's fallback chain.
	// This map's entries are effectively unreachable dead code for these
	// four keys but are left in place (harmless) for any future consumer
	// that resolves widgetKeys against `customComponents` directly.
	'theme-preview': ThemePreviewWidget,
	'tree-view': CnTreeView,
	'relationship-graph': CnRelationshipGraph,
	'file-manager': CnFileManager,
}
