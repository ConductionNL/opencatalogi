# Proposal: admin-settings-tabs

## Why

The admin page at /settings/admin/opencatalogi is one long page of nine sections, and every section fetches its data on load. The fleet change admin-settings-tabs (hydra, ADR-004 Settings amended; decision 29 Nov 2026) makes every Conduction admin page with more than one section one `CnAdminSettingsShell` with tabs: the board look, the underline strip, the open tab in the URL fragment and only the open tab mounted. hydra's adoption table (row 9) gives OpenCatalogi four tabs; board OcCatalogueSettings draws them.

## What changes

- The shell draws a tab strip (`look="board"`, `tabsVariant="underline"`, `lazyTabs`, `tabInFragment`): General, Publishing, Harvesting, Federation.
- General holds the version card, Data storage, Instance mode and Rights per group.
- Publishing holds Publishing options and Council documents; Harvesting holds Woo-index harvester readiness, GitHub harvest and Harvest feeds; Federation holds Federation sync.
- Every section keeps working unchanged; only where it sits changes.
- The "Harvested from" line on a publication links to `#harvest`, the tab that holds the harvest feeds.
- `@conduction/nextcloud-vue` is raised to ^2.259.0, the first release whose shell takes `tabInFragment`.

## Out of scope

- The section contents (the data storage section's register mapping is opencatalogi#3358).
- The buildiq square on the admin head (hydra admin-settings-tabs 1.4, nextcloud-vue).
