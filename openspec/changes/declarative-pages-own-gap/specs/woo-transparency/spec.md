## ADDED Requirements

### Requirement: The redaction page is manifest config over the assessment record

The redaction page on `/woo/:id/documents/:docId` SHALL be a manifest `type: "detail"` page on the `wooAssessment` record named by `docId`, not a hand-written view. It SHALL show the redacted version and the original through the shared `file-pair` widget, list the findings OpenRegister holds for the redacted file with the kept and rejected counts, link each finding to OpenRegister, and offer Mark redaction verified as a header action on `POST /api/woo/documents/{docId}/verify-redaction`. A record that does not exist or that the reader may not see SHALL show the shared not-found state with a way back to the batch.

#### Scenario: comparing the two versions
- **GIVEN** a partly public document whose `anonymizedDocument` is file 42 and whose `documentReference` is file 41
- **WHEN** the officer opens `/woo/<batch>/documents/<doc>`
- **THEN** the page shows a preview of file 42 under "Redacted version"
- **WHEN** the officer picks "Original"
- **THEN** the page shows file 41 and links it to the viewer

#### Scenario: the findings and their counts
- **GIVEN** the redacted file has three findings, two with `skipAnonymization` false and one with true
- **WHEN** the redaction page opens
- **THEN** it lists three findings, reads "2 kept · 1 rejected", and links each finding with an entity to `/apps/openregister/entities/<entityId>`

#### Scenario: marking the redaction verified
- **GIVEN** a document whose `redactionStatus` is `verified`
- **WHEN** the officer chooses Mark redaction verified
- **THEN** the page posts to `/apps/opencatalogi/api/woo/documents/<doc>/verify-redaction` and reloads the record
- **AND** for a document whose `redactionStatus` is anything else the action is not offered

#### Scenario: a document that is not there
- **GIVEN** a `docId` that matches no assessment the reader may see
- **WHEN** the redaction page opens
- **THEN** the shared not-found state renders with a link back to the batch

#### Scenario: the state of the redaction is said on the page
- **GIVEN** a document whose `redactionStatus` is `failed` with a `redactionMessage`
- **WHEN** the redaction page opens
- **THEN** an error note reads "Redaction failed" with that message, and a warning says the document cannot be published until its redacted version is verified
- **GIVEN** a document whose redaction an officer verified
- **WHEN** the redaction page opens
- **THEN** a note reads "Verified" with the officer's name and the time, and no warning about publishing is shown
