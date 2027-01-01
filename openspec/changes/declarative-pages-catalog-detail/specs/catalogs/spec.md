## ADDED Requirements

### Requirement: The catalog detail page is manifest configuration (CAT-MF-001)
The catalog detail page on `/catalogi/:id` SHALL be declared in `src/manifest.json` as a `detail` page on the catalog schema, built from shared widgets with declared header actions and sidebar tabs, without a routed custom Vue view.

#### Scenario: The page is a detail page of the catalog schema
- GIVEN the page `CatalogDetail` on `/catalogi/:id`
- WHEN it loads
- THEN the manifest declares it as `type: "detail"` on the catalog schema with a stats strip of its register and schema counts and declared sidebar tabs, and no `type: "custom"` page mounts `CatalogDetailPageView`
- @e2e exclude manifest configuration rendered by the shared detail page in nextcloud-vue; covered by jest `src/views/catalogi/CatalogDetailManifest.spec.js`

#### Scenario: Every function of the old page is still reachable
- GIVEN any function the old page offered (back to the list, edit, view publications, metadata, description, configuration, feed consumers, raw data)
- WHEN the new page is live
- THEN it is reachable from the page, and Edit and Feed consumers are still offered to administrators only
- @e2e exclude declared actions and widgets; covered by jest `src/views/catalogi/CatalogDetailManifest.spec.js` and `src/services/catalogDetailActions.spec.js`

#### Scenario: An unknown or hidden catalog shows the not-found state
- GIVEN a record id that does not exist or that the reader may not see
- WHEN the page loads
- THEN the shared not-found state renders with a way back to the catalog list
- @e2e exclude the not-found state belongs to the shared detail page; the manifest's `notFoundRoute` is asserted by jest `src/views/catalogi/CatalogDetailManifest.spec.js`
