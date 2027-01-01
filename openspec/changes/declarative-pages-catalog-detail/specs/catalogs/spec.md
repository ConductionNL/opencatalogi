## ADDED Requirements

### Requirement: The catalog detail page is manifest configuration (CAT-MF-001)
The `CatalogDetail` page SHALL be declared in `src/manifest.json` as a `detail` page over the catalog schema, built from shared widgets, without a routed custom Vue view. The `type: "custom"` entry and `CatalogDetailPageView` are removed.

#### Scenario: The catalog detail page is a shared detail page
- GIVEN the page `CatalogDetail` on `/catalogi/:id`
- WHEN it loads
- THEN the manifest declares it as type:detail (schema catalog) with a header stats strip and declared sidebar tabs
- AND `CatalogDetailPageView` is no longer a routed `type: "custom"` page

#### Scenario: Every function of the old page is still reachable
- GIVEN the old page offered Back, Edit, View Publications, the metadata, configuration, description and raw data cards, and the Feed consumers panel
- WHEN the new page is live
- THEN each is reachable from the page: Back through the shared detail header, Edit and the record's inline editors only when the record's `@self.can` allows an update, the publications through a declared action, the fields through the data widget and its Metadata action, and Feed consumers through the registered widget for an administrator
- AND a reader without the update right sees no Edit control and no Feed consumers panel

#### Scenario: A catalog that does not exist or may not be seen
- GIVEN a record id that does not exist or that the reader may not see
- WHEN the page loads
- THEN the shared not-found state renders, with a link back to the Catalogs index
