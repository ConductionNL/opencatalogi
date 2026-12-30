## MODIFIED Requirements

### Requirement: The dashboard is manifest configuration
The dashboard page SHALL be declared in `src/manifest.json` as a `dashboard` page built from shared widgets, without a custom Vue view.

#### Scenario: Count tiles use the publication filters
- GIVEN the dashboard page is open
- WHEN the tiles for concept, published and depublished publications load
- THEN each reads the publications API with its own date filters and shows the total

#### Scenario: Newest publications per status
- GIVEN the dashboard page is open
- WHEN the three lists load
- THEN each shows the ten most recently updated publications of its status, with a link to show all
