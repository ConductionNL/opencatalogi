## ADDED Requirements

### Requirement: A publication says which portal catalogue lists it (REQ-PPC-001)

The `publication` schema SHALL declare three optional string properties a portal's request catalogue reads: `portal` (the slug of the portal whose catalogue lists the publication, facetable), `topic` (the heading it is listed under, facetable) and `route` (the in-portal route of the form that starts the request). A publication saved with them SHALL keep them, and a read filtered on `portal` SHALL find it. A publication without them SHALL be valid and SHALL be listed by no portal catalogue.

#### Scenario: A publication saved for a portal keeps its catalogue fields
<!-- @e2e exclude Schema declaration; pinned by PublicationPortalCatalogueSchemaTest, live check in portaliq intake-catalogue-and-address-without-sign-in T3. -->

- **GIVEN** the publication schema as it ships
- **WHEN** a publication is saved with `portal` "zuiddrecht", `topic` "Verhuizen" and `route` "aanvragen/verhuizing"
- **THEN** it reads back with the three values
- **AND** a read of publications filtered on `portal` "zuiddrecht" returns it
