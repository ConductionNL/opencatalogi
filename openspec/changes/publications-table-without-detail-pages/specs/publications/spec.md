# publications

## ADDED Requirements

### Requirement: The publications table selects a row on a click and opens it in the object dialog (PTD-001)

On a catalog's publications page, a click on a row SHALL select it and SHALL NOT navigate; a ctrl, cmd, shift or
middle click SHALL NOT open a page in a new tab either. The Edit row action SHALL open a row whose `@self` register and
schema are numeric ids in the app's object dialog, with its Properties, Metadata and Files tabs, whatever its schema.
The table SHALL offer no View row action, since it would open the same dialog. A row without numeric ids SHALL open in
CnIndexPage's form for its own schema instead. No row SHALL open on the `PublicationDetail` or `CatalogObjectDetail` page. Both pages SHALL stay
available by their URL; `CatalogObjectDetail` SHALL show the object's properties in a read-only Data card, including
free-form object properties whose schema names a `widget`, and the object SHALL be edited through the page's Edit
button.

#### Scenario: A row click selects the row

- **GIVEN** a catalog over the publiccode schema, holding a component
- **WHEN** a user clicks the component's row on the catalog's publications page
- **THEN** the row SHALL be selected
- **AND** the browser SHALL stay on the publications page

#### Scenario: Edit opens the row in the object dialog

- **GIVEN** the same catalog
- **WHEN** a user picks Edit in the component's row actions
- **THEN** the object dialog SHALL open on the component with its Properties tab
- **AND** no page SHALL be navigated to
- **AND** the row actions SHALL offer no View

#### Scenario: A row without numeric ids opens in the form

- **GIVEN** a row whose `@self` register or schema is a slug instead of a numeric id
- **WHEN** a user picks Edit in its row actions
- **THEN** the form for its own schema SHALL open and no page SHALL be navigated to

> @e2e exclude A stored object always carries numeric register and schema ids in `@self`, so a seeded fixture cannot produce this row; covered by the CatalogPublicationsIndex component test.

#### Scenario: A detail page still opens by its URL

- **GIVEN** a catalog over the publiccode schema, holding a component with a Dutch and an English short and long description
- **WHEN** a user opens `/publications/<catalogSlug>/<register>/<schema>/<id>`
- **THEN** the Data card SHALL show the Dutch and the English short and long description

#### Scenario: The component is edited in the form on its detail page

- **GIVEN** a component's detail page
- **WHEN** a user clicks the page's Edit button
- **THEN** the form SHALL open with a JSON field holding the description per language

## REMOVED Requirements

### Requirement: An object of another schema in a catalog opens on its own detail page (COS-001)

**Reason**: The detail pages are not used in this release; a row click selects the row and Edit opens the object
dialog (PTD-001).

**Migration**: Open a row with its Edit row action. The detail pages still open by their URL.
