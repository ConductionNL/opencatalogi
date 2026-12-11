# Tasks: publications-sidebar-columns-per-schema

- [x] **T01**: In `CatalogPublicationsIndex.vue`, add `schemaColumnTiers` and `withSchemaColumnGroups`: for a catalog of more than one schema, hand the sidebar the page schema with only the properties every schema has, named "Shared by all schemas", followed by "Shared by most schemas" (at least 70%) and an accordion per schema with the rest, through `sidebar.search` and `sidebar.columnGroups` (PSC-001). Verify: Jest in `CatalogPublicationsIndex.spec.js` for matching schemas, four Woo schemas and a fifth that shares no property with them, and a property two of four schemas share.
- [x] **T02**: Add "Shared by all schemas" and "Shared by most schemas" to `l10n/en.json` and `l10n/nl.json` and rebuild the `.js` catalogues.
