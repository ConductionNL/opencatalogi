# publications

## ADDED Requirements

### Requirement: A publication row starts with its status icon (REQ-PSI-001)

In the table view of the Publications page, each publication row MUST start with the status icon its card shows,
colored by that status: a green list icon for a published publication, an orange pencil for a draft, and a red alert
for a depublished one. The status SHALL come from the publication's dates, as on the card. A row of another schema in
the catalog MUST NOT show a status icon.

@e2e tests/e2e/publication-list-status-icons.spec.ts

#### Scenario: A published publication starts with a green list icon

- **GIVEN** a publication whose publication date has passed and that has no depublication date
- **WHEN** an editor opens the Publications page in the table view
- **THEN** its row starts with the list icon in the success color

#### Scenario: A draft starts with an orange pencil

- **GIVEN** a publication without a publication date
- **WHEN** an editor opens the Publications page in the table view
- **THEN** its row starts with the pencil icon in the warning color

#### Scenario: A depublished publication starts with a red alert

- **GIVEN** a publication whose publication and depublication dates have both passed
- **WHEN** an editor opens the Publications page in the table view
- **THEN** its row starts with the alert icon in the error color

### Requirement: A catalog sets the layout of its publications table (REQ-PSI-002)

A catalog SHALL carry an optional `tableLayout`, chosen in the catalog form as "Table layout":

- `publications` SHALL list the columns Name, Status, Files and Updated, as the Publications catalog does;
- `simple` SHALL list the columns Name, Summary and Updated (COS-003).

A catalog without a `tableLayout` (the form's "Automatic") SHALL take the publications layout when it holds a
schema with a publication date (`publicationDate`, or `publicatiedatum`), as every Woo schema has, and the simple
layout otherwise. The layout and the status SHALL follow the schemas' dates alone, whatever the schema. The layout SHALL decide the columns only: row actions and bulk actions stay
those of the page's own schema. A user MAY still show or hide columns in the sidebar.

#### Scenario: A Woo catalog lists the status of each publication

- **GIVEN** a catalog over the Woo schemas only, which carry `publicatiedatum` and `depublicatiedatum`
- **AND** the catalog has no table layout
- **WHEN** an editor opens its publications page in the table view
- **THEN** the table SHALL have the columns Name, Status, Files and Updated
- **AND** the Status column SHALL show each publication's status with its date

> @e2e exclude Column choice per catalog; asserted by Jest in CatalogPublicationsIndex.spec.js, the rendering is REQ-PSI-001's.

#### Scenario: A catalog without publication dates lists three columns

- **GIVEN** a catalog over the publiccode schema only
- **AND** the catalog has no table layout
- **WHEN** an editor opens its publications page in the table view
- **THEN** the table SHALL have the columns Name, Summary and Updated

> @e2e exclude Column choice per catalog; asserted by Jest in CatalogPublicationsIndex.spec.js.

#### Scenario: The catalog's own layout wins

- **GIVEN** a catalog over the Woo schemas whose table layout is `simple`
- **WHEN** an editor opens its publications page in the table view
- **THEN** the table SHALL have the columns Name, Summary and Updated

> @e2e exclude Column choice per catalog; asserted by Jest in CatalogPublicationsIndex.spec.js.
