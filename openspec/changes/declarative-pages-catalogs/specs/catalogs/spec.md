## ADDED Requirements

### Requirement: The Catalogs page is manifest configuration (CAT-MF-002)
The catalog list on `/catalogi` SHALL be declared in `src/manifest.json` as an `index` page on the catalog schema, with column formatters, declared row and header actions and a declared notice, without a routed custom Vue view.

#### Scenario: The page is an index page of the catalog schema
- GIVEN the page `Catalogs` on `/catalogi`
- WHEN it loads
- THEN the manifest declares it as `type: "index"` on the catalog schema with per-column formatters, a conditional notice for non-administrators and custom row actions, and no `type: "custom"` page mounts `CatalogsIndexView`
- @e2e exclude manifest configuration rendered by the shared index page in nextcloud-vue; covered by jest `src/views/catalogi/CatalogsManifest.spec.js`

#### Scenario: Every function of the old page is still reachable
- GIVEN any function the old page offered (open the detail page, add, edit, view the publications, copy, delete)
- WHEN the new page is live
- THEN it is reachable from the page, and Add, Edit, Copy and Delete are still offered to administrators only
- @e2e exclude declared actions; covered by jest `src/views/catalogi/CatalogsManifest.spec.js` and `src/services/catalogIndexActions.spec.js`

#### Scenario: A reader who is not an administrator sees the read-only note
- GIVEN a reader who is not in the admin group
- WHEN the page loads
- THEN the note "This page is read-only. Only administrators can create, edit, or delete entries here." is shown and the Add button and the Edit, Copy and Delete actions are not
- @e2e exclude declared notice and conditions; covered by jest `src/views/catalogi/CatalogsManifest.spec.js`

#### Scenario: The columns show the listing, the counts and the organisation
- GIVEN a listed catalog with two registers, one schema and an organisation
- WHEN the list loads
- THEN the row shows Public, 2, 1 and the organisation's name, and a catalog without an organisation shows a dash
- @e2e exclude declared formatters; covered by vitest `tests/vitest/catalogFormatters.spec.js`
