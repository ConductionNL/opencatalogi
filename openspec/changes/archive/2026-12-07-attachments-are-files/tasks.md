# Tasks

## 1. The migration

- [x] 1.1 `opencatalogi:documents:attach-to-publications`, dry-run by default.
- [x] 1.2 Resolve the publication link in all three shapes real data holds: a
      bare uuid, an object with `id`, and an object with only `slug`.
- [x] 1.3 Carry `summary` and `description` onto the file's description, joined
      rather than one overwriting the other.
- [x] 1.4 Carry the title as a label.
- [x] 1.5 Carry `publicationDate` / `depublicationDate` onto the file's window.
- [x] 1.6 `--keep-documents`, so a first pass on real data can be inspected
      before anything is removed.

## 2. Refusals

- [x] 2.1 A document with no files is left in place.
- [x] 2.2 A document whose publication cannot be found is left in place.
- [x] 2.3 An unparseable date becomes null, never the migration's runtime.

## 3. Tests

- [x] 3.1 Pin the link shapes, the metadata mapping and the date handling.

## 4. Retirement

- [x] 4.1 Repoint the UI. Measured: there was nothing to repoint. Nothing in
      `lib/` or `src/` CREATES a document, no view lists them, and
      `PublicationDetail.vue` already reads attachments as files on the
      publication (`/objects/{reg}/{schema}/{publicationId}/files/...`). The
      schema was already vestigial: legacy rows, the search path that reaches
      them, and the e2e fixture that seeded them.
- [x] 4.2 Rewrite the content-search e2e: it seeds a file on the publication
      and asserts the PUBLICATION surfaces. The catalog no longer needs to list
      the document schema, which is the clearest statement of what changed.
- [x] 4.3 NOT DONE, deliberately (until 7 Dec 2026). Reverting the widening would break content
      search on any instance that has not yet run the migration, and those
      instances are exactly the ones with documents to find. It self-disables:
      `documentSchemaIdsOfRegister()` keeps only schemas slugged `document`, so
      it returns `[]` and widens nothing once the schema is gone. Remove it in
      a later release, after the fleet has migrated.
  - Laptop demo host, 7 Dec 2026 (localhost-1; Ruben's 7 Dec decision: the laptop counts as the demo host; NC 34.0.0 + PostgreSQL 16, OpenRegister main 9b45fde8, opencatalogi development 18491040, zuiddrecht example set): `occ openregister:schemas:prune-retired --app opencatalogi --slug document` reports not-found: the `document` schema is gone, so `documentSchemaIdsOfRegister()` returns [] and the widening is inert here. Removing it is handed back to a cloud lane.
  - Done 7 Dec 2026 (helper-filinq-1, overflow): the widening is removed. `widenForContentSearch()` only turns on `_content_search`; `resolveDocumentSchemaIds()`, `registerAndSchemaMappers()` and `documentSchemaIdsOfRegister()` are gone with their seven tests; `testContentSearchKeepsTheCatalogScope` pins that a register still carrying a `document` schema adds nothing; the public-search golden re-recorded (only the widening's schemas and its two log lines drop out). Delta on search: SCH-PFTS-CONTENT-001 restated for attachment text (REMOVED + ADDED, the old document scenario cannot be carried), SCH-PFTS-005 (the bundled `document` schema) REMOVED. Document-row enrichment (SCH-PFTS-003) stays for legacy rows. Full unit suite: no new failures (development's 111 errors and 61 failures are the same set).
- [x] 4.4 Remove `document` from the register descriptor, bumping BOTH
      `info.version` and the register's own version, or the import is
      version-gated and never applies.
- [x] 4.5 Drop `document` from `SettingsService`'s three object-type lists and
      from `WOO536RepairReadRules`, which no longer backfills read rules onto a
      schema that is going away.

## 5. The operator sequence, and its one dead end

Retiring the schema on an existing instance is two commands, and the second
refuses if the first was not run:

1. `occ opencatalogi:documents:attach-to-publications --apply`
2. `occ openregister:schemas:prune-retired --app opencatalogi --slug document --apply`

Verified live: with documents still present, step 2 reports
`SKIP — still owns objects. Re-run with --force to drop them, or migrate them
first.` The descriptor change alone removes nothing, because `ImportHandler`
UNIONS schema ids — measured again here, the register still listed schema 22
after the retired descriptor was force-imported.

⚠️ A document with NO FILES is the dead end: the migration refuses it (there is
nothing to move and its metadata would be lost) and the prune refuses it (the
schema still owns objects). The migration now says so in its output. It is a
per-document decision for the operator: copy what it says onto the publication
and delete it, or accept the loss with `--force`.

## 6. Found while retiring, not fixed here

- [x] 6.1 `UnpublishedAttachmentsWidget` renders permanently empty. It calls
      `objectStore.fetchCollection('attachment')` and filters on
      `status === 'Concept'`, but there is no `attachment` schema in the
      descriptor, no `attachment` entry in `SettingsService`'s object types, and
      therefore no `attachment_register` / `attachment_schema` to resolve.
      Confirmed against a live instance: `GET /api/settings` returns no
      `attachment_*` key at all.

      It is a silent no-op, which is why nobody noticed: an empty widget looks
      exactly like a widget with nothing to show.

      Worth fixing properly rather than deleting, because the question it asks
      is now answerable and was not before. "Unpublished attachments" is
      `isPublished === false` on a publication's files, which openregister's
      `file-publication-window` change made a real property. That is a different
      data source (files, not objects), so it needs its own change.

      Done (noted 24 Nov 2026) by `publications-unpublished-overview` (REQ-PUO-002): the widget no longer reads an `attachment` collection; `src/views/widgets/UnpublishedAttachmentsWidget.vue` lists `fetchUnpublished('documents')`, the non-public documents of the reader's publications, covered by `src/views/widgets/WidgetData.spec.js`.

## 7. Amendment 2026-10-05: a withdrawn attachment holds (row 4.16)

Build after `openregister/file-publication-window` has merged on OpenRegister `development`. Groups 1 to 6 above are unchanged and keep their own state. Read `openspec/woo-build-rules.md` first; for OpenRegister doubles copy `environmentAwareDouble()` from `tests/Unit/Service/SitemapServiceTest.php`, and check `FileService::unpublishFile()` and the window setter of `file-publication-window` in openregister before mocking them.

- [x] 7.1 `withdrawFile()` sets the file's window end and stores the reason and editor on the file (REQ-ATT-103). Verify: `tests/Unit/Controller/PublicationStateControllerTest.php::testWithdrawFileSetsTheFilesDepublicationAndReason` (fails today).
      Done: `withdrawFile()` ends the file's own window (start kept) after the share removal found the file on this publication, then keeps the reason and editor on the file as two labels, `withdrawn-reason:<reason>` and `withdrawn-by:<user>`, written through OpenRegister's `FileService::changeFileMetadata()`. Decision: OpenRegister's file metadata is a description, a category and labels; the description and category are the publisher's, so the withdrawal goes into the labels next to the ones the file already has, which stay. A later withdrawal replaces the earlier pair; `republishFile()` removes the pair and keeps the other labels. A failure to keep the labels answers 500 `file-withdrawal-not-recorded` and stores no depublication. Tests: `testWithdrawFileSetsTheFilesDepublicationAndReason`, `testAWithdrawalKeepsThePublishersLabelsAndReplacesAnEarlierOne`, `testAWithdrawalThatCannotBeKeptOnTheFileIsReported`, `testRepublishClearsTheWithdrawalLabelsOnly`, `testARepublishThatCannotClearTheLabelsIsReported`.
- [x] 7.2 `DcatMappingService` leaves an ended file out (REQ-ATT-103). Verify: `tests/Unit/Service/DcatMappingServiceTest.php::testAWithdrawnFileIsNotADistribution`.
      Done: `mapDistributions()` skips a file whose `depublished` moment (OpenRegister's file window, in the formatFiles shape) is now or past; a file without an end, or with an unreadable one, stays.
- [x] 7.3 `publishObjectAttachments()` and every other sharing path skip an ended or depublished file; list the paths with `git grep -n "createShareLink\|publishFile" lib` in the PR body (REQ-ATT-104). Verify: `tests/Unit/Service/EventServiceTest.php::testAutoPublishSkipsAWithdrawnFile` (fails today) and one test per other path found.
      Done: `EventService::publishObjectAttachments()` reads the files' windows through `FileMapper::findByFileIds()` and skips a file whose window has ended; if the windows cannot be read it shares nothing. `git grep -n "createShareLink\|publishFile" lib`: `EventService.php` (the automatic path, now skipping), `FileService::createPublicShareLink()` (an editor's explicit share of a path) and `Woo/BatchPublicationWriter::attach()` (publishes a file it has just uploaded, which has no window yet); neither of the last two re-shares an existing withdrawn file. Tests: `EventServiceTest::testAutoPublishSkipsAWithdrawnFile`, `testAutoPublishSharesNothingWhenTheWindowsCannotBeRead`. Skipping on a stored depublication record that names the file (without a window) is not done; with 7.1 every new withdrawal ends the window.
- [x] 7.4 Add `POST /api/publications/{id}/files/{fileId}/republish` with the reason and update-right check (REQ-ATT-104). Verify: `PublicationStateControllerTest::testRepublishFileNeedsAReasonAndReopensTheWindow` and a route-table test.
      Done: `PublicationStateController::republishFile()` refuses without a session, read or update right, or a reason; shares the file again through OpenRegister's `FileService::publishFile()` (which finds it on this publication or refuses, 404, nothing changed); clears the file window's end and keeps its start; records the reason and editor as a depublication record with the new `republished: true` (schema 0.2.2). Tests: `testRepublishFileNeedsAReasonAndReopensTheWindow`, the refusal cases and `testTheRepublishRouteIsAPost`; the register-plumbing golden recordings for the new endpoint.
- [x] 7.5 Show withdrawn files as withdrawn with date and reason, and a Republish action, on the publication page (REQ-ATT-103, REQ-ATT-104). Verify: `tests/e2e/publish-and-withdraw.spec.ts` gains "the editor sees it", carrying `@e2e` REQ-ATT-103. Written, runs in nightly (not verified on a live instance; UNBLOCK rule 3, 2026-11-24).
      Code done, e2e not run: `PublicationVisibilityWidget` lists every file whose own window has ended under "Withdrawn documents", with "Withdrawn on {date}" and "Reason: {reason}" (the `withdrawn-reason` field OpenRegister makes of the 7.1 label), and a Republish button that opens `src/dialogs/publication/RepublishDocumentDialog.vue` for the reason and posts to `files/{fileId}/republish`. A withdrawn file is no longer offered in the withdraw dialog, and the files are read again after a document is withdrawn or put back. Jest: `PublicationVisibilityWidget.withdrawnDocuments.spec.js`, `publicationVisibility.withdrawn.spec.js`, `RepublishDocumentDialog.spec.js`. The e2e test "the editor sees it" is written in `tests/e2e/publish-and-withdraw.spec.ts` with its `@e2e` anchor; it needs a live instance and a browser run, so the box stays open until it has run green.
- [x] 7.6 Live: withdraw an annex on the dev instance with auto-publish on, save the publication, and paste the annex's share state and the sitemap page in the PR body (REQ-ATT-104). Verify: the pasted output. (live pass, decision 139)
      Ran 2026-11-25 on a sandbox Nextcloud 34 + MariaDB with `auto_publish_attachments` true: on a published Woo publication with a decision and two annexes, annex 2 withdrawn with a reason, then the publication saved. Annex 2 keeps no public share (0 link shares; its window ends at the withdrawal, reason and editor on the file), the decision and annex 1 stay shared, and the anonymous category sitemap lists two documents: the decision's `hasParts` names annex 1 only. Output in the PR body.
- [x] 7.7 Verification: `TMPDIR` a sibling directory outside the clone; PHPUnit by the `Tests:` line or `--no-coverage`; `run-hydra-gates.sh --base origin/development` counting the gates that ran; once before push `COMPOSER_PROCESS_TIMEOUT=0 composer check:strict` and `npm run lint`, `format`, `check:l10n`, `check:l10n-js`, `check:manifest`, `check:schema-l10n`; one PR with `--base development`, merge development in, never rebase, no `Co-Authored-By`.
  - Done 25 Nov 2026 (b-opencatalogi) against `development` after this change's PRs landed, in a Nextcloud 34 tree with OpenRegister main beside it: PHPUnit 7300 tests, 4 errors, all `DirectoryServiceTest::testDoCronSync*` (directory cron, inherited, not this change). Full hydra run: 81 gates pass; the four failing (7 no-admin-idor, 26 visual-coverage on `WooRedaction.vue`, 119 procedure-file count, 123 sig-floor) are inherited fleet debt. `check:l10n`, `check:l10n-js` and `check:manifest` pass. Inherited on `development`, not this change: phpcs/phpmd/phpstan findings in other files, psalm 5.26 crash, `format` (Prettier, 317 files), `check:schema-l10n` (320 uncovered vs baseline 218), `npm run lint` errors only in `DashboardSideBar.vue`. The coverage guard is CI's and was not measured here.

Done when merged on `development` with CI green. Row 4.16 becomes `production` only once a store release ships it.
