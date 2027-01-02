---
status: done
---

# woo-transparency Specification

## Purpose
WOO (Wet open overheid) transparency in OpenCatalogi: a disclosure-batch workflow
from document inventory through assessment, redaction coordination, inventarislijst
generation, and publication to a public reading room. Per hydra ADR-022 the
document queue/board is the OpenRegister deck leaf, the publication review/sign-off
gate is an OpenRegister approval-workflow chain, notifications/deadlines are
workflow-integration triggers, and audit immutability is OpenRegister's audit
trail; only the WOO-specific domain (weigeringsgronden, redaction metadata,
inventarislijst, reading-room rendering) lives in OpenCatalogi.

## Requirements

### Requirement: WOO document queue (consumes the OpenRegister deck leaf)
The system MUST provide the WOO document processing queue by **consuming the OpenRegister deck leaf** (`nextcloud-entity-relations` `DeckCardService`, `openregister_deck_links`, `nl.openregister.object.deck.*` events) — NOT by building a bespoke queue table or kanban UI (hydra ADR-022). A disclosure batch is represented as a Deck board whose stacks are the assessment stages; each document is a Deck card linked to its OpenRegister assessment object. WOO contributes only the assessment status vocabulary and the per-document assessment metadata stored on the linked object; board/card mechanics (drag, bulk move, progress, sort/filter/search) are delivered by the leaf and surfaced as the deck widget on the batch object detail page (ADR-019 / ADR-024).

#### Scenario: Receive documents from Procest
- GIVEN a WOO case in Procest with 20 collected documents
- WHEN Procest sends the documents to OpenCatalogi for WOO processing
- THEN a WOO processing batch MUST be created in OpenCatalogi as a Deck board (via the deck leaf)
- AND a Deck card MUST be created for each of the 20 documents, linked to its assessment object via `POST /api/objects/{register}/{schema}/{id}/deck`
- AND each card MUST start in the "Te beoordelen" stack (initial status "Te beoordelen")
- @e2e exclude covered by tests/Unit/Service/WooServiceTest.php::testCreateBatchPersistsAssessmentsAndBatch and ::testCreateBatchLinksOneCardPerAssessmentAndRecordsTheBatch (phpunit)

#### Scenario: Document assessment statuses map to deck stacks
@e2e exclude covered in part by tests/Unit/Service/WooServiceTest.php::testUpdateAssessmentRequiresGroundsForNietOpenbaar (phpunit: a niet_openbaar assessment is refused without weigeringsgronden); the stack move and the stack-driven status sync belong to the deck leaf, which is not in this app
- GIVEN a document card on the WOO Deck board
- THEN the assessment status MUST be represented as the Deck stack the card is in, supporting:
  - **Te beoordelen** -- not yet assessed
  - **Openbaar** -- fully disclosable, no redaction needed
  - **Deels openbaar** -- needs redaction before disclosure
  - **Niet openbaar** -- withheld entirely
- AND moving a card to the "Niet openbaar" stack MUST require selecting weigeringsgrond(en) on the linked assessment object before the move is accepted
- AND the assessment status on the linked OpenRegister object MUST stay in sync with the card's stack (the deck leaf supports stack-move-driven status changes)

#### Scenario: Bulk assessment via the deck board
- GIVEN 20 document cards in the "Te beoordelen" stack
- WHEN the user multi-selects 5 cards and moves them to the "Openbaar" stack
- THEN all 5 linked assessment objects MUST be updated to "Openbaar" in one action (via the deck leaf bulk-move)
- AND the remaining 15 MUST retain their current status

#### Scenario: Queue progress summary (deck widget)
- GIVEN a WOO Deck board with 20 cards where 8 are assessed and 12 are in "Te beoordelen"
- WHEN the user views the batch object detail page
- THEN the deck widget MUST show the per-stack counts (e.g., 5 openbaar, 2 deels openbaar, 1 niet openbaar, 12 te beoordelen)
- AND a progress indicator of 8/20 assessed MUST be derivable from those stack counts

#### Scenario: Queue sorting, filtering, and search (deck widget)
- GIVEN a WOO Deck board with 50 cards
- WHEN the user interacts with the deck widget
- THEN sorting, filtering by stack/status, and searching by card title MUST be provided by the deck leaf widget
- AND OpenCatalogi MUST NOT reimplement these as a bespoke table

#### Scenario: Deck app unavailable
- GIVEN the Nextcloud Deck app is not installed or disabled
- WHEN the WOO queue is requested
- THEN the deck leaf's graceful-degradation behaviour applies (HTTP 501 `APP_NOT_AVAILABLE`) and OpenCatalogi surfaces a clear "Deck integration required for the WOO queue" message — OpenCatalogi MUST NOT fall back to a bespoke queue implementation
- @e2e exclude covered by tests/Unit/Service/WooServiceTest.php::testCreateBatchDeckUnavailableSurfacesWarning (phpunit)

### Requirement: Weigeringsgronden (refusal grounds)
The system MUST support tagging documents with legal grounds for withholding, covering all grounds specified in WOO Articles 5.1 and 5.2.

#### Scenario: Tag document with refusal ground
- GIVEN a document assessed as "Niet openbaar"
- WHEN the user selects weigeringsgronden
- THEN they MUST choose from WOO Article 5.1 and 5.2 grounds:
  - 5.1.1: Eenheid van de Kroon
  - 5.1.2: Veiligheid van de Staat
  - 5.1.2.e: Eerbiediging persoonlijke levenssfeer
  - 5.1.2.f: Belang van opsporing en vervolging
  - 5.2.e: Persoonlijke beleidsopvattingen
  - (complete list per WOO)
- AND multiple grounds MAY be selected per document
- AND each ground MUST be stored with the document assessment

#### Scenario: Partial redaction with grounds
@e2e exclude covered by tests/Unit/Service/Redaction/RedactionLogsTest.php::testRowsThatAreNotArraysAreSkippedAndEmptyGroundsDropped and ::testTheStateOfALog (phpunit: each redacted entity becomes a log entry with its grounds, and a log with an entity that has no ground is marked ungrounded); marking the entities is done by OpenRegister's redaction engine, not by this app
- GIVEN a document assessed as "Deels openbaar"
- WHEN the user marks specific entities for redaction
- THEN each redacted entity or section MUST be linkable to a weigeringsgrond
- AND the redaction mapping (entity -> ground) MUST be stored for the besluit

#### Scenario: Weigeringsgronden are displayed with article references
- GIVEN a document tagged with weigeringsgrond "Eerbiediging persoonlijke levenssfeer"
- WHEN the user views the document assessment
- THEN the ground MUST be displayed with its article reference: "Art. 5.1.2.e"
- AND a short description MUST be shown alongside the article number

#### Scenario: Weigeringsgronden selection supports search
- GIVEN the weigeringsgronden selection dialog
- WHEN the user types "persoonlijke"
- THEN the list MUST filter to show matching grounds (e.g., "5.1.2.e Eerbiediging persoonlijke levenssfeer" and "5.2.e Persoonlijke beleidsopvattingen")

#### Scenario: Changing assessment from niet-openbaar removes grounds requirement
- GIVEN a document assessed as "Niet openbaar" with 2 weigeringsgronden selected
- WHEN the user changes the assessment to "Openbaar"
- THEN the weigeringsgronden MUST be cleared
- AND the user MUST be warned that changing the assessment will remove the grounds

### Requirement: WOO batch data model
The system MUST store WOO batch and document assessment data in OpenRegister using well-defined schemas.

#### Scenario: WOO batch schema fields

@e2e exclude pure data rule: what the register stores (schema, seed, import, version), no screen of its own

- GIVEN a new WOO processing batch
- THEN the batch object MUST contain at least:
  - `id`: unique batch identifier (UUID)
  - `caseReference`: reference to the Procest WOO case
  - `status`: overall batch status (in_progress, ready_for_review, published)
  - `documents`: array of document assessment references
  - `besluit`: reference to the WOO decision document
  - `inventarislijst`: reference to the generated inventory
  - `createdAt`: ISO 8601 creation timestamp
  - `updatedAt`: ISO 8601 last update timestamp
  - `createdBy`: user who created the batch

#### Scenario: Document assessment schema fields

@e2e exclude pure data rule: what the register stores (schema, seed, import, version), no screen of its own

- GIVEN a document in the WOO queue
- THEN the assessment object MUST contain at least:
  - `id`: unique assessment identifier (UUID)
  - `documentReference`: reference to the source document
  - `fileName`: original file name
  - `fileType`: MIME type of the document
  - `assessment`: enum (te_beoordelen, openbaar, deels_openbaar, niet_openbaar)
  - `weigeringsgronden`: array of article references
  - `redactionInstructions`: reference to Docudesk redaction specification
  - `anonymizedDocument`: reference to the redacted version (if deels_openbaar)
  - `assessedBy`: user who performed the assessment
  - `assessedAt`: ISO 8601 assessment timestamp

#### Scenario: Batch status transitions (gated by approval-workflow)
- GIVEN a WOO batch in "in_progress" status
- WHEN all documents have been assessed (no "Te beoordelen" remaining)
- THEN the batch status MAY transition to "ready_for_review"
- AND the transition from "ready_for_review" to "published" MUST be gated by an OpenRegister **approval-workflow** role-gated approval chain (consumed, not a bespoke state machine — ADR-022)
- AND the approval decision MUST be persisted to the approval-workflow execution history (providing the legally required decision trail)
- AND OpenCatalogi MUST NOT implement its own transition-authorization or approval-step machinery
- @e2e exclude covered by tests/Unit/Service/WooServiceTest.php::testCanMarkReadyForReviewFalseWhenUnassessed, ::testMarkReadyForReviewWhenAllAssessed, ::testPublishRequiresReadyForReview, ::testPublishRefusesWhenNoApprovalChainConfigured, ::testPublishRefusesWhenChainHasNoRecordedApproval and ::testPublishEvaluatesTheChainAnchoredOnTheBatch (phpunit)

### Requirement: Inventarislijst generation
The system MUST generate a document inventory (inventarislijst) for the WOO decision, conforming to the standard municipal format.

#### Scenario: Generate inventarislijst
- GIVEN a WOO batch with 20 assessed documents
- WHEN the user requests the inventarislijst
- THEN a document MUST be generated listing all documents with:
  - Volgnummer (sequential number)
  - Document omschrijving (title/description)
  - Datum document (document date)
  - Beoordeling (openbaar/deels openbaar/niet openbaar)
  - Weigeringsgrond(en) (if applicable)
- AND the inventarislijst MUST be exportable as PDF and CSV

#### Scenario: Inventarislijst includes all documents regardless of assessment
- GIVEN a batch with 10 openbaar, 5 deels openbaar, and 5 niet openbaar documents
- WHEN the inventarislijst is generated
- THEN all 20 documents MUST appear in the inventory
- AND niet openbaar documents MUST show their weigeringsgronden
- AND the inventarislijst MUST clearly distinguish between the three categories

#### Scenario: Inventarislijst PDF follows standard format
- GIVEN a generated inventarislijst PDF
- THEN it MUST include:
  - A header with the bestuursorgaan name (the instance's theming name) and WOO request reference (the batch's case reference)
  - A table with columns: Nr., Document, Datum, Beoordeling, Weigeringsgrond(en)
  - A footer with the generation date and total document count
- AND the PDF MUST be PDF/A compliant for archival
- @e2e exclude covered by tests/Unit/Service/InventarislijstTest.php::testThePdfFollowsTheStandardFormat and tests/Unit/Service/InventarislijstTest.php::testThePdfHeaderNamesTheBestuursorgaanAndTheWooRequest (phpunit)

#### Scenario: Inventarislijst CSV export
- GIVEN a generated inventarislijst
- WHEN exported as CSV
- THEN the CSV MUST use UTF-8 encoding with BOM
- AND column headers MUST be: "Volgnummer", "Document", "Datum", "Beoordeling", "Weigeringsgronden"
- AND multiple weigeringsgronden MUST be semicolon-separated within the field

#### Scenario: Inventarislijst updates when assessments change
- GIVEN a previously generated inventarislijst
- WHEN a document's assessment is changed
- THEN the inventarislijst MUST be regenerable with the updated assessments
- AND the previous version MUST be preserved (versioned): the generated list is stored on its batch with a version number, changed rows store the next version, and the earlier one stays in the batch's version history
- @e2e exclude covered by tests/Unit/Service/WooServiceTest.php::testAChangedAssessmentStoresTheInventarislijstAsTheNextVersion (phpunit)

### Requirement: Reading room publication
The system MUST support publishing WOO documents to a public reading room using OpenCatalogi's existing Catalog and Publication infrastructure.

#### Scenario: Publish WOO package
@e2e exclude covered in part by tests/Unit/Service/WooServiceTest.php::testPublishExcludesNietOpenbaar and tests/Unit/Service/WooServiceTest.php::testInventarislijstRowsAndCsv (phpunit: niet_openbaar documents are left out, the other three are listed in a woo_reading_room publication, the inventarislijst rows and CSV are built); attaching the besluit document is not asserted by a test
- GIVEN a completed WOO batch with:
  - 10 documents marked "Openbaar"
  - 5 documents redacted (deels openbaar)
  - 5 documents withheld (niet openbaar)
  - Generated inventarislijst
  - Besluit document (from Procest)
- WHEN the user triggers publication
- THEN a Publication MUST be created in the designated WOO Catalog containing:
  - The besluit document
  - The inventarislijst
  - The 10 openbare documents (as Listings)
  - The 5 redacted (anonymized) versions of deels openbare documents (as Listings)
- AND the niet openbare documents MUST NOT be included
- AND the reading room MUST be accessible without authentication via the existing catalog website

#### Scenario: Reading room URL
@e2e exclude covered in part by tests/Unit/Service/TwoParameterHelpersTest.php::testWooPublicationRecord (phpunit: a published batch gets a stable reading room URL from its catalogue, else its id); public access through the catalog website is the catalog's, not asserted here
- GIVEN a published WOO package
- THEN the reading room MUST have a permanent public URL through the catalog website
- AND the URL MUST be shareable with the verzoeker and the public

#### Scenario: Reading room shows besluit and inventarislijst prominently
- GIVEN a visitor accesses the WOO reading room URL
- WHEN the page loads
- THEN the besluit document MUST be displayed at the top of the page
- AND the inventarislijst MUST be downloadable from the page header
- AND individual documents MUST be listed below, grouped by assessment status

#### Scenario: Reading room supports document search
- GIVEN a WOO reading room with 100 published documents
- WHEN a visitor uses the search function
- THEN the search MUST search across document titles and descriptions
- AND results MUST indicate whether each document is openbaar or deels openbaar
- AND results MUST be sortable by date, name, and document number

#### Scenario: Publication includes WOO-specific metadata
<!-- @e2e exclude covered in part by tests/Unit/Service/WooServiceTest.php::testPublishExcludesNietOpenbaar (documentCount, publishedCount, wooCategory) and tests/Unit/Service/TwoParameterHelpersTest.php::testWooPublicationRecord (wooDecisionDate, wooRequestReference; mutation-checked); `wooRequestDate` is not recorded anywhere yet, so that clause has no test (phpunit) -->
- GIVEN a WOO publication
- THEN the Publication object MUST include WOO-specific metadata:
  - `wooRequestDate`: date the WOO request was received
  - `wooDecisionDate`: date of the WOO decision (besluit)
  - `wooRequestReference`: reference number of the WOO request
  - `wooCategory`: category of the WOO request (verzoek, actieve openbaarmaking, etc.)
  - `documentCount`: total number of documents in the batch
  - `publishedCount`: number of published documents (openbaar + deels openbaar)

### Requirement: WOO API endpoints
The system MUST expose API endpoints for WOO batch management, document assessment, and publication. Queue/board mechanics MUST be delegated to the deck leaf and workflow gating to approval-workflow / workflow-integration (ADR-022); the WOO endpoints orchestrate those leaves and own only the WOO-specific metadata.

#### Scenario: Create WOO batch endpoint (provisions a deck board)

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- GIVEN authenticated admin user
- WHEN `POST /api/woo/batches` is called with case reference and documents
- THEN a new WOO batch MUST be created and a corresponding Deck board provisioned via the deck leaf
- AND a Deck card MUST be created and linked for each document
- AND the response MUST include the batch ID, the deck board reference, and initial document assessments

#### Scenario: Update document assessment endpoint (moves the deck card)

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- GIVEN a WOO batch with document ID "doc-123"
- WHEN `PUT /api/woo/batches/{batchId}/documents/{docId}` is called with assessment data
- THEN the document assessment MUST be updated and the linked Deck card moved to the matching stack via the deck leaf
- AND if the assessment is "niet_openbaar", weigeringsgronden MUST be required in the request body
- AND OpenCatalogi MUST NOT maintain a parallel queue-state store separate from the deck links + assessment object

#### Scenario: Get batch status endpoint

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- GIVEN a WOO batch ID
- WHEN `GET /api/woo/batches/{batchId}` is called
- THEN the response MUST include:
  - Batch metadata (status, dates, case reference)
  - Document summary (count by assessment status)
  - Links to the inventarislijst and besluit if generated

#### Scenario: Generate inventarislijst endpoint

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- GIVEN a WOO batch with all documents assessed
- WHEN `POST /api/woo/batches/{batchId}/inventarislijst` is called
- THEN the inventarislijst MUST be generated and stored
- AND the response MUST include a download link

#### Scenario: Publish batch endpoint

@e2e exclude API-only: an HTTP endpoint contract (status, body, refusal) that no screen exposes; belongs to Newman

- GIVEN a completed WOO batch ready for publication
- WHEN `POST /api/woo/batches/{batchId}/publish` is called
- THEN the WOO reading room MUST be created
- AND the response MUST include the public reading room URL

### Requirement: WOO frontend components
The system MUST provide Vue components for the WOO-specific parts of the workflow in the OpenCatalogi admin interface. The queue/board view itself MUST be the deck leaf widget surfaced on the batch object detail page (ADR-019 / ADR-024), not a bespoke queue table; OpenCatalogi builds only the WOO-specific surfaces (weigeringsgronden, redaction review, inventarislijst).

#### Scenario: WOO batch list view
- GIVEN an admin user navigates to the WOO section
- WHEN the batch list loads
- THEN all WOO batches MUST be displayed in a table
- AND each row MUST show: case reference, status, document count, progress, creation date
- AND the user MUST be able to click a batch to view its details

#### Scenario: WOO document queue view (deck widget)
<!-- @e2e exclude covered in part by tests/e2e/woo-document-assessment.spec.ts (a batch opens from its row, a card moved from its action menu is saved with its assessment, a move to Not public without a ground saves nothing); the queue is the four-column document queue of WooBatchDetail read through the object store, not the OpenRegister deck widget, and multi-select bulk moves and the card document preview are not built, so those clauses have no test (playwright) -->
- GIVEN an admin user opens a WOO batch
- WHEN the batch object detail page loads
- THEN the document queue MUST be rendered by the OpenRegister deck leaf widget (board + stacks + cards) surfaced via the app manifest
- AND the user MUST be able to move cards between stacks (changing assessment) and multi-select for bulk moves through that widget
- AND a document preview MUST be available from a card
- AND OpenCatalogi MUST NOT build a bespoke assessment table to duplicate the deck widget

#### Scenario: WOO redaction view
<!-- @e2e exclude covered in part by tests/e2e/woo-document-assessment.spec.ts (the WooRedaction page shows its three steps and switches between the redacted version and the original; the redaction page records who verified it); entity highlighting, per-entity toggles and a per-redaction ground selector are not in this app (findings are decided in OpenRegister, see the WooRedaction page note in src/manifest.json), so those clauses have no test (playwright) -->
- GIVEN a document assessed as "Deels openbaar"
- WHEN the user opens the redaction view
- THEN the document MUST be displayed with detected entities highlighted
- AND the user MUST be able to toggle individual entities for redaction
- AND a weigeringsgrond selector MUST be available for each redaction
- AND a preview button MUST show the redacted result

### Requirement: WOO catalog type
WOO reading rooms MUST be implemented as a special catalog type within OpenCatalogi's existing catalog infrastructure.

#### Scenario: WOO catalog has distinct type
<!-- @e2e exclude covered in part by tests/Unit/Service/TwoParameterHelpersTest.php::testAPublishedBatchIsRecordedAsAReadingRoomCatalog (a published batch records `catalogType` as `woo_reading_room`, not the regular publication type; mutation-checked); the clause that the admin UI filters reading rooms apart from regular catalogs is not built, so it has no test (phpunit) -->
- GIVEN a catalog created for WOO publications
- THEN the catalog MUST have `type: "woo_reading_room"` (or equivalent discriminator)
- AND it MUST be filtered separately from regular publication catalogs in the admin UI

#### Scenario: WOO catalog has WOO-specific configuration
- GIVEN a WOO reading room catalog
- THEN it MUST support configuration for:
  - Default sort order (by volgnummer)
  - Grouping by assessment status
  - Custom page template with besluit and inventarislijst sections
  - Bestuursorgaan attribution

#### Scenario: WOO catalogs appear in sitemap
- @e2e exclude crawler-facing XML and robots.txt with no screen of its own — covered by PHPUnit (tests/Unit/Controller/RobotsControllerTest.php::testTwoWooCataloguesAndOneOther: robots.txt lists the sitemap index URLs of each catalogue that has `hasWooSitemap` and none of another; tests/Unit/Service/SitemapDocumentGoldenTest.php::testTheMappedDocumentMatchesTheRecordedOutput: a published file becomes its own sitemap entry with its own `loc`)
- GIVEN a published WOO reading room
- WHEN the sitemap is generated
- THEN the WOO reading room URL MUST be included in the sitemap
- AND individual published documents MUST have their own sitemap entries

### Requirement: Notification and communication (consumes workflow-integration / flow)
The system MUST support notifications for WOO workflow events by **consuming the OpenRegister `workflow-integration` (flow / n8n) leaf** — configuring workflow triggers on OpenRegister register events / schema hooks — NOT by coding bespoke notification listeners in OpenCatalogi (hydra ADR-022). OpenCatalogi provides the WOO-specific trigger configuration and message templates; dispatch, scheduling, and delivery are owned by the workflow leaf.

#### Scenario: Notification when batch is ready for review
- GIVEN a WOO batch where all documents have been assessed
- WHEN the batch transitions to "ready_for_review"
- THEN a `workflow-integration` trigger on that status-change event MUST notify the responsible reviewer
- AND the notification MUST link to the batch review page
- AND OpenCatalogi MUST NOT register a bespoke event listener for this

#### Scenario: Notification when batch is published
- GIVEN a WOO batch that has been published
- WHEN publication completes
- THEN a `workflow-integration` trigger MUST notify the batch creator and reviewer
- AND the notification MUST include the public reading room URL

#### Scenario: Notification on assessment deadline approaching
- GIVEN a WOO batch with a configured besluit deadline (typically 4+2 weeks per WOO)
- WHEN the deadline is 5 days away and assessment is incomplete
- THEN a scheduled `workflow-integration` (flow / n8n) workflow MUST send a warning to assigned users
- AND the notification MUST indicate how many documents remain unassessed
- AND the deadline-timer logic MUST live in the workflow leaf, not as bespoke in-app cron code

### Requirement: WOO batch and assessment objects have shipped storage schemas (WOO-PROV-001)

The app MUST ship `wooBatch` and `wooAssessment` schemas in the bundled
publication register so the WOO transparency workflow has storage on a stock
install. The schemas MUST cover exactly the object shapes `WooService`
persists:

- `wooBatch`: `caseReference`, `status` (enum `in_progress` |
  `ready_for_review` | `published`), `deckBoardId`, `deckAvailable`,
  `documents` (array of assessment object references), `besluit`,
  `inventarislijst`, `documentSummary`, `publishedAt`, `publishedCount`,
  `wooPublication`, `createdAt`, `updatedAt`, `createdBy`.
- `wooAssessment`: `documentReference`, `fileName`, `fileType`, `assessment`
  (enum `te_beoordelen` | `openbaar` | `niet_openbaar` | `deels_openbaar`),
  `weigeringsgronden` (array), `redactionInstructions`,
  `anonymizedDocument`, `caseReference`, `assessedBy`, `assessedAt`.

Every property MUST carry a human-friendly English `title` and `description`.
No property that `WooService` writes may be absent from its schema, and the
schemas MUST NOT introduce properties the service never writes.

#### Scenario: a stock install exposes both WOO schemas

- GIVEN a fresh install whose register import has completed,
- WHEN the bundled publication register's schemas are listed,
- THEN a `wooBatch` schema and a `wooAssessment` schema MUST be present,
- AND every field `WooService` persists MUST exist as a property on the
  matching schema.

> @e2e exclude Bundled register-definition contract; asserted by a PHPUnit test that cross-checks the shipped register JSON against the field inventory, no browser-observable surface of its own.

### Requirement: WOO config keys are auto-configured on install and repair (WOO-PROV-002)

The register-import configuration step MUST populate `woo_register` (the
shared publication register id), `woo_batch_schema` (the `wooBatch` schema id)
and `woo_assessment_schema` (the `wooAssessment` schema id), using an explicit
key map because the WOO config-key prefixes deliberately differ from their
schema slugs — the same mechanism the OOAPI keys already use. Re-running the
import MUST be idempotent and MUST NOT clear an operator's existing values
with empty ones.

#### Scenario: install populates all three WOO keys

- GIVEN a register import whose result contains the `wooBatch` and
  `wooAssessment` schemas and the `publication` register,
- WHEN the object-type configuration step runs,
- THEN `woo_register` MUST equal the publication register id,
- AND `woo_batch_schema` MUST equal the `wooBatch` schema id,
- AND `woo_assessment_schema` MUST equal the `wooAssessment` schema id.

> @e2e exclude Backend configuration contract; covered by PHPUnit against a mocked import result.

#### Scenario: a missing schema in the import result leaves the key untouched

- GIVEN an import result that does not contain a `wooAssessment` schema,
- WHEN the object-type configuration step runs,
- THEN `woo_assessment_schema` MUST NOT be overwritten with an empty value.

> @e2e exclude Same backend contract; PHPUnit.

### Requirement: Every manifest resolve-sentinel is backed by provided initial state (WOO-PROV-003)

The system MUST guarantee that every resolve-sentinel appearing anywhere in
the app's effective manifest (base manifest plus manifest.d fragments plus
menu layout) has its config key listed in the initial-state provider's
manifest-config key set, so the frontend can substitute it before first paint.
A sentinel whose key is absent from that set MUST fail the build, because at
runtime it silently reaches the network as a literal register or schema
identifier and returns HTTP 404.

The WOO keys `woo_register`, `woo_batch_schema` and `woo_assessment_schema`
MUST be members of that key set.

#### Scenario: an unbacked sentinel fails the build

- GIVEN a manifest page whose `config` references `@resolve:some_new_key`,
- AND `some_new_key` is absent from the initial-state provider's key set,
- WHEN the unit test suite runs,
- THEN the parity test MUST fail naming `some_new_key`.

> @e2e exclude Build-time drift guard with no runtime surface; PHPUnit.

#### Scenario: the WOO page resolves to real ids

- GIVEN an install where the WOO config keys are populated,
- WHEN the SPA renders the WOO page,
- THEN the page's register/schema config MUST contain the configured numeric
  ids and MUST NOT contain any literal `@resolve:` string.

> @e2e exclude Frontend substitution is covered by the parity test plus the existing initial-state provision; a live-instance check is recorded in the change's tasks rather than as an automated e2e (the WOO surface needs a provisioned Deck leaf to be meaningfully driven).

### Requirement: Publishing a Woo batch creates a public publication with its documents attached (REQ-WBP-001)

Implements hydra `woo-citizen-journey`: Both publishing paths MUST create a public, searchable publication.

Publishing an approved batch SHALL create one `publication` with `publicationKind: actief`, the batch's `wooCategory` (default `infocat014`), its `caseReference`, a `publicationDate` of the moment of publishing, and every disclosable document attached as a published file. `niet_openbaar` documents SHALL NOT be attached, and `deels_openbaar` documents SHALL be attached as their redacted version. The batch SHALL record the publication's id and URL.

#### Scenario: A published batch is found

- **GIVEN** an approved Woo batch with one `openbaar`, one `deels_openbaar` and one `niet_openbaar` document
- **WHEN** the editor publishes it
- **THEN** a publication with `publicationKind: actief` exists with two published files: the first document and the redacted second
- **AND** the batch's `wooPublication.publication` names it
- @e2e exclude covered by tests/Unit/Service/WooServiceTest.php::testPublishingCreatesAnActivePublicationWithTheDisclosableDocumentsAttached (phpunit)

### Requirement: The approval gate stays, and a missing document stops the publish (REQ-WBP-002)

Implements hydra `woo-citizen-journey` design C6 (the batch keeps its approval gate).

Publishing SHALL still require `ready_for_review` and a completed approval. Every document SHALL be resolved to a file before anything is written; when one cannot be found, publishing SHALL fail with that document's name and SHALL create no publication. Publishing a batch again after a partial failure SHALL reuse the recorded publication.

#### Scenario: A document is missing

- **GIVEN** an approved batch whose second document no longer exists
- **WHEN** the editor publishes it
- **THEN** the publish fails naming that document
- **AND** no publication is created and the batch stays `ready_for_review`
- @e2e exclude covered by tests/Unit/Service/WooServiceTest.php::testAMissingDocumentStopsThePublishAndCreatesNothing (phpunit)

#### Scenario: Not approved

- **GIVEN** a batch in `ready_for_review` without a completed approval
- **WHEN** the editor publishes it
- **THEN** the publish is refused and no publication is created

### Requirement: A partly public document is published only as a verified redacted version (REQ-WRP-001)

Assessing a document as `deels_openbaar` SHALL produce its redacted version through OpenRegister's redaction pipeline (`FileService::anonymizeDocument`). The findings SHALL be the ones OpenRegister selects for its own anonymize endpoint, so a finding the officer rejected is never redacted and OpenCatalogi accepts nothing on the officer's behalf. The result SHALL count as verified only when it is a separate file, its bytes differ from the original, and OpenRegister reports no residual findings. The assessment SHALL store the verified file id and its SHA-256.

Publishing SHALL refuse a batch while any `deels_openbaar` document lacks a verified redacted file, or while that file is the original, is gone, or has changed bytes. When redaction is unavailable or fails, the original SHALL NOT be published in its place.

#### Scenario: Redaction breaks
<!-- @e2e exclude Server-side fail-closed contract between OpenCatalogi and OpenRegister's redaction service; a browser cannot break that call on demand. Proven by PHPUnit WooServiceTest::testABrokenRedactionNeverPublishesTheOriginal, which fails on a version that publishes the original. -->

- **GIVEN** an approved batch with a document assessed as `deels_openbaar`
- **AND** OpenRegister's redaction call fails
- **WHEN** the officer publishes the batch
- **THEN** the publish is refused, naming that document
- **AND** no file is attached and the original is not published

#### Scenario: Redaction works
<!-- @e2e exclude Needs a live redaction backend (OpenAnonymiser or Presidio) on the test instance; covered by PHPUnit WooServiceTest::testAVerifiedRedactionIsWhatGetsPublished. -->

- **GIVEN** a document assessed as `deels_openbaar` whose redaction is verified
- **WHEN** the officer publishes the batch
- **THEN** the redacted file is attached in place of the original

#### Scenario: The redacted file changed after verification
<!-- @e2e exclude Server-side integrity check on file bytes; covered by PHPUnit WooServiceTest::testARedactedFileChangedSinceVerificationBlocksThePublish. -->

- **GIVEN** a verified redacted file whose bytes changed since
- **WHEN** the officer publishes the batch
- **THEN** the publish is refused, naming that document

### Requirement: The officer sees why a partly public document cannot be published (REQ-WRP-002)

The batch SHALL list every `deels_openbaar` document without a verified redacted version, each with the reason redaction did not produce one. The batch page SHALL show that list.

#### Scenario: A redaction failed
<!-- @e2e exclude The list is fed by a failed server-side redaction, which a browser run cannot force; covered by PHPUnit WooServiceTest::testTheBatchNamesEveryUnredactedDocumentWithItsReason. -->

- **GIVEN** a batch with a `deels_openbaar` document whose redaction failed
- **WHEN** the officer opens the batch
- **THEN** the page names that document and the reason

### Requirement: A batch goes to review only once every document in it is assessed (REQ-CRG-001)

The system MUST refuse to mark a Woo batch ready for review while any of its
documents is still to be assessed (`te_beoordelen`), and MUST refuse a batch
that holds no documents. The batch page SHALL offer the action only when the
batch passes this check.

#### Scenario: An unassessed document blocks the review

- **GIVEN** a batch with three documents, two assessed and one still to be assessed
- **WHEN** the officer marks the batch ready for review
- **THEN** the request is refused and the batch stays in progress
- **AND** the batch page does not offer the action

#### Scenario: Every document assessed
<!-- @e2e exclude Server-side state change; covered by PHPUnit WooServiceTest::testMarkReadyForReviewWhenAllAssessed. -->

- **GIVEN** the same batch after the third document is assessed as public
- **WHEN** the officer marks the batch ready for review
- **THEN** the batch is ready for review

#### Scenario: An empty batch
<!-- @e2e exclude Server-side refusal; covered by PHPUnit WooServiceTest::testAnEmptyBatchIsRefusedForReview. -->

- **GIVEN** a batch without documents
- **WHEN** the officer marks it ready for review
- **THEN** the request is refused

### Requirement: Opening a batch gathers the documents of the Woo request (REQ-CVS-004)

An officer MUST be able to open a disclosure batch from the Woo batches page for
one Woo request, named by its case reference. Opening it MUST gather the
documents delivered for that case into the batch, each as one assessment with
status to assess, and the batch MUST show how many documents it holds. A
batch MUST NOT be created for a case reference that already has an open batch.

#### Scenario: A batch starts with the case's documents
- **GIVEN** Woo case WOO-2026-031 with 28 delivered documents
- **WHEN** the officer chooses Add on the Woo batches page and enters WOO-2026-031
- **THEN** a batch for WOO-2026-031 exists with 28 documents to assess
- **AND** the batches list shows 28 documents and 0% assessed for it

#### Scenario: A second batch for the same request
- **GIVEN** an open batch for WOO-2026-031
- **WHEN** the officer adds another batch for WOO-2026-031
- **THEN** the request is refused and names the open batch

### Requirement: The reviewer sees each document as the public will (REQ-WRV-001)

`GET /api/woo/batches/{id}/public-preview` SHALL answer, per document of the batch, `{documentId, assessment, viewerUrl, publicMetadata}`, where `viewerUrl` opens the file that will be published (the verified redacted file for `deels_openbaar`, the original for `openbaar`, nothing for `niet_openbaar`) and `publicMetadata` is the publication payload `BatchPublicationWriter::payload()` will write, reduced to the fields the public read of a publication returns. The batch review page SHALL show this per document in place of the assessment form while the batch is `ready_for_review`. `POST /api/woo/batches/{id}/preview-seen` with `{documentId}` SHALL record per reviewer which previews were opened. Approve SHALL be enabled, and `approve` SHALL be accepted, only when the approving user has opened the preview of every `openbaar` and `deels_openbaar` document.

#### Scenario: The reviewer sees each document as the public will

- **GIVEN** a batch ready for review with one `openbaar` and one `deels_openbaar` document
- **WHEN** the reviewer opens the batch
- **THEN** each document shows its public view: the file that will be published and its public metadata
- **AND** Approve is enabled only after both public views were opened

#### Scenario: Approving without having seen a document
<!-- @e2e exclude Server-side guard; proven by BatchReviewTest::testApproveIsRefusedUntilEveryPreviewWasSeen, which fails on today's code because no approve step exists. -->

- **GIVEN** a reviewer who opened one of two previews
- **WHEN** the reviewer calls `approve`
- **THEN** it is refused naming the unseen document

### Requirement: A rejected batch or document goes back to its author with the reason (REQ-WRV-002)

The `wooBatch` schema SHALL declare `x-openregister-lifecycle` on `status` with the states `in_progress`, `ready_for_review`, `approved`, `published` and the transitions `submit` (in_progress to ready_for_review), `approve` (ready_for_review to approved), `reject` (ready_for_review to in_progress, required input `reason`) and `publish` (approved to published), and `x-openregister-approval-chains: {batchReview: {transition: "approve", approvers: [{role: "woo-reviewer", min: 1}]}}`. `WooService::markReadyForReview()` SHALL run `submit`. `WooService::publishBatch()` SHALL refuse a batch that is not `approved`. A listener on OpenRegister's `TaskTerminalEvent` for a `batchReview` task that ended rejected SHALL run `reject` with the task's comment as `reason`. `reject` SHALL store `{reason, by, at}` in the batch's `rejections`, set `assignee` to the batch's `createdBy`, and the `wooBatch` schema SHALL declare an `x-openregister-notifications` rule on the `reject` transition to the assignee naming the batch and the reason. `POST /api/woo/assessments/{id}/send-back` with `{reason}` SHALL set the assessment back to `te_beoordelen` and store the reason as `sentBackReason` with who and when, and SHALL be allowed only while its batch is `ready_for_review`.

#### Scenario: A rejected batch goes back to its author with the reason

- **GIVEN** a batch created by Anna and ready for review
- **WHEN** the reviewer rejects it with the reason "Bijlage 3 bevat nog een BSN"
- **THEN** the batch is `in_progress` and assigned to Anna
- **AND** Anna has a notification naming the batch and the reason
- **AND** the batch page shows the reason with the reviewer and the date

#### Scenario: An unapproved batch is not published
<!-- @e2e exclude Fail-closed path; proven by WooServiceTest::testAnUnapprovedBatchIsNotPublished, which fails on today's code because publishBatch accepts ready_for_review. -->

- **GIVEN** a batch in `ready_for_review`
- **WHEN** `publishBatch()` is called
- **THEN** it is refused and no publication is created

#### Scenario: A rejection in OpenRegister's task list reaches the batch
<!-- @e2e exclude Cross-component wiring; proven by BatchReviewTaskListenerTest::testARejectedReviewTaskRejectsTheBatchWithItsComment, built on the real TaskTerminalEvent. -->

- **GIVEN** a `batchReview` task for a batch
- **WHEN** the reviewer rejects the task in OpenRegister with a comment
- **THEN** the batch runs `reject` with that comment as the reason

### Requirement: The redaction log records what was removed and on which ground (REQ-WRV-003)

`wooAssessment` SHALL gain `redactionLog`: a list of `{relationId, entityType, positionStart, positionEnd, value, grounds}`. After `DocumentRedactor` produced a verified redacted file for a `deels_openbaar` document, it SHALL fill `redactionLog` from OpenRegister's `EntityRelationMapper::findAnonymisedEntitiesWithBasesForFile(<original file id>)`, with `grounds` from each row's `bases`. `DocumentRedactor::assertPublishable()` SHALL block the publish, naming the document, when a `deels_openbaar` document's `redactionLog` is empty, unreadable, or has an entry with no ground. The batch review page and the assessment page SHALL show the log per document. The log SHALL NOT appear in any public response.

#### Scenario: The log says what was removed and why
<!-- @e2e exclude Server-side record; proven by DocumentRedactorTest::testTheRedactionLogListsEachPassageWithItsGrounds, which fails on today's code because no log is stored. -->

- **GIVEN** a `deels_openbaar` document in which a person's name and a phone number were redacted, with grounds art. 5.1 lid 2 sub e on both
- **WHEN** the redaction is verified
- **THEN** its `redactionLog` holds two entries with their types, positions and that ground

#### Scenario: A passage without a ground blocks publishing
<!-- @e2e exclude Fail-closed path; proven by DocumentRedactorTest::testAPassageWithoutAGroundBlocksThePublish and DocumentRedactorTest::testAnEmptyLogForARedactedDocumentBlocksThePublish. -->

- **GIVEN** a `deels_openbaar` document whose log has one entry without a ground
- **WHEN** the batch is published
- **THEN** the publish is refused naming the document

#### Scenario: The reviewer reads the log

- **GIVEN** a batch ready for review with a `deels_openbaar` document
- **WHEN** the reviewer opens that document
- **THEN** the page lists each redacted passage with its type and its ground

### Requirement: A batch opens from the Woo index (REQ-WDA-001)

The `WooBatches` index page SHALL open a batch's detail page at `/woo/:id` when its row is clicked.

#### Scenario: An officer opens a batch
- **GIVEN** a Woo batch with case reference WOO-2026-031
- **WHEN** the officer clicks its row on the Woo batches page
- **THEN** the batch page for WOO-2026-031 opens

### Requirement: The batch page shows the document queue and saves an assessment (REQ-WDA-002)

The batch page SHALL show every assessment of the batch in four columns, To assess, Public, Partly public and Not public, each with its count, and each card SHALL show the file name, type and size, and the refusal grounds when set. Moving a card to another column SHALL save the new assessment through `PUT /api/woo/batches/{batchId}/documents/{docId}`. A move into Partly public or Not public SHALL first ask for at least one refusal ground in a dialog, and SHALL NOT save without one. A refused save SHALL return the card to its column and show the refusal. Every move MUST be possible from the keyboard through the card's action menu.

#### Scenario: Assessing a document as partly public runs the redaction
- **GIVEN** a batch with a document "Email thread with residents" in To assess
- **WHEN** the officer moves it to Partly public and picks the ground 5.1 lid 2 sub e
- **THEN** the assessment is saved as `deels_openbaar` with that ground
- **AND** the card shows the redaction state the save returned

#### Scenario: No ground, no save
- **GIVEN** a document in To assess
- **WHEN** the officer moves it to Not public and closes the dialog without a ground
- **THEN** nothing is saved and the card is back in To assess

#### Scenario: A keyboard user moves a card
- **GIVEN** a document in To assess with focus on its card
- **WHEN** the officer opens the card's action menu and chooses Move to Public
- **THEN** the assessment is saved as `openbaar` and the move is announced

### Requirement: A partly public document has a redaction page (REQ-WDA-003)

A partly public card SHALL offer Redact, which opens `/woo/:id/documents/:docId`. That page SHALL show the redacted version and the original, switchable, the redactions with their ground and who decided them, the counts of kept and rejected findings, and the three steps original kept, redacted version generated and verified. It SHALL link each finding to OpenRegister, where findings are decided, and SHALL NOT decide findings itself.

#### Scenario: The officer compares the two versions
- **GIVEN** a partly public document whose redacted version was generated with six kept findings and one rejected
- **WHEN** the officer opens its redaction page
- **THEN** the page shows the redacted version, "6 kept · 1 rejected" and six rows with their grounds
- **AND** choosing Original shows the original file

### Requirement: A person marks a redaction verified before it can be published (REQ-WDA-004)

The system SHALL store `redactionVerifiedBy` and `redactionVerifiedAt` on a `wooAssessment` when an officer chooses Mark redaction verified, and only when its `redactionStatus` is `verified` and the stored hash still matches the redacted file. A later assessment save that changes the redaction SHALL clear both. Publishing a batch SHALL be refused while a partly public document has no `redactionVerifiedBy`, and the refusal SHALL name the document.

#### Scenario: An unchecked redaction blocks the batch
<!-- @e2e exclude Fail-closed publish path; proven by DocumentRedactorTest::testAnUncheckedRedactionBlocksThePublish. -->
- **GIVEN** a batch whose only partly public document has a mechanically verified redaction nobody marked verified
- **WHEN** the batch is published
- **THEN** the publish is refused and names that document with "redaction not checked by a person"

#### Scenario: Marking a failed redaction verified is refused
<!-- @e2e exclude API refusal; proven by WooControllerTest::testVerifyRedactionNeedsAVerifiedFile. -->
- **GIVEN** a partly public document whose `redactionStatus` is `failed`
- **WHEN** an officer asks to mark its redaction verified
- **THEN** the answer is 409 naming the redaction status and nothing is stored

#### Scenario: The officer verifies and the batch can go out
- **GIVEN** a partly public document with a verified redacted file
- **WHEN** the officer chooses Mark redaction verified on its redaction page
- **THEN** the page shows the officer's name and the time under Verified
- **AND** the document leaves the list of documents that cannot be published yet

### Requirement: A scan is read before it is redacted (REQ-WRT-001)

Before `DocumentRedactor` asks OpenRegister to detect and redact a `deels_openbaar` document, it SHALL determine whether the file has a text layer (PDF text on every page, or an office file with text). When it has none, `OCA\OpenCatalogi\Service\Redaction\ScanReader::read(File $file)`, called through `RedactionSetup` before `DocumentRedactor` reads the findings, SHALL call filinq's `OCA\FilinQ\Service\OcrService::processFile($fileId)` and, when the answer carries `ocrProcessed` true and a `words` list, pass `text` and `words` to OpenRegister's `TextExtractionService::extractFromProvidedText()` with `method` `ocr`, then run detection. The assessment SHALL record `redactionOcr: {ran, confidence, words}` (the word count, never the words). When filinq is not installed, `processFile()` throws, `ocrProcessed` is false, or `words` is missing, the document SHALL be marked `redactionStatus` failed with the reason, and the publish SHALL be blocked naming it.

#### Scenario: A name in a scanned letter is found and burned out
<!-- @e2e exclude Server-side pipeline across three apps; proven by ScanReaderTest::testAScanIsReadAndItsWordsReachDetection (fails on today's code because nothing OCRs) and by the live check in tasks 2.3. -->

- **GIVEN** a `deels_openbaar` document that is a scanned letter naming "Jan de Vries", with filinq and Tesseract installed
- **WHEN** the officer redacts it and a person decides the finding
- **THEN** filinq's OCR ran, the name was detected with its position, and the redacted output has the name burned into the pixels

#### Scenario: No OCR, no redaction
<!-- @e2e exclude Fail-closed path; proven by ScanReaderTest::testWithoutFilinqAScanIsBlocked and ::testOcrWithoutWordPositionsIsBlocked. -->

- **GIVEN** a scanned document and filinq not installed
- **WHEN** the officer redacts it
- **THEN** it is marked failed with "this document is a scan and no OCR is available", and the batch cannot be published

### Requirement: The Woo pipeline trusts only the engine's verdict and its human gate (REQ-WRT-002)

`DocumentRedactor` SHALL store the `verification` OpenRegister's `anonymizeDocument()` returns (REQ-RRS-001) on the assessment and SHALL set `redactionStatus` verified only when `verification.verdict` is `clean`. `DocumentRedactor::isVerified()` SHALL additionally require the stored verdict `clean`, besides the hash check of REQ-WRP-001. A 409 from OpenRegister's review gate (REQ-RRS-002) SHALL be stored as `redactionStatus` `awaiting-review` with OpenRegister's message, and the assessment page SHALL say a person must check the findings first. A verdict of `leaking` or `unverifiable` SHALL be stored as failed with the routes and counts, never with the values.

#### Scenario: Changed bytes are not enough
<!-- @e2e exclude Server-side gate; proven by DocumentRedactorTest::testAnUnverifiableVerdictIsNotVerifiedEvenWhenTheBytesChanged, which fails on today's code because changed bytes count as verified. -->

- **GIVEN** an anonymise answer whose bytes changed and whose `verification.verdict` is `unverifiable`
- **WHEN** the redaction completes
- **THEN** the document is not verified and publishing is blocked

#### Scenario: A person must check first
<!-- @e2e exclude Server-side gate; proven by DocumentRedactorTest::testAReviewGateRefusalIsAwaitingReview. -->

- **GIVEN** `anonymisation.requireReview` on and undecided findings
- **WHEN** the officer redacts the document
- **THEN** its status is `awaiting-review` with OpenRegister's message and nothing was written

### Requirement: A redacted file keeps a searchable text layer, or it is not released (REQ-WRT-003)

After a verified redaction of a document that had no text layer, `RedactedTextLayer` SHALL call filinq's `OcrService::addTextLayer(int $fileId)` on the output, then run OpenRegister's verifier again on the final bytes with the redacted values, and store the second verdict. Every published redacted file, born-digital or scanned, SHALL pass a text check: text extractable on every page that had text or OCR words before redaction. `DocumentRedactor::assertPublishable()` SHALL block a document that fails the text check, that lacks the second verdict where one is required, or whose second verdict is not `clean`. `EmbeddedTitleWriter` (from `published-file-carries-its-facts`), when present, SHALL write before this final verification.

#### Scenario: A redacted scan can be searched
<!-- @e2e exclude File bytes; proven by ScanReaderTest::testTheRedactedScanGetsATextLayerAndASecondCleanVerdict, which fails on today's code because no text layer is added. -->

- **GIVEN** a scanned three-page document redacted on page two
- **WHEN** the redaction completes
- **THEN** text is extractable on all three pages, the redacted name is not, and the second verdict is `clean`

#### Scenario: No text layer, no release
<!-- @e2e exclude Fail-closed path; proven by DocumentRedactorTest::testARedactedFileWithoutTextIsNotPublishable. -->

- **GIVEN** a redacted output with text on one of three pages
- **WHEN** the batch is published
- **THEN** the publish is refused naming the document and "no searchable text on pages 2 and 3"

#### Scenario: The officer sees the state per document

- **GIVEN** a batch with a scanned and a born-digital document
- **WHEN** the officer opens the batch
- **THEN** each document shows whether OCR ran, the verdict, and whether its text can be searched
