# catalogs

## ADDED Requirements

### Requirement: The catalog dialog publishes and depublishes the catalog (CMP-001)

When the catalog dialog edits a catalog, it SHALL show Publish while the catalog has no `published` date on or before
now, and Depublish while it has. Publish SHALL set the catalog's `published` to the current moment and Depublish SHALL
clear it, each by changing only that property of the stored catalog. The dialog SHALL stay open with its form
editable while it does; only Save and the pressed button SHALL be disabled, and the pressed button SHALL show a
loading icon. Once the date is stored the button SHALL turn into the other one. A failed publish or depublish SHALL
say so in the dialog and leave the date as it was. A plain save SHALL keep the catalog's `published` date, and
reopening the dialog SHALL show the catalog as it is stored now.

#### Scenario: An unpublished catalog is published from the dialog

- **GIVEN** a catalog without a `published` date, open in the catalog dialog
- **WHEN** an editor presses Publish
- **THEN** the catalog's `published` SHALL be set to the current moment, its other properties unchanged
- **AND** the dialog SHALL stay open with Depublish in place of Publish

> @e2e exclude The publication date is the current moment; the request and the button are asserted by Jest in CatalogModal.spec.js and checked in a browser.

#### Scenario: A published catalog is depublished from the dialog

- **GIVEN** a catalog whose `published` date is in the past, open in the catalog dialog
- **WHEN** an editor presses Depublish
- **THEN** the catalog's `published` SHALL be cleared
- **AND** the dialog SHALL show Publish

> @e2e exclude Asserted by Jest in CatalogModal.spec.js.

#### Scenario: The form stays editable while publishing

- **GIVEN** an editor has changed a catalog's title in the dialog
- **WHEN** they press Publish and the request is still running
- **THEN** the title SHALL still be editable and Close available, and only Save SHALL be disabled
- **AND** the changed title SHALL still be in the form afterwards

> @e2e exclude The window lasts only as long as the request; asserted by Jest in CatalogModal.spec.js with a held request.

#### Scenario: Reopening shows the stored state

- **GIVEN** an editor has published a catalog and closed the dialog
- **WHEN** they open the catalog for editing again
- **THEN** the dialog SHALL show Depublish

> @e2e exclude Needs a catalog the run may publish and depublish; checked in a browser.

#### Scenario: Saving keeps the publication date

- **GIVEN** a published catalog
- **WHEN** an editor changes its title and presses Save
- **THEN** the catalog SHALL be saved with its `published` date unchanged

> @e2e exclude Asserted by Jest in CatalogModal.spec.js and catalogi.spec.ts.

### Requirement: The catalog dialog locks while it saves (CMP-002)

While the catalog dialog saves, every field SHALL be disabled, Save SHALL be disabled and show a loading icon in place
of its own, Publish SHALL be disabled, and the dialog SHALL NOT close: Close SHALL be disabled, and the dialog's own
close button and Escape SHALL do nothing. A failed save SHALL unlock the dialog and show the error.

#### Scenario: The dialog is locked during a save

- **GIVEN** an editor has changed a catalog in the dialog
- **WHEN** they press Save and the request is still running
- **THEN** no field can be changed, Save shows a loading icon and the dialog cannot be closed

> @e2e exclude The lock lasts only as long as the request; asserted by Jest in CatalogModal.spec.js with a held request.

#### Scenario: A failed save unlocks the dialog

- **GIVEN** an editor presses Save
- **WHEN** the request fails
- **THEN** the dialog SHALL be editable again and SHALL stay open

> @e2e exclude Needs a failing backend; asserted by Jest in CatalogModal.spec.js.
