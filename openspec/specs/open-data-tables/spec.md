# open-data-tables Specification

## Purpose
An editor publishes a CSV attachment as a table, so anyone can query its rows through the public API and read what each column means, instead of downloading the whole file.

## Requirements

### Requirement: An editor publishes a CSV attachment as a table (REQ-ODT-001)

An editor SHALL be able to turn a CSV attachment of a publication into a published table. The app SHALL create one column per header field with a guessed type and import every row through OpenRegister's import, previewing before it writes. When the preview refuses a row, the table SHALL be marked failed with that row named, and no row SHALL be written.

#### Scenario: An editor publishes the playground list

- **GIVEN** a publication with the attachment `speeltuinen.csv` with columns naam, wijk, adres and toestellen
- **WHEN** the editor chooses Publish as table on that attachment
- **THEN** the publication's Tables section shows the table with its row count once the import is done
- @e2e exclude covered by tests/Unit/Service/Table/PublishedTableServiceTest.php::testACleanFileIsImportedAndTheTableIsReady (phpunit)

#### Scenario: A row that does not fit

- **GIVEN** a CSV whose column toestellen holds a number in the first 200 rows and the text "onbekend" in row 350
- **WHEN** the editor publishes it as a table
- **THEN** the table shows failed with row 350 named, and no row is readable
- @e2e exclude covered by tests/Unit/Service/Table/PublishedTableServiceTest.php::testARefusedRowFailsTheTableWithoutCommitting (phpunit)

### Requirement: Anyone queries the rows of a public table (REQ-ODT-002)

`GET /api/{catalogSlug}/{publicationId}/tables/{tableId}/rows` SHALL answer the rows of a table of a public publication without sign-in, with filters on declared columns, a text search, sorting and pages of at most 1000 rows. A filter on a column the table does not have SHALL get 400. The rows of a table whose publication is not public SHALL NOT be readable anonymously.

#### Scenario: A developer asks for one district

- **GIVEN** the public playground table
- **WHEN** a developer calls `GET /api/speeltuinen/{publicationId}/tables/{tableId}/rows?wijk=Centrum&_order[naam]=asc&_limit=10`
- **THEN** the answer holds at most ten rows, all in Centrum, sorted by name, with the total
- @e2e exclude covered by tests/Unit/Service/Table/PublishedTableServiceTest.php::testRowsPassTheFiltersAndCapTheLimit and tests/Unit/Controller/PublishedTableControllerTest.php::testRowsOfAReadableTable (phpunit)

#### Scenario: A column that does not exist

- **GIVEN** the same table
- **WHEN** the developer filters on `kleur=rood`
- **THEN** the answer is 400 and names the unknown column
- @e2e exclude covered by tests/Unit/Controller/PublishedTableControllerTest.php::testAnUnknownColumnIsRefused (phpunit)

### Requirement: Readers see what each column means (REQ-ODT-003)

Each published table SHALL have a data dictionary with each column's name, title, description and type. Editors SHALL be able to edit the titles and descriptions on the publication page. Readers SHALL get the dictionary from `GET .../tables/{tableId}/dictionary`, and the DCAT distribution of the CSV SHALL link to it.

#### Scenario: An editor explains a column

- **GIVEN** the playground table
- **WHEN** the editor sets the description of toestellen to "Number of play devices on the site" and saves
- **THEN** `GET .../tables/{tableId}/dictionary` returns that description for toestellen
- @e2e exclude covered by tests/Unit/Service/Table/PublishedTableServiceTest.php::testUpdateDictionaryWritesTitlesAndDescriptions and tests/Unit/Controller/PublishedTableControllerTest.php::testTheDictionaryOfAReadableTable (phpunit)

#### Scenario: A harvester finds the dictionary

- **GIVEN** a catalogue with DCAT enabled and the playground publication
- **WHEN** a harvester reads the catalogue's DCAT feed
- **THEN** the CSV's distribution carries `dct:conformsTo` with the dictionary URL
- @e2e exclude covered by tests/Unit/Service/DcatMappingServiceTest.php::testATableDistributionConformsToItsDictionary (phpunit)

### Requirement: A failed table import notifies the importer and the publication's managers (REQ-DFA-001)

The `publishedTable` schema SHALL declare an `x-openregister-notifications` rule that fires when a table's `status` changes to `failed`, addressed to the user in `importedBy` and to the users who may manage the table, on the Nextcloud notification channel, with a subject naming the table and a message holding `lastError`. OpenCatalogi SHALL NOT send this notification itself.

#### Scenario: A background import fails
<!-- @e2e exclude Notification dispatch is OpenRegister's; proven by PublishedTableImportJobTest::testAFailedImportEndsFailedWithImportedBy and PublishedTableNotificationSchemaTest::testTheRuleValidates. -->
- **GIVEN** an editor published a 20,000 row CSV as a table and row 12,408 has text in a numeric column
- **WHEN** the background import refuses that row
- **THEN** the table is `failed` with row 12,408 in `lastError`
- **AND** the editor gets a Nextcloud notification "Table <title> could not be imported" naming the row

### Requirement: Every import ends in ready or failed (REQ-DFA-002)

An import SHALL write the table as `importing` before it starts and SHALL end it as `ready` or `failed`. An exception during an import SHALL end the table `failed` with the exception's message. A table left `importing` for more than an hour SHALL be set `failed`.

#### Scenario: A crashed import still alerts
<!-- @e2e exclude Job path; proven by PublishedTableImportJobTest::testAThrowableEndsFailed. -->
- **GIVEN** a queued import whose OpenRegister import throws
- **WHEN** the job runs
- **THEN** the table is `failed` with the exception's message

### Requirement: A replaced data file is imported again (REQ-DFA-003)

When the CSV attachment behind a published table is replaced, the system SHALL queue a new import of that table, with `importedBy` the user who replaced the file.

#### Scenario: A new version of the file has a bad row
<!-- @e2e exclude Event path; proven by PublishedTableReimportListenerTest::testAReplacedFileQueuesAReimport. -->
- **GIVEN** a ready table and an editor who uploads a new version of its CSV with a refused row
- **WHEN** the re-import runs
- **THEN** that editor is notified of the failure

### Requirement: The publication page shows a failed table (REQ-DFA-004)

The Tables section on the publication page SHALL show a failed table with "Import failed", its `lastError`, the time of the failure and Retry.

#### Scenario: The editor follows the notification
- **GIVEN** a table that failed to import
- **WHEN** the editor opens the notification's link
- **THEN** the publication page opens, and its Tables section shows "Import failed" and the refused row

The link is the rule's `Open publication` action, an `object-detail` target on the table's `publication` relation (`PublishedTableNotificationSchemaTest::testTheRuleLinksToThePublication`; the Tables section's failed state is `PublicationTablesWidget.spec.js`). It opens the page at the top: scrolling to the Tables section waits on section support in the OpenRegister link dialect (decided 27 Dec 2026).

### Requirement: An editor adds a table, chart or map view to a published table (REQ-DSV-001)

A schema `tableView` SHALL be declared in `lib/Settings/register.d/dataset-views.json` with `table`, `kind` (`table`, `bar`, `line`, `map`), `title`, `columns`, `x`, `y`, `aggregate`, `latitude`, `longitude`, `label` and `position`. `DatasetViewService::save()` MUST refuse with 400, naming the column, a view whose columns do not fit the table's schema. A published table SHALL offer "Show on the public page" in its actions menu, opening `DatasetViewDialog.vue`.

#### Scenario: A bar chart of playgrounds per district
<!-- @e2e exclude Editor dialog not yet designed on the canvas; proven by tests/e2e/dataset-views.spec.ts once task 3.1 lands, and by DatasetViewServiceTest::testABarViewOverAKnownColumnIsSaved. -->

- **GIVEN** a published table "Speeltuinen" with columns `naam`, `wijk`, `lat` and `lon`
- **WHEN** an editor adds a view of kind `bar` with `x` `wijk` and `aggregate` `count`
- **THEN** the view is saved and listed under the table on the publication page

#### Scenario: A view over a renamed column is refused
<!-- @e2e exclude Service rule; proven by DatasetViewServiceTest::testAViewOverAnUnknownColumnIsRefusedWithItsName. -->

- **GIVEN** a published table without a column `buurt`
- **WHEN** an editor saves a `bar` view with `x` `buurt`
- **THEN** the answer is 400 and the message names `buurt`

#### Scenario: A sum over a text column is refused
<!-- @e2e exclude Service rule; proven by DatasetViewServiceTest::testASumOverATextColumnIsRefused. -->

- **GIVEN** a published table whose column `naam` is text
- **WHEN** an editor saves a `bar` view with `y` `naam` and `aggregate` `sum` (or `avg`)
- **THEN** the answer is 400 and the message names `naam`

#### Scenario: A map over text coordinates is refused
<!-- @e2e exclude Service rule; proven by DatasetViewServiceTest::testAMapNeedsNumericCoordinatesAndATableKnownColumns. -->

- **GIVEN** a published table whose coordinate column `lat` is not numeric
- **WHEN** an editor saves a `map` view with `latitude` `lat`
- **THEN** the answer is 400 and the message names `lat`

### Requirement: Anyone reads a view's data while the publication is public (REQ-DSV-002)

`GET /api/{catalogSlug}/{publicationId}/tables/{tableId}/views` and `GET .../views/{viewId}/data` SHALL be public routes with CORS. The data MUST be rows for `table`, grouped values for `bar` and `line` (at most 200 groups, with `truncated`), and a GeoJSON FeatureCollection of at most 5,000 points for `map` (with `skipped`). Both routes MUST answer 404 unless the publication is publicly readable at that moment. The public publication answer SHALL list each table's views with their data URLs.

#### Scenario: A chart answers grouped counts
<!-- @e2e exclude Public API contract; proven by DatasetViewControllerTest::testABarViewAnswersOneValuePerGroup. -->

- **GIVEN** the public publication with the `bar` view of playgrounds per district
- **WHEN** an anonymous reader asks for the view's data
- **THEN** the answer holds one point per district with the number of playgrounds in it

#### Scenario: A map leaves out rows without coordinates
<!-- @e2e exclude Public API contract; proven by DatasetViewControllerTest::testAMapViewSkipsRowsWithoutCoordinates. -->

- **GIVEN** a `map` view over a table where 3 rows have an empty `lat`
- **WHEN** an anonymous reader asks for the view's data
- **THEN** the answer is a FeatureCollection without those rows and `skipped` is 3

#### Scenario: More than 200 groups are cut off and say so
<!-- @e2e exclude Public API contract; proven by DatasetViewControllerTest::testMoreThan200GroupsAnswersTruncated. -->

- **GIVEN** a `line` view whose column `jaar` has 201 distinct values
- **WHEN** an anonymous reader asks for the view's data
- **THEN** the answer holds the first 200 points, grouped by OpenRegister's aggregation, and `truncated` is true

#### Scenario: A view of a withdrawn publication is not served
<!-- @e2e exclude Fail-closed path; proven by DatasetViewControllerTest::testAViewOfANonPublicPublicationIs404. -->

- **GIVEN** a publication with a view that has since been withdrawn
- **WHEN** an anonymous reader asks for the view's data
- **THEN** the answer is 404

### Requirement: The public page draws each view and offers its data as a table (REQ-DSV-003)

portaliq's publication block SHALL draw each view under its table: a paged table, an SVG chart in NL Design System tokens, or a map. Every chart and map MUST offer "Show as table" with the same data, so a reader who cannot see the chart gets the same facts.

#### Scenario: A reader switches a chart to a table
<!-- @e2e exclude Rendered by portaliq; proven by portaliq's tests/e2e/publication-dataset-views.spec.ts (cross-repo task 4.3). -->

- **GIVEN** a public publication with a `bar` view
- **WHEN** a reader opens the publication on the portal and chooses "Show as table"
- **THEN** a table lists each group with its value
