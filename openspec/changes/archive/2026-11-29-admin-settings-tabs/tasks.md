# Tasks: admin-settings-tabs

- [x] 1. The admin page splits into tabs
  - Code: `src/views/settings/Settings.vue` (shell props, `#tab-publishing`, `#tab-harvest`, `#tab-federation`), `src/views/settings/settingsTabs.js` (`ADMIN_TAB_IDS`, `adminTabs`, `adminTabUrl`)
  - Tests: `tests/vitest/settingsTabs.spec.js`
- [x] 2. The "Harvested from" line links to the Harvesting tab
  - Code: `src/components/widgets/HarvestedFromLine.vue`
  - Tests: `src/components/widgets/PublicationVisibilityWidget.harvestedFrom.spec.js`
- [x] 3. Tab labels in the catalogue (en, nl; `l10n/nl.js` regenerated)
  - Tests: `tests/vitest/settingsDutchCatalogue.spec.js` scans `settingsTabs.js`
- [x] 4. `@conduction/nextcloud-vue` ^2.259.0 (`tabInFragment`)
