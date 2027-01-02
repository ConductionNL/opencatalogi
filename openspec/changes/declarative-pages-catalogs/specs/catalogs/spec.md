## MODIFIED Requirements

### Requirement: The Catalogs page is manifest configuration (CAT-MF-002)

The Catalogs page SHALL be a manifest `type: "index"` page over the catalog schema, not a routed custom page.

#### Scenario: The Catalogs page is declared as an index page
- **GIVEN** the page `Catalogs` on `/catalogi`
- **WHEN** it loads
- **THEN** the manifest declares it as `type: "index"` with per-column render components, a notice for non-administrators and custom row actions
- **AND** `CatalogsIndexView` is no longer a routed `type: "custom"` page
- @e2e exclude covered by src/services/catalogIndexActions.spec.js (jest); the manifest is checked by the manifest spec

#### Scenario: Every function of the old page is still reachable
- **GIVEN** any function the page offered: open the detail page, Edit, View Catalog, Copy, Delete and Add
- **WHEN** the new page is live
- **THEN** each is still reachable from the page, and Edit, Copy, Delete and Add only for administrators
- @e2e exclude covered by src/services/catalogIndexActions.spec.js (jest)
