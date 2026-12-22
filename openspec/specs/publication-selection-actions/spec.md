# publication-selection-actions Specification

## Purpose
The Publications page's selection bar opens the mass dialogs (publish, depublish, lock, unlock, validate, merge, migrate) on the selected publications, reloads the list when a dialog closes, and follows the page's delete right. Created by archiving change publications-selection-actions (2026-11-24); holds PSA-001 to PSA-005.

## Requirements

### Requirement: The selection bar opens the mass dialogs on the selected publications (PSA-001)

The Publications page SHALL offer Publish, Depublish, Lock, Unlock and Validate
in its selection bar while publications are selected. Each MUST open its mass
dialog with exactly the selected publications. Which dialog an action opens
SHALL be set in the manifest, not in code.

@e2e tests/e2e/publications-selection-actions.spec.ts

#### Scenario: Publishing two selected publications

- **GIVEN** the Publications list of catalog "Woo-verzoeken" with "Besluit op het Woo-verzoek over windpark Oostpolder" and "Raadsstukken voor de vergadering van 15 oktober" selected
- **WHEN** an editor chooses "Publish" in the selection bar
- **THEN** the publish dialog opens listing those two publications

#### Scenario: Locking three selected publications

- **GIVEN** three selected publications
- **WHEN** an editor chooses "Lock"
- **THEN** the lock dialog opens with "Selected publications (3)", an optional process name and an optional duration

#### Scenario: No selection staged, nothing opens

- **GIVEN** a bulk action whose rows are no longer on the page
- **WHEN** it is chosen
- **THEN** no dialog opens
- @e2e exclude covered by src/services/publicationActions.spec.js::openSelectionDialog opens nothing without rows or without a dialog name (jest)

### Requirement: The list reloads after a selection action (PSA-002)

When a dialog opened from the selection bar closes, the page MUST clear the
selection and reload the list, so the rows show what the dialog changed.

@e2e tests/e2e/publications-selection-actions.spec.ts

#### Scenario: Locked rows show their new state

- **GIVEN** the lock dialog opened from the selection bar
- **WHEN** the editor locks the publications and closes the dialog
- **THEN** the selection is empty
- **AND** the list is fetched again

### Requirement: Selection actions follow the delete right (PSA-003)

The selection actions MUST NOT show when the page's built-in delete action is
switched off.

@e2e exclude A manifest toggle; CatalogPublicationsIndex.spec.js mounts the page with showDeleteAction false and asserts no selection actions.

#### Scenario: A page without delete

- **GIVEN** the Publications page with `showDeleteAction` false
- **WHEN** a user selects publications
- **THEN** the selection bar has none of the declared selection actions

### Requirement: Publish and depublish work on any schema with publication date fields (PSA-004)

Publish and Depublish SHALL be offered in the selection bar of every catalog,
also one whose page pair is not the publication schema, but only while at
least one selected object can be published or depublished: its schema has
the date property the action writes, and it is not yet published (Publish)
or it is published or scheduled (Depublish). Each selected object
MUST be handled by its own schema's date properties: `publicationDate`, else
`publicatiedatum`, for the publication date (P) and `depublicationDate`, else
`depublicatiedatum`, for the depublication date (D). Its status MUST follow
the publication window: Depublished when D is set and on or before now,
else Concept when P is not set, Scheduled when P is after now, and
Published otherwise. The dates MUST be compared as moments, as the server
compares them, so a P later today is still Scheduled.

Depublish MUST set D on a published object. On a scheduled object it MUST set
D when D falls after P, and otherwise clear P and D, so the object goes back
to Concept rather than keep a window that never opens. It MUST skip concepts,
depublished objects and objects whose schema has no depublication date.
Publish MUST set P and clear D (when the schema has one), and skip published
objects and objects whose schema has no publication date.

@e2e tests/e2e/publications-selection-actions.spec.ts

#### Scenario: Depublishing a Woo document with Dutch date fields

- **GIVEN** a catalog whose schema "Vergaderstukken decentrale overheden" declares `publicatiedatum` and `depublicatiedatum`
- **AND** a selected document with `publicatiedatum` 2026-01-10 and no `depublicatiedatum`
- **WHEN** an editor depublishes it now on 2026-06-15
- **THEN** its `depublicatiedatum` is saved as 2026-06-15 and its `publicatiedatum` stays 2026-01-10

@e2e exclude no Dutch-named schema ships in the e2e seed; the property-name resolution is unit-level, covered by publicationWindow.spec.js and MassPublicationDates.spec.js

#### Scenario: Depublish is not offered for a selection it would skip

- **GIVEN** a catalog whose schema declares `publicatiedatum` but no depublication date
- **WHEN** an editor selects a document of it
- **THEN** the selection bar offers no Depublish

@e2e exclude no schema without a depublication date ships in the e2e seed; covered by CatalogPublicationsIndex.spec.js

#### Scenario: Only Publish is offered for a selected concept

- **GIVEN** only a publication without a publication date is selected
- **WHEN** the editor looks at the selection bar
- **THEN** it offers Publish and no Depublish

#### Scenario: Depublishing a scheduled publication

- **GIVEN** a selected publication with `publicationDate` 2026-12-01 and `depublicationDate` 2027-01-01
- **WHEN** an editor depublishes it now on 2026-06-15
- **THEN** its `publicationDate` and `depublicationDate` are cleared and it is a concept again

#### Scenario: A concept is not depublished

- **GIVEN** a selected publication without a publication date
- **WHEN** an editor opens Depublish
- **THEN** the dialog says it is a concept and will be skipped

### Requirement: A row can be published or depublished on its own (PSA-005)

Every row of a schema with publication date fields SHALL offer Publish while
it is not published and Depublish while it is published or scheduled, in its
row actions. Each MUST open the same dialog as the selection bar with only
that row. When the dialog closes the list MUST reload, and the selection MUST
stay as it was.

@e2e tests/e2e/publications-selection-actions.spec.ts

#### Scenario: Depublishing one published row

- **GIVEN** a published row "Raadsstukken voor de vergadering van 15 oktober"
- **WHEN** an editor chooses "Depublish" in its row actions
- **THEN** the depublish dialog opens listing that one row

#### Scenario: A concept row offers no Depublish

- **GIVEN** a row without a publication date
- **WHEN** an editor opens its row actions
- **THEN** they show Publish and not Depublish

### Requirement: The server reads and writes the publication dates under either name (PSA-006)

The server SHALL read a publication's publication date from `publicationDate`,
else `publicatiedatum`, and its depublication date from `depublicationDate`,
else `depublicatiedatum`, wherever it decides whether the publication is
public, scheduled or withdrawn, and wherever it reports or delivers those
dates. A date the server writes (publish, withdraw, auto-publish, embargo
lift, retention, source absence) MUST go under every name the record carries,
and under the name its other date uses when it carries neither, so the two
names cannot disagree.

For a date that a schema declares only under its Dutch name, the WOO-573 repair step MUST NOT translate the Dutch key in its rules to the English one, because a rule on the English name would never match its objects. Where an earlier run already translated it, the step MUST rename the English key back to the Dutch one, in place, keeping every other key, condition, rule and action. A schema that declares the English name keeps the English key. A schema titled Publication, Document or WooBatch also keeps (or gets) the English keys whatever names it declares, because RenameDutchPublicationColumns moved its data to the English columns. On a bundled `publication` or `document` schema, the two-rule upgrade MUST also recognise the old single rule under the Dutch key, and writes the Dutch names for the dates the schema declares only in Dutch. A second run MUST change nothing, also where the two-rule upgrade wrote keys in the same run.

@e2e exclude no Dutch-named schema ships in the e2e seed; covered by PublicationDatesTest, DutchPublicationDatesTest and WOO536RepairReadRulesTest

#### Scenario: A Woo document published under the Dutch name is public

- **GIVEN** a document of "Vergaderstukken decentrale overheden" with `publicatiedatum` 2026-01-10 and no depublication date
- **WHEN** the public publications API is asked on 2026-06-15
- **THEN** the document is public

#### Scenario: Withdrawing a document with Dutch dates writes the Dutch name

- **GIVEN** a published document whose record carries `publicatiedatum` only
- **WHEN** it is withdrawn on 2026-06-15
- **THEN** its `depublicatiedatum` is 2026-06-15 and it carries no `depublicationDate`

#### Scenario: The repair step leaves a Dutch-only schema's read rule alone

- **GIVEN** a schema that declares `publicatiedatum` and not `publicationDate`, with a read rule on `publicatiedatum`
- **WHEN** the WOO-573 repair step runs
- **THEN** the read rule still matches on `publicatiedatum`

#### Scenario: The repair step restores a Dutch-only schema's translated read rule

- **GIVEN** an upgraded install where WOO-573 renamed the read rule of a schema that declares only `publicatiedatum` and `depublicatiedatum` to `publicationDate` and `depublicationDate`
- **WHEN** the repair step runs
- **THEN** the read rule matches on `publicatiedatum` and `depublicatiedatum` again, with its other conditions unchanged
- **AND** running the step again changes nothing

