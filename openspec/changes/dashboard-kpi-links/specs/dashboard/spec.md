# dashboard

## ADDED Requirements

### Requirement: A KPI tile opens its publications, filtered (DKL-001)

A dashboard KPI tile SHALL open the publications list of the catalog its count covers, the `publications` catalog,
whatever catalog the store holds first. The Concept, Scheduled, Published and Depublished tiles SHALL open it with
`_status` set to their status in the address; the total tile SHALL open it without a status. The publications list
SHALL read `_status` and `_statusDate[gte]` / `[lte]` from the address as active filters, so a tile, a reload or a
shared link opens the list filtered, with the filter shown as a removable chip and set in the Status header filter.
Each tile SHALL be a link to that list, so it can be opened in a new tab or copied, and announced as a link. On an
install without a `publications` catalog the dashboard SHALL count, and the tiles SHALL open, the first catalog there
is; without any catalog the tiles SHALL be no links. The list SHALL read `_status` and `_statusDate` from the
address when it opens, not on a later change of the address within the same catalog (back or forward): from then on
the Status filter itself writes them, and a status read again from the address could not be taken off.

#### Scenario: Clicking the Published tile

- **GIVEN** the dashboard counts 14 published publications in the `publications` catalog
- **WHEN** a user clicks the Published tile
- **THEN** the publications list of that catalog SHALL open with `_status=published`
- **AND** it SHALL list the 14 published publications and show a "Status: Published" chip

> @e2e exclude The counts depend on publication dates relative to the run; asserted by DashboardKpiLinks.spec.js and routeFilters.spec.js, and checked in a browser on the seeded WOO catalogue.

#### Scenario: Reloading a status-filtered list

- **GIVEN** the publications list filtered on Concept through the Status header filter
- **WHEN** the user reloads the page
- **THEN** the list SHALL still be filtered on Concept

> @e2e exclude Asserted by routeFilters.spec.js against the library's module; checked in a browser.

#### Scenario: Removing a status the address set

- **GIVEN** the publications list opened from the Concept tile, filtered on Concept
- **WHEN** the user removes the Status chip
- **THEN** the list SHALL fetch once, without `_status`, and list publications in every status
- **AND** no later fetch SHALL bring the Concept filter back

> @e2e exclude A race between two fetches, which a flow cannot force; asserted by routeFilters.spec.js (the status is read at setup only) and checked in a browser by logging the fetches.

#### Scenario: Clicking the total tile

- **GIVEN** the dashboard
- **WHEN** a user clicks the Publications tile
- **THEN** the publications list of the `publications` catalog SHALL open without a status filter

> @e2e exclude Asserted by DashboardKpiLinks.spec.js.

### Requirement: A status list opens a publication in the object dialog (DKL-002)

A publication in one of the dashboard's status lists (concept, scheduled, published, depublished) SHALL open, on a
click, Enter or Space, in the app's object dialog, as the publications table's Edit action opens a row. It SHALL NOT
open a publication detail page, which this release does not use, and SHALL NOT need to know the publication's catalog.

#### Scenario: Opening a concept publication

- **GIVEN** the Concept publications list on the dashboard
- **WHEN** a user clicks one of its publications
- **THEN** the object dialog SHALL open on that publication
- **AND** the dashboard SHALL stay the current page

> @e2e exclude Asserted by DashboardKpiLinks.spec.js; checked in a browser.
