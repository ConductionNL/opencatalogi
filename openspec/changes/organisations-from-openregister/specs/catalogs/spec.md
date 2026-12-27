## ADDED Requirements

### Requirement: A catalog names its organisation from OpenRegister

The catalog screens SHALL read organisations from OpenRegister's Organisation API (`/apps/openregister/api/organisations/search`), not from opencatalogi's own `organization` schema. A catalog's `organization` SHALL be matched on the organisation's uuid, or its id. The catalog form SHALL offer the organisations by uuid and name and SHALL select the catalog's own when a catalog is edited; the catalog view and the catalog list SHALL name the catalog's organisation from the same list. When the read fails, the screens SHALL show no organisation.

#### Scenario: The catalog form offers OpenRegister's organisations
<!-- @e2e exclude the options come from OpenRegister's Organisation API; tests/vitest/organisations.spec.js and CatalogModalForm.spec.js assert the request and the options, and a live run needs organisations adopted into OpenRegister first -->
- GIVEN OpenRegister holds the organisations "Gemeente Noorderwaard" and "Provincie Zuid"
- WHEN an editor opens the catalog form
- THEN the organisation field offers both, each by its uuid and its name

#### Scenario: An edited catalog shows its own organisation
<!-- @e2e exclude CatalogModalForm.spec.js (edit fill), ViewCatalogi.spec.js and CatalogiIndexActions.spec.js assert the match on the uuid; a live run needs organisations adopted into OpenRegister first -->
- GIVEN a catalog whose `organization` is the uuid of "Gemeente Noorderwaard"
- WHEN an editor edits it
- THEN the organisation field shows "Gemeente Noorderwaard"
- AND the catalog view and the catalog list name "Gemeente Noorderwaard"

#### Scenario: The Organisation API does not answer
<!-- @e2e exclude a failing Organisation API cannot be produced on a live stack without breaking OpenRegister; tests/vitest/organisations.spec.js and CatalogiIndexActions.spec.js assert the empty list and the fallback name -->
- GIVEN OpenRegister's Organisation API fails
- WHEN the catalog list is shown
- THEN a catalog with an organisation reads "Unknown Organization", and the form offers no organisations
