# Tasks: woo-document-assessment-screen

Read `design.md` first (D1 lists what each board shows) and `openspec/woo-build-rules.md`. Build on `woo-redaction-pipeline` as it is on development: `WooService::updateAssessment()`, `DocumentRedactor`, `BatchPublicationWriter`. For OpenRegister doubles copy `environmentAwareDouble()` from `tests/Unit/Service/SitemapServiceTest.php`.

## 1. Navigation

- [x] 1.1 Add `rowRoute: "WooBatchDetail"` to the `WooBatches` page in `src/manifest.json` (REQ-WDA-001). Verify: `npm run check:manifest`; e2e step in 5.1.
- [x] 1.2 Make the inventarislijst downloads on the batch page work: `appinfo/routes.php` registers `woo#inventarislijst` as POST while `WooBatchDetail.vue` links to it with a GET, so both buttons answer 405. Serve the route on GET, and make the PDF/A button return a PDF, not HTML (woo-transparency "Inventarislijst generation"). Verify: a PHPUnit test on the route verb and the PDF content type; e2e step in 5.1 downloads both files. Row `wr-inventory` goes back to `built` when this is done.

## 2. Queue

- [x] 2.1 Load the batch's assessments in `src/views/woo/WooBatchDetail.vue` through `useObjectStore` on the `wooAssessment` schema, filtered on `caseReference`; render the four columns with counts and cards (title, type, size, ground chip) as board `OcWooBatch`; remove the Deck note and its warning card (REQ-WDA-002).
- [x] 2.2 Add `src/dialogs/WooAssessmentDialog.vue` (ADR-004): grounds from `GET /api/woo/weigeringsgronden` in an `NcSelect` with `inputLabel`, at least one required (REQ-WDA-002).
- [x] 2.3 Save a move with `PUT /api/woo/batches/{batchId}/documents/{docId}`; on refusal put the card back and show the message; show `redactionStatus` and `redactionMessage` on partly public cards; card action menu with Move to, Preview and Redact; a live region announcing moves (REQ-WDA-002). Verify: 5.1.

## 3. Human verification

- [x] 3.1 Register fragment `lib/Settings/register.d/woo-redaction-verification.json` adding `redactionVerifiedBy` and `redactionVerifiedAt` to `wooAssessment`, version bumped (REQ-WDA-004). Verify: `tests/Unit/Settings/WooRedactionVerificationFragmentTest.php` loads the fragment; clean `occ app:enable` imports it.
- [x] 3.2 `WooController::verifyRedaction()` and route `POST /api/woo/batches/{batchId}/documents/{docId}/verify-redaction`, through `WooService::verifyRedaction()`: requires `redactionStatus: verified` and a matching hash, else 409; `updateAssessment()` clears both fields when the redaction changes (REQ-WDA-004). Verify: `tests/Unit/Controller/WooControllerTest.php::testVerifyRedactionNeedsAVerifiedFile`, `tests/Unit/Service/WooServiceTest.php::testVerifyRedactionIsClearedByANewAssessment`; hydra route-auth and route-reachability gates.
- [x] 3.3 `DocumentRedactor::assertPublishable()` and `unredacted()` refuse and list a `deels_openbaar` document without `redactionVerifiedBy` with the reason "redaction not checked by a person" (REQ-WDA-004). Verify: `tests/Unit/Service/Woo/DocumentRedactorTest.php::testAnUncheckedRedactionBlocksThePublish` (fails today).

## 4. Redaction page

- [x] 4.1 Page `WooRedaction` at `/woo/:id/documents/:docId` in `src/manifest.json`, component `src/views/woo/WooRedaction.vue` as board `OcLakken`: header chips, meta line, three steps, Redacted version / Original in the Nextcloud viewer, redactions list from OpenRegister's entity relations with kept and rejected counts and links to OpenRegister, the not-verified notice, Mark redaction verified (REQ-WDA-003, REQ-WDA-004).

## 5. Tests, strings, verification

- [x] 5.1 e2e `tests/e2e/woo-document-assessment.spec.ts` on a seeded batch (three documents, one fixture PDF holding a name): open the batch from `/woo`, move a card to Partly public with a ground, move one with the keyboard, refuse a move without a ground, open the redaction page, switch versions, mark verified, see the document leave the blocked list. Carries `@e2e` for every scenario of REQ-WDA-001 to REQ-WDA-004 that has no exclusion. Written, runs in nightly (not verified on a live instance; UNBLOCK rule 3, 2026-11-24).
  - Written: `tests/e2e/woo-document-assessment.spec.ts` (5 tests). It seeds a three-document batch through `POST /api/woo/batches`. The redaction-page test skips when no redaction pipeline produced a redacted file. Not run here: it needs a live instance.
- [x] 5.2 nl and en strings for the board labels in `l10n/`; `npm run check:l10n`.
- [ ] 5.3 Live: on the dev instance assess one PDF as partly public, verify it, publish the batch, and paste the publish response in the PR body.
  - 28 Nov 2026 (b-opencatalogi, Nextcloud 34.0.6 + PostgreSQL 16, OpenRegister main dc43417a, opencatalogi development, OpenRegister file settings: entity recognition on with the regex method, extraction scope all, immediate): a batch with one PDF holding a name, an e-mail address and a phone number, extracted (OpenRegister found the e-mail and the phone number; on the first PDF it also read "2027" as a phone number), assessed `deels_openbaar` on 5.1.2.e. Redaction failed closed every time, as it must: the assessment stays `redactionStatus: failed`, `anonymizedDocument` empty, nothing publishable. The cause is OpenRegister's `PdfTextReplacer`, on three PDF shapes: a hand-written uncompressed PDF with Helvetica (`streams_scanned: 0`, 3 residuals), an mPDF PDF with embedded subset CID fonts (`encoding_dict_unhandled: 1`, 2 residuals) and an mPDF PDF with core Type 1 fonts (`PdfAnonymisationException`). Not ticked: this needs a PDF shape OpenRegister's replacer handles (its own fixture `tests/fixtures/pdf/testdoc.pdf` has WinAnsi TrueType subsets, as Word writes them), or a wider replacer. Noted for the OR lanes.
- [ ] 5.4 Diff check while building; once before push `COMPOSER_PROCESS_TIMEOUT=0 composer check:strict`, then `npm run lint`, `format`, `check:manifest`; hydra gates `--scope-to-diff` (modal-isolation, nc-input-labels, route-auth). One PR `--base development`, closes opencatalogi#1604.
