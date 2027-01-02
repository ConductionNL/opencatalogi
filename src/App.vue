<!-- SPDX-License-Identifier: EUPL-1.2 -->
<template>
	<div>
		<CnAppRoot
			:aiCompanion="true"
			:manifest="manifest"
			:customComponents="customComponents"
			:formatters="formatters"
			:pageTypes="pageTypes"
			appId="opencatalogi"
			:translate="translateForApp"
			:permissions="permissions"
			@setupComplete="onSetupComplete">
			<template #menu="menuProps">
				<CatalogNavigation v-bind="menuProps" />
			</template>
		</CnAppRoot>
		<!-- WOO-525: Modals.vue and Dialogs.vue were previously mounted by
		     the legacy shell but got dropped in the manifest-v2 CnAppRoot
		     migration. Custom pages (Dashboard, Publications, Directory,
		     Catalogi, Menus, Pages, Organizations, …) still dispatch via
		     `navigationStore.setModal(...)` / `setDialog(...)` and expect
		     these mount-points to exist. Re-mount as siblings of CnAppRoot
		     so those dispatches keep opening their modals / dialogs. -->
		<Modals />
		<Dialogs />
		<!-- REQ-STG-001: the staging banner, on every page while the instance is in staging. -->
		<StagingBanner />
		<!-- REQ-PCS-103: the administrator's dated banners, on every page. -->
		<InstanceBanners />
	</div>
</template>

<script>
import { CnAppRoot } from '@conduction/nextcloud-vue'
import { translate as ncT } from '@nextcloud/l10n'
import { reactive } from 'vue'
import InstanceBanners from './components/InstanceBanners.vue'
import StagingBanner from './components/StagingBanner.vue'
import Dialogs from './dialogs/Dialogs.vue'
import Modals from './modals/Modals.vue'
import CatalogNavigation from './navigation/CatalogNavigation.vue'
import { afterPageSettles } from './services/afterPageSettles.js'
import { CATALOG_FORMATTERS } from './services/catalogFormatters.js'
import { PUBLICATION_FORMATTERS } from './services/publicationState.js'
import { objectStore } from './store/store.js'

/**
 * App — manifest-driven CnAppRoot SPA shell for opencatalogi.
 *
 * @spec openspec/specs/dashboard/spec.md
 */
export default {
	name: 'App',
	components: {
		CatalogNavigation,
		CnAppRoot,
		Modals,
		Dialogs,
		InstanceBanners,
		StagingBanner,
	},

	/** @spec exclude Vue provide()/inject() DI channel wiring, no business logic */
	provide() {
		return {
			// Provide/inject channel for custom components that use the object
			// sidebar (CnDetailPage). Mirrors the procest pattern.
			objectSidebarState: this.objectSidebarState,
			// Legacy alias kept for any remaining custom components (the
			// stay-custom Dashboard / CatalogDetail wrappers) that still
			// inject `sidebarState` rather than `objectSidebarState`.
			sidebarState: this.objectSidebarState,
		}
	},

	props: {
		manifest: {
			type: Object,
			required: true,
		},

		customComponents: {
			type: Object,
			default: () => ({}),
		},

		pageTypes: {
			type: Object,
			default: () => ({}),
		},
	},

	data() {
		return {
			/** App formatters for manifest columns and data widgets: the publication state (REQ-PLC-002), a catalog's counts and staff access (CAT-MF-001). */
			formatters: { ...PUBLICATION_FORMATTERS, ...CATALOG_FORMATTERS },
			objectSidebarState: reactive({
				active: false,
				open: true,
				schema: null,
				visibleColumns: null,
				searchValue: '',
				activeFilters: {},
				facetData: {},
				onSearch: null,
				onColumnsChange: null,
				onFilterChange: null,
			}),
		}
	},

	computed: {
		/** @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-2 */
		permissions() {
			const base = window.OC?.currentUser?.permissions ?? []
			// CnAppNav's permission filter is an array-includes check; Nextcloud
			// does not put the boolean admin flag into the permissions array, so
			// we inject it here for manifest entries gated on permission: "admin".
			const isAdmin =
				typeof window.OC?.isUserAdmin === 'function'
					? window.OC.isUserAdmin()
					: false
			return isAdmin ? [...base, 'admin'] : base
		},
	},

	/** @spec openspec/changes/retrofit-2026-05-26-app-shell-settings/tasks.md#task-2 */
	async created() {
		// The publication modals read the catalog collection, and loading it
		// also fills the navigation's per-catalog entries (menuCatalogs). The
		// other collections wait until the page has settled: on boot they were
		// nine list requests the page itself does not show.
		await objectStore.preloadCollections({ later: afterPageSettles })
	},

	methods: {
		/**
		 * The setup wizard creates catalogs (the first catalog, example data)
		 * on the server, so reload the navigation's catalog entries once it
		 * finishes.
		 *
		 * @return {void}
		 *
		 * @spec openspec/specs/retrofit-2026-05-26-app-shell-settings/spec.md#requirement-catalog-driven-main-menu-req-shell-004
		 */
		onSetupComplete() {
			objectStore.fetchMenuCatalogs().catch((error) => {
				// eslint-disable-next-line no-console
				console.warn('Failed to refresh the catalog menu entries:', error)
			})
		},

		/**
		 * Translate function passed down to CnAppRoot / CnAppNav /
		 * CnPageRenderer. Closes over the Nextcloud `translate` import so
		 * the lib never has to know our app id.
		 *
		 * @param {string} key Translation key.
		 * @return {string} Translated string (or the key on miss).
		 */
		/**
		 * @param key
		 * @spec exclude i18n wrapper delegating to Nextcloud translate()
		 */
		translateForApp(key) {
			return ncT('opencatalogi', key)
		},
	},
}
</script>

<style>
/* CnContextMenu renders an NcActions trigger button that is only meant to be
   opened programmatically via right-click. Hide it without relying on the
   dist CSS file being imported. */
.cn-context-menu-root .cn-context-menu {
	display: none !important;
}
</style>
