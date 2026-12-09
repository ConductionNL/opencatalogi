# Tasks: publications-table-without-detail-pages

- [x] **T01**: In `CatalogPublicationsIndex.vue`, drop `rowClickToView`, `viewTo` and the row-click listeners so a row click selects, and let View open the object dialog like Edit, or CnIndexPage's form for a row without numeric ids (PTD-001). Verify: Jest in `CatalogPublicationsIndex.spec.js` for what the page hands CnIndexPage and where View and Edit open.
- [x] **T02**: Point the e2e tests at the new behaviour: a row click selects and View opens the object dialog in `catalog-other-schema-objects.spec.ts`, and the detail pages open by their URL there and in `catalog-sidebar.spec.ts` (PTD-001).
