# citizen-collections Specification

## Purpose
A resident keeps dossiers on the portal: personal collections of public publications and their documents, with notes. A dossier belongs to one resident and answers 404 to everyone else, can be shared as a read-only link that shows only what is public now, and is deleted when the resident's portal account is removed. OpenCatalogi contributes the dossier pages to portaliq; the portal renders them.

## Requirements

### Requirement: A dossier belongs to one resident and answers 404 to everyone else (REQ-CCOL-001)

Implements hydra `woo-citizen-journey`: A resident's dossier MUST be owned by the resident and readable by nobody else unless shared.

A `collection` SHALL carry the resident's `subjectRef` as `owner`, taken from the verified `X-Portal-Subject` assertion and never from the request body. Every portal endpoint SHALL compare the collection's `owner` with the assertion's subject and SHALL answer 404 on a mismatch, the same answer as for an id that does not exist. A request without a valid assertion SHALL answer 401.

#### Scenario: A resident opens their own dossier

- **GIVEN** a signed-in resident who owns a collection with two items
- **WHEN** portaliq forwards `viewDossier` for that collection
- **THEN** the answer holds both items with their notes
- @e2e exclude covered by tests/Unit/Controller/PortalCollectionControllerTest.php::testTheOwnerOpensADossierWithBothItems (phpunit)

#### Scenario: A resident guesses another resident's dossier id

- **GIVEN** a collection owned by someone else
- **WHEN** a resident's assertion asks for it
- **THEN** the answer is 404, the same as for an id that does not exist
- @e2e exclude covered by tests/Unit/Controller/PortalCollectionControllerTest.php::testAnotherSubjectGets404AndBadInputGets422 (phpunit)

#### Scenario: The body names another owner

- **GIVEN** a resident adding to a new dossier
- **WHEN** the body carries `owner` set to another subject
- **THEN** the stored `owner` is the assertion's subject
- @e2e exclude covered by tests/Unit/Controller/PortalCollectionControllerTest.php::testTheAssertedSubjectOwnsTheNewDossier (phpunit)

### Requirement: A resident adds a public publication or one of its documents to a dossier (REQ-CCOL-002)

Implements hydra `woo-citizen-journey` journey step J3.1.

The `addToDossier` action SHALL append an item `{ id, publication, attachment, note, addedAt, addedBy: resident, title }` to the named collection, or to a new collection with the given `title` when no collection is named. The publication SHALL be public at that moment; an unknown or non-public publication SHALL answer 404. Adding the same publication and attachment twice SHALL NOT create a second item.

#### Scenario: Add to a new dossier

- **GIVEN** a signed-in resident and a public publication
- **WHEN** they add it with the title "Windpark" and no collection
- **THEN** a collection "Windpark" owned by them holds one item for that publication, `addedBy: resident`
- @e2e exclude covered by tests/Unit/Controller/PortalCollectionControllerTest.php::testAResidentAddsToANewDossierAndOwnsItsOnlyItem (phpunit)

#### Scenario: A publication that is not public yet

- **GIVEN** a publication with a publication date tomorrow
- **WHEN** a resident tries to add it
- **THEN** the answer is 404 and nothing is written
- @e2e exclude covered by tests/Unit/Controller/PortalCollectionControllerTest.php::testAPublicationThatIsNotPublicYetIsRefusedAndNothingIsWritten (phpunit)

### Requirement: A resident removes items and writes notes (REQ-CCOL-003)

Implements hydra `woo-citizen-journey` journey steps J3.2 and J3.3.

`removeFromDossier` SHALL remove one item by its id. `noteOnDossier` SHALL set the note of one item, or the dossier's `description` when no item is named. An item id that is not in the dossier SHALL answer 404.

#### Scenario: Remove an item

- **GIVEN** a dossier with two items
- **WHEN** the owner removes the first
- **THEN** the dossier holds only the second
- @e2e exclude covered by tests/Unit/Controller/PortalCollectionControllerTest.php::testRemovingTheFirstItemLeavesOnlyTheSecond (phpunit)

### Requirement: The owner sees a depublished item as no longer public (REQ-CCOL-004)

Implements hydra `woo-citizen-journey`: A shared dossier MUST show only what is public at the moment it is read (the owner half).

The owner's view SHALL return every item with `public: true` or `public: false`, judged at the moment of reading. An item whose publication is no longer public SHALL stay in the owner's view, with its stored title.

#### Scenario: A depublished item stays in the owner's view

- **GIVEN** a dossier with an item whose publication was depublished yesterday
- **WHEN** the owner opens the dossier
- **THEN** the item is listed with `public: false` and its title
- @e2e exclude covered by tests/Unit/Controller/PortalCollectionControllerTest.php::testADepublishedItemStaysInTheOwnersViewAsNotPublic (phpunit)

### Requirement: A shared dossier shows only what is public now, and a revoked link answers 404 (REQ-CCOL-005)

Implements hydra `woo-citizen-journey`: A shared dossier MUST show only what is public at the moment it is read.

`shareDossier` SHALL set `share` to `{ token, createdAt }` with at least 128 random bits in the token, and answer the JSON path as `url` and the address of the shared-dossier page as `link` (REQ-CCOL-009). `GET /api/collections/shared/{token}` SHALL be readable without sign-in and SHALL return the title, description and only the items whose publication is public at that moment, with their notes. It SHALL NOT return `owner`, `share` or `sourceOf`. `unshareDossier` SHALL set `share` to null, after which the old token SHALL answer 404.

#### Scenario: A depublished item disappears from the shared view

- **GIVEN** a shared collection with one public item and one item whose publication was depublished yesterday
- **WHEN** an anonymous visitor opens the share link
- **THEN** only the public item is listed
- **AND** the answer has no `owner`
- @e2e exclude covered by tests/Unit/Controller/PortalCollectionControllerTest.php::testADepublishedItemDisappearsFromTheSharedViewWhichHasNoOwner (phpunit)

#### Scenario: The owner revokes the link

- **GIVEN** a shared collection
- **WHEN** the owner revokes the share
- **THEN** the old link answers 404
- @e2e exclude covered by tests/Unit/Controller/PortalCollectionControllerTest.php::testTheSharedLinkWorksWithoutSignInAndStopsWhenRevoked (phpunit)

### Requirement: opencatalogi contributes dossiers to the portal for citizen and client (REQ-CCOL-006)

Implements hydra `woo-citizen-journey` design C1 and C7 (the Mijn dossiers page).

`OCA\OpenCatalogi\Portal\PortalContributionProvider` SHALL answer a manifest for the audiences `citizen` and `client`, and null for any other. The manifest SHALL declare the `myDossiers` collection scoped by `owner`, the actions `createDossier`, `addToDossier`, `viewDossier`, `removeFromDossier`, `noteOnDossier`, `shareDossier`, `unshareDossier` and `deleteDossier`, and a page `dossiers` labelled "Mijn dossiers". The `myDossiers` entry SHALL declare `itemList` with the provider method `dossierItems`, which returns the dossier's items as `{ id, title, url, note, public, addedAt }`, and `removeAction: removeFromDossier`, whose item field is `itemId`.

#### Scenario: A DigiD resident in the client audience

- **GIVEN** a subject with audience `client`
- **WHEN** portaliq asks for opencatalogi's contribution
- **THEN** the manifest offers `addToDossier` and the page "Mijn dossiers"
- @e2e exclude covered by tests/Unit/Portal/PortalContributionProviderTest.php::testAClientAudienceManifestOffersAddToDossierAndTheDossierPage (phpunit)

#### Scenario: portaliq lists a dossier's items

- **GIVEN** a dossier with one public and one depublished item
- **WHEN** portaliq calls `dossierItems` with the dossier id
- **THEN** both items come back, the second with `public: false`
- @e2e exclude covered by tests/Unit/Controller/PortalCollectionControllerTest.php::testPortaliqListsAllItemsOfADossierWithTheDepublishedOneNotPublic (phpunit)

#### Scenario: A supplier

- **GIVEN** a subject with audience `supplier`
- **WHEN** portaliq asks for the contribution
- **THEN** the answer is null
- @e2e exclude covered by tests/Unit/Portal/PortalContributionProviderTest.php::testASupplierGetsNothing (phpunit)

### Requirement: The dossier page shows one dossier in full (REQ-CCOL-008)

Implements hydra `woo-citizen-journey` J3.3 to J3.5 and C7: the resident MUST be able to open one dossier and see everything in it.

The `dossiers` page SHALL carry a `detail` block for `myDossiers` after its `collection` block, so the dossier the resident selects shows its title and note, its items through the item list (title, link, note, and "no longer public" for an item whose publication is not public now), and the actions other apps attach to the `collection` schema (pipelinq `askAboutDossier`, dossiq `startWooVerzoek`). The detail card SHALL list only `title` and `description`; the items are the item list's. The `myDossiers` row actions SHALL be `removeFromDossier`, `shareDossier`, `unshareDossier` and `deleteDossier`. `viewDossier` and `noteOnDossier` SHALL stay declared actions but SHALL NOT be row actions, because a table button sends only the row id, and `noteOnDossier` without `itemId` and `note` empties the dossier's note.

#### Scenario: The resident opens a dossier

- **GIVEN** a resident with a dossier holding one public and one depublished item
- **WHEN** they select the dossier on "Mijn dossiers"
- **THEN** the page shows its title and note
- **AND** both items with their notes, the depublished one marked as no longer public
- **AND** the actions to ask a question about the dossier and to start a Woo request
- @e2e exclude covered by tests/Unit/Portal/PortalContributionProviderTest.php::testTheDossierPageShowsTheSelectedDossier (the dossier page has the detail block showing title and note) and tests/Unit/Controller/PortalCollectionControllerTest.php::testPortaliqListsAllItemsOfADossierWithTheDepublishedOneNotPublic (both items, the depublished one `public: false`) (phpunit); the page itself renders in portaliq, and the two actions are declared by pipelinq and dossiq

#### Scenario: No table button empties the note

- **GIVEN** the `myDossiers` collection in the manifest
- **WHEN** portaliq renders its table buttons
- **THEN** none of them is `noteOnDossier` or `viewDossier`
- @e2e exclude covered by tests/Unit/Portal/PortalContributionProviderTest.php::testNoTableButtonOpensOrEmptiesADossier (phpunit)

### Requirement: The share link opens a page on the portal site (REQ-CCOL-009)

Implements hydra `woo-citizen-journey` J3.4: the link a resident hands out MUST open a page a person can read, not raw JSON.

`shareDossier` SHALL answer `link` as the absolute address of `/index.php/apps/portaliq/site?route=/gedeeld-dossier/{token}`, the public page of portaliq's site that reads `GET /api/collections/shared/{token}` and shows it to anyone. `url` SHALL stay the JSON path `/index.php/apps/opencatalogi/api/collections/shared/{token}`.

#### Scenario: The resident shares a dossier

- **GIVEN** a resident's dossier
- **WHEN** they share it
- **THEN** the answer's `link` ends in `/index.php/apps/portaliq/site?route=/gedeeld-dossier/` and the token
- **AND** the answer's `url` is the JSON path with the same token
- @e2e exclude covered by tests/Unit/Controller/PortalCollectionControllerTest.php::testTheSharedLinkWorksWithoutSignInAndStopsWhenRevoked (phpunit)

### Requirement: Removing a portal account deletes that resident's dossiers (REQ-CCOL-007)

Implements hydra `woo-citizen-journey`: Removing a portal account MUST remove the resident's dossiers and saved searches.

When the `portalAccount` object of register `portaliq` changes to `status: removed`, opencatalogi SHALL delete every `collection` and every `savedSearch` whose `owner` is that account's `subjectRef`. A failure SHALL be logged and SHALL NOT fail the account's save.

#### Scenario: A resident removes their account

- **GIVEN** a resident with two dossiers and one saved search
- **WHEN** portaliq marks their account removed
- **THEN** none of those objects exists afterwards
- **AND** another resident's dossier is untouched
- @e2e exclude covered by tests/Unit/Listener/PortalAccountRemovedListenerTest.php::testRemovingTheAccountDeletesThatResidentsObjectsOnly (phpunit)
