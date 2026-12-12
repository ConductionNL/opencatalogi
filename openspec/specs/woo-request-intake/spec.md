---
status: in-progress
---

# Woo request intake and the statutory term

## Purpose

This stack used to assume a Woo request already existed somewhere else. A disclosure batch carried a `caseReference`, and that reference was a foreign key to a number nothing here minted, so there was no request for a statutory term to attach to.

The request is minted here. The term is armed on OpenRegister's term engine, which already rolls a deadline off a non-working day, bounds an extension, holds elapsed time across a suspension, and recomputes a stored deadline when the working calendar changes. Nothing in this app computes a date.

Since the hand-over to dossiq (REQ-WHD-001 to REQ-WHD-006, archived 2026-12-07), dossiq mints every new request and arms its term; OpenCatalogi forwards the portal's requests and keeps the requests stored here read-only. REQ-WRI-001 to REQ-WRI-008 describe those stored requests and the intake as it was before the hand-over.

## Requirements

### Requirement: A Woo request is a record of its own (REQ-WRI-001)
The system MUST store a Woo request as a record carrying the reference the requester quotes, the day it was received, what was asked for, the requester's contact details, and a state.

**Priority:** Must **Status:** Implemented

#### Scenario: a request arrives and is minted
<!-- @e2e exclude HTTP intake contract read by the portal; OpenCatalogi has no officer screen for Woo requests (REQ-WRS-001) -->
- GIVEN a request that says what information is asked for
- WHEN it is received
- THEN the system MUST store it with a minted reference, the moment of receipt, and the state `received`

#### Scenario: a request that asks for nothing is refused
<!-- @e2e exclude HTTP intake contract read by the portal; OpenCatalogi has no officer screen for Woo requests (REQ-WRS-001) -->
- GIVEN a request with no requested information
- WHEN it is received
- THEN the system MUST refuse it rather than storing a request a term would be counted against for nothing

### Requirement: A statutory term is armed when a request is received (REQ-WRI-002)
The system MUST arm a statutory term of four weeks from receipt on the consumed term engine, bounded at one extension, and MUST NOT compute the date itself.

**Priority:** Must **Status:** Implemented

#### Scenario: the term is armed on the engine
<!-- @e2e exclude term configuration handed to the OpenRegister term engine, server to server -->
- GIVEN a request that has just been stored
- WHEN its term is armed
- THEN the configuration handed to the engine MUST declare 28 calendar days from the receipt moment, a legal effect of `wettelijk`, a roll to the next working day, and an extension bound of one

#### Scenario: the engine is unavailable
<!-- @e2e exclude term configuration handed to the OpenRegister term engine, server to server -->
- GIVEN the term engine cannot be reached
- WHEN a request is received
- THEN the request MUST still be stored, and the response MUST say the term was not armed rather than quoting a due date nobody computed

### Requirement: The term is extended once and a second extension is refused (REQ-WRI-003)
The system MUST allow one extension of two weeks and MUST refuse a second, with a status code that survives the response pipeline.

**Priority:** Must **Status:** Implemented

#### Scenario: the first extension is granted
<!-- @e2e exclude HTTP contract of the extension route (409/400); no officer screen in OpenCatalogi (REQ-WRS-001) -->
- GIVEN a request with a running term and no extension yet
- WHEN an extension is asked for with a rationale
- THEN the term MUST be extended by 14 days and the extension count MUST read 1

#### Scenario: the second extension is refused
<!-- @e2e exclude HTTP contract of the extension route (409/400); no officer screen in OpenCatalogi (REQ-WRS-001) -->
- GIVEN a request whose term has already been extended once
- WHEN a second extension is asked for
- THEN the system MUST answer 409 Conflict and MUST NOT extend the term

#### Scenario: an extension without a rationale is refused
<!-- @e2e exclude HTTP contract of the extension route (409/400); no officer screen in OpenCatalogi (REQ-WRS-001) -->
- GIVEN a request with a running term
- WHEN an extension is asked for with no rationale
- THEN the system MUST answer 400 Bad Request

### Requirement: The term pauses while clarification is awaited (REQ-WRI-004)
The system MUST suspend the term while clarification is awaited and resume it when the clarification arrives, using the engine's suspended state so the elapsed time is held rather than the moment.

**Priority:** Must **Status:** Implemented

#### Scenario: the term is suspended
<!-- @e2e exclude HTTP contract of the suspension route (400); no officer screen in OpenCatalogi (REQ-WRS-001) -->
- GIVEN a request with a running term
- WHEN clarification is asked for with a reason
- THEN the term MUST read `suspended`, the request MUST read `awaiting_clarification`, and the term MUST report no due moment while it is held

#### Scenario: the term resumes
<!-- @e2e exclude HTTP contract of the suspension route (400); no officer screen in OpenCatalogi (REQ-WRS-001) -->
- GIVEN a request whose term is suspended
- WHEN the clarification arrives
- THEN the term MUST read `armed` again and MUST report a due moment projected from the unconsumed remainder

#### Scenario: a suspension without a reason is refused
<!-- @e2e exclude HTTP contract of the suspension route (400); no officer screen in OpenCatalogi (REQ-WRS-001) -->
- GIVEN a request with a running term
- WHEN a suspension is asked for with no reason
- THEN the system MUST answer 400 Bad Request

### Requirement: The requester is told the reference and the due date at intake (REQ-WRI-005)
The system MUST answer an intake with the reference and the due date, in the same response.

**Priority:** Must **Status:** Implemented

#### Scenario: the receipt carries the clock
<!-- @e2e exclude HTTP intake response read by the portal; no page in OpenCatalogi -->
- GIVEN a request whose term was armed
- WHEN the intake answers
- THEN the response MUST carry the reference, the moment of receipt, the due date, the term in days, and the legal ground

#### Scenario: the receipt is honest when no term was armed
<!-- @e2e exclude HTTP intake response read by the portal; no page in OpenCatalogi -->
- GIVEN a request whose term could not be armed
- WHEN the receipt is read
- THEN it MUST report that the term was not armed rather than leaving the due date quietly empty

### Requirement: Terms met and missed are reported (REQ-WRI-006)
The system MUST report, over the stored requests, which terms were met, which were missed, which are still running and which are suspended.

**Priority:** Must **Status:** Implemented

#### Scenario: a decision inside the term is met
<!-- @e2e exclude report computed by the API; no officer screen in OpenCatalogi (REQ-WRS-001) -->
- GIVEN a request decided on or before its due date
- WHEN the report is read
- THEN that request MUST count as met

#### Scenario: an overdue undecided request is missed
<!-- @e2e exclude report computed by the API; no officer screen in OpenCatalogi (REQ-WRS-001) -->
- GIVEN an undecided request whose due date has passed
- WHEN the report is read
- THEN that request MUST count as missed rather than as still running

#### Scenario: nothing decided yet reports no share
<!-- @e2e exclude report computed by the API; no officer screen in OpenCatalogi (REQ-WRS-001) -->
- GIVEN no request has been decided
- WHEN the report is read
- THEN the met share MUST be absent rather than reading as full compliance

### Requirement: A request may produce a batch and a batch works without a request (REQ-WRI-007)
The system MUST let a request record the disclosure batch it produced, and MUST keep a batch working when no request exists.

**Priority:** Must **Status:** Implemented

#### Scenario: a batch is attached to a request
<!-- @e2e exclude server-side link between request and batch; no officer screen in OpenCatalogi (REQ-WRS-001) -->
- GIVEN a request in the state `received`
- WHEN a batch is attached
- THEN the request MUST record the batch and move to `in_progress`

#### Scenario: a batch stands on its own
<!-- @e2e exclude server-side link between request and batch; no officer screen in OpenCatalogi (REQ-WRS-001) -->
- GIVEN a batch created with a case reference and no request
- WHEN it is read
- THEN it MUST behave exactly as before, with no request required

### Requirement: A Woo request delivered by the portal arms its term (REQ-WRI-008)

A Woo request portaliq delivers MUST go through the same intake as the API: opencatalogi mints the reference and arms the statutory term. The answer MUST say whether the term runs, and MUST NOT carry a due date when it does not.

#### Scenario: the portal delivers a request and the term is armed
- GIVEN a citizen sent a Woo request through a portal form bound to `wooRequest`
- WHEN portaliq calls `receiveWooRequest()` with the answers and the moment they were sent
- THEN a request is stored with a minted `WOO-` reference, received at that moment
- AND its term is armed and stored on it
- AND the answer is `armed` with the due date
- @e2e exclude backend call between two apps from a background job; pinned by `WooRequestIntakeTest`

#### Scenario: the term cannot be armed
- GIVEN the term engine is unavailable or refuses
- WHEN portaliq delivers a request
- THEN the request is stored, and the answer is `not-armed` with no due date and the reason
- @e2e exclude backend call between two apps from a background job; pinned by `WooRequestIntakeTest`

### Requirement: The wooRequest schema accepts dossiq's import stamp (REQ-WHD-001)

The `wooRequest` schema SHALL declare `migratedTo` (string, `format: uuid`, the dossiq case uuid) and `migratedAt` (string, `format: date-time`), with its version bumped, in the same release as REQ-WHD-002. A save that sets only these two keys on a stored request SHALL be accepted.

#### Scenario: dossiq's stamp is stored, not dropped
<!-- @e2e exclude Schema contract for a cross-app write. WooRequestMigrationStampTest::testTheImportStampIsDeclaredOnTheRequest checks that both keys are declared in the register fragment with the right type and format, optional, in schema version 0.2.0. No test saves the stamp through ObjectService and reads it back: the unit suite has no OpenRegister, so the save itself is proven only by dossiq's import against a live instance. -->

- **GIVEN** a stored `wooRequest` WOO-2026-A1B2C3
- **WHEN** it is saved with `migratedTo` a case uuid and `migratedAt` now, as dossiq's import does
- **THEN** reading it back returns both values

### Requirement: A new request is forwarded to dossiq and minted only there (REQ-WHD-002)

`OCA\OpenCatalogi\Service\Disclosure\DossiqRequestForward::forward(array $answers, string $receivedAt, string $origin): array` SHALL, when the app `dossiq` is enabled and `OCA\Dossiq\Woo\WooRequestIntake` resolves from the container, call `receive(answers: $answers, receivedAt: $receivedAt, origin: $origin)` and answer dossiq's `outcome`, `requestId`, `reference`, `dueAt`, `message` and `caseUrl` unchanged. `PortalContributionProvider::receiveWooRequest()` SHALL call it with origin `portal-form` and answer the first five keys; `WooRequestController::receive()` SHALL call it with origin `opencatalogi`. Neither SHALL call `WooRequestIntake::receive()` or `StatutoryTerm::arm()` of OpenCatalogi while dossiq is installed. When the call throws, or the answer lacks any of the five keys or one is not a string, the forward SHALL answer `outcome` `unavailable`, empty ids and a message that the request was not received and can be sent again, and SHALL log the cause. Nothing SHALL be stored in OpenCatalogi in any case.

#### Scenario: A portal request is armed in dossiq
<!-- @e2e exclude Cross-app call; proven by DossiqRequestForwardTest::testAPortalRequestIsForwardedWithPortalFormOrigin, which asserts the exact method, named arguments and origin on a double of OCA\Dossiq\Woo\WooRequestIntake shaped from dossiq's REQ-WTO-001, and by the live check in tasks 2.4. -->

- **GIVEN** dossiq installed
- **WHEN** portaliq calls `receiveWooRequest(['requestedInformation' => 'Alle adviezen over de Stationsweg 2025', 'requesterName' => 'J. de Vries', 'requesterEmail' => 'j@example.nl'], '2026-11-27T10:15:00+01:00')`
- **THEN** dossiq's `receive()` is called with those answers, that moment and origin `portal-form`
- **AND** the answer carries dossiq's `outcome` `armed`, its case reference and `dueAt` 2026-12-28
- **AND** no `wooRequest` object is created in OpenCatalogi

#### Scenario: The forward fails
<!-- @e2e exclude Fail-closed path; proven by DossiqRequestForwardTest::testAThrowingForwardAnswersUnavailableAndStoresNothing and ::testAnAnswerMissingAKeyIsUnavailable. -->

- **GIVEN** dossiq installed and a `receive()` that throws
- **WHEN** a request is received
- **THEN** the answer is `unavailable` with a message to send it again
- **AND** nothing is stored in either app

### Requirement: Every stored request is migrated with its term, and OpenCatalogi's timer is stopped after (REQ-WHD-003)

A repair step `OCA\OpenCatalogi\Repair\HandWooRequestsToDossiq`, registered post-migration in `appinfo/info.xml`, SHALL, when dossiq is installed, call `OCA\Dossiq\Woo\OpenCatalogiWooImport::run(dryRun: false)`. For each entry of `migrated` it SHALL cancel OpenCatalogi's own term timer for that request through OpenRegister's `FlowTimerService::cancelForSubject()` with the request as subject and the reason "moved to dossiq case <caseId>". It SHALL store `unmigrated` and `failed` in app config (`woo_requests_unmigrated`, `woo_requests_failed`) with the moment, and the Woo readiness check and the Woo settings section SHALL show them. It SHALL be safe to run again. A request listed in `failed` keeps its OpenCatalogi timer.

#### Scenario: A running request moves and only one term runs
<!-- @e2e exclude Repair step across two apps; proven by HandWooRequestsToDossiqTest::testMigratedRequestsHaveTheirOwnTimerCancelledAndFailedOnesKeepIt, which drives the step with a double of OpenCatalogiWooImport answering REQ-WTO-004's exact keys. -->

- **GIVEN** two stored requests, of which dossiq's import migrates one and fails the other
- **WHEN** the repair step runs
- **THEN** OpenCatalogi's timer of the migrated request is cancelled and the failed one's still runs
- **AND** `woo_requests_unmigrated` is 1

#### Scenario: The import answers in a shape we do not expect
<!-- @e2e exclude Fail-closed path; proven by HandWooRequestsToDossiqTest::testAnUnexpectedAnswerCancelsNothing. -->

- **GIVEN** an import answer without `migrated`
- **WHEN** the step runs
- **THEN** no timer is cancelled and the step reports the answer as unreadable

### Requirement: With nothing left to migrate, the request schema is read-only (REQ-WHD-004)

When `woo_requests_unmigrated` is 0 after a successful run, the step SHALL set `woo_requests_read_only` to true. While it is true, a listener on `ObjectCreatingEvent` and `ObjectUpdatingEvent` for the `wooRequest` schema SHALL refuse every create and every update except one that changes only `migratedTo` and `migratedAt`. The request write routes (`receive` without dossiq, `extend`, `pause`, `resume`, `attachBatch`) SHALL answer 410 naming dossiq.

#### Scenario: A read-only request cannot be changed
<!-- @e2e exclude Pre-save refusal; proven by WooRequestReadOnlyListenerTest::testAnUpdateIsRefusedButTheStampIsAccepted, built on the real events. -->

- **GIVEN** `woo_requests_read_only` true
- **WHEN** a caller changes a request's status, and the import writes a stamp
- **THEN** the change is refused and the stamp is stored

### Requirement: Without dossiq, OpenCatalogi takes no Woo requests (REQ-WHD-005)

When dossiq is not installed, the seven routes under `/api/woo/requests` SHALL answer 404, `PortalContributionProvider::receiveWooRequest()` SHALL answer `outcome` `unavailable` with the message "Woo requests are handled by dossiq, which is not installed.", and OpenCatalogi's Woo settings section SHALL say that Woo requests are handled by dossiq, which is not installed, with a link to install it from the app store. Publishing decisions and documents SHALL work as before.

#### Scenario: An installation without dossiq

- **GIVEN** an instance with OpenCatalogi and without dossiq
- **WHEN** an administrator opens the Woo settings
- **THEN** the page says Woo requests are handled by dossiq, which is not installed, and links to install it
- **AND** `POST /apps/opencatalogi/api/woo/requests` is refused with 404 or 405 and creates nothing: no route accepts it since REQ-WHD-006, and the public catalogue read `GET /api/{catalogSlug}/{id}` matches the same path, so the router answers 405 for any other method

#### Scenario: Publishing still works without dossiq
<!-- @e2e exclude Regression contract; proven by the existing WooServiceTest::testPublishBatch* cases running with dossiq absent. -->

- **GIVEN** no dossiq
- **WHEN** an officer publishes a Woo batch
- **THEN** the publication is public as before

### Requirement: The release after removes OpenCatalogi's intake (REQ-WHD-006)

In the release after the one that ships REQ-WHD-001 to REQ-WHD-005, OpenCatalogi SHALL remove `WooRequestController`, its routes, `WooRequestIntake`, `StatutoryTerm`, `WooRequestService::receive()` and the term arming, and SHALL keep the `wooRequest` schema read-only for the record. The removal PR SHALL be opened only when the readiness data shows `woo_requests_unmigrated` 0 on the instances the organisation runs, stated in the PR body.

#### Scenario: The routes are gone
<!-- @e2e exclude Route table contract; proven by RouteRemovalTest::testNoWooRequestRouteRemains in the removal PR. -->

- **WHEN** `appinfo/routes.php` is read after the removal
- **THEN** no route name starts with `wooRequest#`

### Requirement: OpenCatalogi offers no officer screen for Woo requests (REQ-WRS-001)

`src/manifest.json` SHALL contain no page, menu entry or dashboard widget whose register or schema resolves to the `wooRequest` schema, and no page whose route or id names a Woo request (`woo-request`, `wooRequest`, `requests` under `/woo`, or `verzoek`). The Woo request screens are dossiq's: `DqWooVerzoeken` for the list and `DqCase` for one request. The parity rows `wr-request-record` and `wr-search-sources` in `openspec/parity/capabilities.json` SHALL carry `screen` `{board: null, reason: ...}` naming those dossiq boards, and SHALL name no OpenCatalogi board.

#### Scenario: The manifest has no Woo request page
<!-- @e2e exclude Manifest contract; proven by tests/Unit/AppInfo/NoWooRequestScreenTest.php::testTheManifestHasNoWooRequestPage, which reads src/manifest.json and fails when a page, menu item or widget points at the wooRequest schema or a request route. -->

- **WHEN** the shipped `src/manifest.json` is read
- **THEN** no page, menu item or widget points at the `wooRequest` schema
- **AND** no page route or id names a Woo request

#### Scenario: The request rows point at dossiq
<!-- @e2e exclude Matrix data; proven by NoWooRequestScreenTest::testTheRequestRowsPointAtDossiq, which reads openspec/parity/capabilities.json. -->

- **WHEN** the rows `wr-request-record` and `wr-search-sources` are read
- **THEN** each has `screen.board` null and a reason naming `DqWooVerzoeken` or `DqCase`

### Requirement: A disclosure batch names the dossiq Woo case it answers (REQ-WRS-002)

A disclosure batch SHALL name the Woo request it answers through `caseReference`, the reference of the dossiq case. The batch form SHALL ask for that reference and SHALL offer no picker of OpenCatalogi `wooRequest` objects. A batch with a `caseReference` and no OpenCatalogi request SHALL work as before (REQ-WRI-007). The route `POST /api/woo/requests/{requestId}/batch` is removed with the other request routes by `woo-request-intake-hands-over-to-dossiq` (REQ-WHD-006), not here.

#### Scenario: A batch is created for a dossiq case
<!-- @e2e exclude Existing batch behaviour; proven by WooServiceTest, which creates a batch with caseReference WOO-2026-009 and no request. The board OcCreateWooBatch draws the form without a request picker. -->

- **GIVEN** a dossiq Woo case with reference WOO-2026-037
- **WHEN** an officer creates a batch with `caseReference` WOO-2026-037
- **THEN** the batch is stored with that reference
- **AND** no OpenCatalogi request is read or written

### Requirement: dossiq publishes the Woo decision and its documents as one publication (REQ-WRS-003)

The `publication` schema SHALL keep declaring `caseReference`, `publicationKind`, `wooCategory` and `period`, which dossiq's `WooPublicationService::buildPayload()` sends. A publication dossiq creates SHALL carry `publicationKind` `woo-besluit` and the dossiq case reference in `caseReference`. Its disclosable documents arrive as files on the publication, not as separate objects. OpenCatalogi SHALL publish it like any other publication. It SHALL tell the source where it went and when it is public through `publication-tells-its-source`. It SHALL record withheld documents only through `WithheldDocuments::record()` (`woo-decision-shows-what-was-withheld`).

#### Scenario: The publication keeps every key dossiq sends
<!-- @e2e exclude Schema contract for a cross-app write; proven by tests/Unit/Settings/WooJourneyRegisterTest.php::testADecisionPublicationIsAccepted, which validates dossiq's payload shape against the shipped publication schema, and by dossiq's WooPublicationService tests on the sending side. -->

- **GIVEN** the shipped register fragments
- **WHEN** dossiq publishes a Woo decision for case 2026-0082 in category infocat014
- **THEN** the publication schema accepts `caseReference` 2026-0082, `publicationKind` `woo-besluit` and `wooCategory` infocat014
- **AND** none of those keys is undeclared

### Requirement: The requester follows a Woo request in portaliq, not in OpenCatalogi (REQ-WRS-004)

OpenCatalogi SHALL show a requester no status, term or document of a Woo request. The requester follows and works on the request in portaliq Mijn zaken, on the dossiq case (`portaliq/woo-dossier-in-my-cases`). "Mijn dossiers" SHALL keep the dossiq action that starts a Woo request from a dossier, and SHALL keep listing the publication once dossiq has published it.

#### Scenario: A dossier starts a request and shows the result
<!-- @e2e exclude Citizen journey across three apps; the dossier side is covered by citizen-collections e2e, the case side by portaliq's woo-dossier-in-my-cases e2e. -->

- **GIVEN** a resident with a dossier in Mijn dossiers
- **WHEN** she starts a Woo request from it
- **THEN** dossiq opens the case and Mijn zaken lists it
- **AND** once dossiq publishes the decision, the dossier lists the publication
