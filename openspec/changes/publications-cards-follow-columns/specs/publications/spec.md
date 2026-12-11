# publications

## ADDED Requirements

### Requirement: A publication card shows the columns the list shows (PCF-001)

In the Cards view of a catalog's publications, a card SHALL show the columns the table shows for the same row: the
value of the title column (the first link column, else the first) as its title, and every other column as a fact
under the column's name, in the table's order. A fact SHALL read as the row's table cell does, and the card SHALL read
every row from its own fields, whatever its schema. Choosing a column in the Columns tab SHALL add it to the cards;
removing it SHALL take it off them. A card SHALL keep its status accent, its selection and its row actions. While a
card cuts its title off, hovering the title SHALL show the full title, as hovering a cut-off table cell does. A card of
a publication that never goes live, and its table row, SHALL have a light red background, so it stands apart from a
depublished one, which shares its red accent; their text SHALL keep a contrast of at least 4.5:1 on it.

#### Scenario: A card reads as its row

- **GIVEN** the WOO catalog's publications with the Name, Status, Files and Updated columns, and Kenmerk chosen in
  the Columns tab
- **WHEN** a user switches to the Cards view
- **THEN** the card of a published publication SHALL be titled with its name
- **AND** it SHALL show Status "Published on" its publication date, its file count, its update time and its Kenmerk,
  in that order

> @e2e exclude The values follow seeded dates and files; asserted by CatalogPublicationsIndex.spec.js and checked in a browser on the seeded WOO catalogue.

#### Scenario: A row of another schema

- **GIVEN** a catalog whose page schema names its title `title`, listing rows of Woo schemas that name it `titel`
- **WHEN** a user switches to the Cards view
- **THEN** each card SHALL be titled with its row's name, not its id
- **AND** its facts SHALL hold the row's own values

> @e2e exclude Asserted by CatalogPublicationsIndex.spec.js; checked in a browser on a catalog over a schema with `title` and Woo schemas with `titel`.

#### Scenario: The Columns tab picks the facts

- **GIVEN** the Cards view with Kenmerk among the facts
- **WHEN** the user removes Kenmerk in the Columns tab
- **THEN** no card SHALL show Kenmerk

> @e2e exclude The Columns tab stores the person's columns, which a flow would change for the seeded user; checked in a browser, and the facts follow the columns in CatalogPublicationsIndex.spec.js.

#### Scenario: A long title on hover

- **GIVEN** a card whose title is longer than the card is wide, and ends in an ellipsis
- **WHEN** the user hovers the title
- **THEN** the full title SHALL show as its tooltip
- **AND** a title that fits SHALL get no tooltip

> @e2e exclude A native tooltip is not drawn in a headless browser; asserted by CatalogPublicationsIndex.spec.js and checked in a browser through the title attribute.

#### Scenario: A publication that never goes live

- **GIVEN** a publication whose depublication date is on or before its publication date, and a depublished one
- **WHEN** a user switches to the Cards view
- **THEN** the first card SHALL have a light red background and the depublished card SHALL keep the plain one
- **AND** a selected card SHALL show the selection's background

> @e2e exclude A colour check; asserted by CatalogPublicationsIndex.spec.js through the card's class and checked in a browser.

#### Scenario: A card selects as its row does

- **GIVEN** the Cards view on a page whose rows can be selected
- **WHEN** a user clicks a card
- **THEN** the card SHALL be selected and the selection bar SHALL count it
- **AND** no page SHALL open

> @e2e exclude Asserted by CatalogPublicationsIndex.spec.js; checked in a browser.

### Requirement: The sidebar tab that picks the columns is named Fields (PCF-002)

The tab of the publications list's sidebar that picks the table's columns, and so the cards' facts, SHALL be named
"Fields" in the user's language ("Velden" in Dutch), in the table and in the Cards view alike.

#### Scenario: The tab's name

- **GIVEN** a catalog's publications with the sidebar open
- **WHEN** a Dutch user looks at its tabs
- **THEN** the tab that picks the columns SHALL read "Velden"

> @e2e exclude Asserted by CatalogPublicationsIndex.spec.js; checked in a browser.
