# publications

## ADDED Requirements

### Requirement: The Columns tab groups the properties of a catalog's schemas (PSC-001)

On the publications page of a catalog of more than one schema, the sidebar's Columns tab SHALL group the properties
of the catalog's schemas by how many of them have a property. The first accordion, "Shared by all schemas", SHALL list
the properties every schema has; it SHALL be left out when there are none. A "Shared by most schemas" accordion SHALL
follow with the properties at least 70% of the schemas, but not all, have. After it, every schema with properties
fewer than 70% of the schemas have SHALL get an accordion under its title listing those, in the order of the catalog's
schemas; such a property SHALL show in the accordion of each schema that has it. The sidebar's filters SHALL cover the
properties every schema has. The Columns tab of a catalog of one schema SHALL stay as the library builds it.

#### Scenario: Schemas with the same properties share one accordion

- **GIVEN** a catalog over Woo-verzoeken and Convenanten, which have the same properties
- **WHEN** a user opens the Columns tab of its publications page
- **THEN** the first accordion SHALL be named "Shared by all schemas" and list their properties
- **AND** no accordion SHALL be named after a schema

> @e2e exclude The e2e fixtures seed no catalog over several schemas; the config the page hands the sidebar is asserted by Jest in CatalogPublicationsIndex.spec.js.

#### Scenario: Properties most schemas share come before a schema of its own

- **GIVEN** a catalog over four Woo schemas and the publication schema, which shares no property with them
- **WHEN** a user opens the Columns tab of its publications page
- **THEN** no "Shared by all schemas" accordion SHALL show
- **AND** a "Shared by most schemas" accordion SHALL list the Woo properties
- **AND** a "Publication" accordion SHALL list the publication schema's properties after it

> @e2e exclude The e2e fixtures seed no catalog over Woo schemas; asserted by Jest in CatalogPublicationsIndex.spec.js.

#### Scenario: A property fewer schemas share shows under each schema that has it

- **GIVEN** a catalog over four schemas of which two have a `bedrag` property
- **WHEN** a user opens the Columns tab of its publications page
- **THEN** `bedrag` SHALL show in the accordion of both of those schemas
- **AND** turning it on in either SHALL show one Bedrag column, filled on both schemas' rows

> @e2e exclude The e2e fixtures seed no catalog over schemas with different properties; asserted by Jest in CatalogPublicationsIndex.spec.js.
