## ADDED Requirements

### Requirement: The dashboard is manifest configuration (DSH-MF-001)
The dashboard page SHALL be declared in `src/manifest.json` as a `dashboard` page built from shared widgets, without a custom Vue view. This replaces the custom dashboard view that the earlier dashboard requirements described; the OpenRegister aggregate source of DSH-OR-001 still feeds the activity chart.

#### Scenario: Count tiles use the publication filters
- GIVEN the dashboard page is open
- WHEN the tiles for concept, published and depublished publications load
- THEN each reads the publications API with its own date filters and shows the total
- @e2e exclude The filters are declared in the manifest and resolved by the shared stat widget in nextcloud-vue, which has its own tests; no test in this app asserts the filter values yet, and the next run checks them on a stack (opencatalogi#4123).

#### Scenario: Newest publications per status
- GIVEN the dashboard page is open
- WHEN the three lists load
- THEN each shows the ten most recently updated publications of its status, with a link to show all
- @e2e exclude The row limit and the show-all link are widget configuration rendered by the shared object-table widget in nextcloud-vue, which tests them; the stack check in opencatalogi#4123 covers this page.
