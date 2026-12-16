# publications

## ADDED Requirements

### Requirement: The list shows that it is fetching (PLF-001)

While a catalog's publications list fetches new rows with rows on screen, because the user sorts, goes to another
page, filters or searches, the list SHALL mark its collection busy (`aria-busy="true"`) and SHALL show its rows, cards
or list items dimmed, so the user sees that something happens. Dimmed rows SHALL NOT take clicks. The dimming SHALL
start only after a short delay, so a quick answer does not flicker, and SHALL end as soon as the new rows are in. The
first load SHALL keep its spinner.

#### Scenario: Sorting on a column

- **GIVEN** a catalog's publications in the table
- **WHEN** the user sorts on a column and the server takes a moment to answer
- **THEN** the rows SHALL be dimmed and the collection SHALL be busy until the sorted rows are in
- **AND** the table's header SHALL not be dimmed

> @e2e exclude A timing effect of a slow answer; asserted by listRefetching.spec.js and checked in a browser with a throttled network.

#### Scenario: Going to another page

- **GIVEN** a catalog's publications in the Cards view, on the first page
- **WHEN** the user goes to the next page
- **THEN** the cards SHALL be dimmed until the next page's cards are in

> @e2e exclude A timing effect of a slow answer; asserted by listRefetching.spec.js and checked in a browser with a throttled network.

### Requirement: A selection action shows its icon (PLF-002)

A bulk action in the selection bar of a catalog's publications SHALL show the icon its configuration declares, before
its label, as Copy selected and Delete selected show theirs. An action without an icon SHALL show its label only.

#### Scenario: Publish and Depublish

- **GIVEN** a catalog's publications with two publications selected
- **WHEN** the user looks at the selection bar
- **THEN** Publish SHALL show the Publish icon and Depublish the Publish off icon

> @e2e exclude Asserted by bulkActionIcons.spec.js; checked in a browser.

### Requirement: The Status filter shows each status's icon (PLF-003)

Each option of the Status header filter of a catalog's publications SHALL show, before its label, the icon a row of
that status shows, in the same colour: Concept, Scheduled, Published, Depublished and Never goes live. The icon SHALL be
hidden from assistive technology, since the label names the status.

#### Scenario: Opening the Status filter

- **GIVEN** a catalog's publications in the table
- **WHEN** the user opens the filter of the Status column
- **THEN** every status option SHALL show its row's icon before its label

> @e2e exclude Asserted by CnColumnFilterPopover.spec.js, columnFilters.spec.js and CatalogPublicationsIndex.spec.js; checked in a browser.
