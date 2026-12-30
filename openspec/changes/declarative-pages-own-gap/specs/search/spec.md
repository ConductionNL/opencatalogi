## ADDED Requirements

### Requirement: The search page is manifest config over the federation endpoint

The `/search` page SHALL be a manifest `type: "search"` page whose one source is `/api/federation/publications`, with no hand-written view behind it. It SHALL keep every function the old view offered.

#### Scenario: opening the search page
- **GIVEN** a user opens `/search`
- **WHEN** the page loads
- **THEN** it SHALL request `/api/federation/publications` and show the first 20 publications

#### Scenario: paging and the source line
- **GIVEN** the federation reports more than 20 publications
- **WHEN** the user picks the next page
- **THEN** the page SHALL request that page with `_page`
- **AND** a federated result SHALL show the directory it came from

#### Scenario: opening a result
- **GIVEN** a search result
- **WHEN** the user clicks a local result with a catalog slug
- **THEN** the page SHALL open PublicationDetail for that catalog and publication
- **WHEN** the user clicks a federated result
- **THEN** the page SHALL open FederatedPublication with its id, and the catalog slug when the result has one

### Requirement: A redacted document is verified by the document alone

A person SHALL be able to mark a redacted document verified with only the document's id, so a declared page that does not hold the batch id can call it. The route is `POST /api/woo/documents/{docId}/verify-redaction`, admin-only like the batch route. The batch is the one whose `documents` lists the document, and the refusals are those of `POST /api/woo/batches/{batchId}/documents/{docId}/verify-redaction`.

#### Scenario: verifying with the document id
- **GIVEN** a batch lists a partly public document whose redaction is mechanically verified
- **WHEN** an officer posts to `/api/woo/documents/{docId}/verify-redaction`
- **THEN** the assessment SHALL record the officer and the time, as the batch route does

#### Scenario: a document no batch lists
- **GIVEN** no batch lists the document id
- **WHEN** an officer posts to the route
- **THEN** the answer SHALL be 400 with "Assessment not found" and nothing SHALL be stored

#### Scenario: a redaction that is not verifiable
- **GIVEN** the redaction status of the document is failed
- **WHEN** an officer posts to the route
- **THEN** the answer SHALL be 409 with the reason
