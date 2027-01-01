# Design: the WOO batch detail as manifest config

## Decisions
- **One route, two widgets of the library.** The detail page owns `/woo/:id`. The queue is the library's board view over `wooAssessment`, filtered on `caseReference` taken from the batch, so the page keeps reading the queue through OpenRegister as it does today.
- **The drop is a declared call, not a handler.** The board's `onDrop` is `PUT /apps/opencatalogi/api/woo/batches/@route.id/documents/@row.id` with the body `{ assessment: @column, weigeringsgronden: <dialog answers> }`. The refusal grounds dialog is the drop's own form, shown only for the columns that need grounds (`needsGrounds` in `wooHelpers.js`). A refused call puts the card back with the server's message, which is what `saveMove` does now.
- **Rights stay where they are.** The endpoints keep their checks; the publish action stays hidden until the batch is `approved`, and ready-for-review until the summary allows it (`canMarkReadyForReview`). Those two conditions become action visibility rules in the manifest.
- **Redaction state and embedded titles** are read-only facts of the batch and render in the detail page's data widget; the helpers in `wooHelpers.js` and `embeddedTitleStatus.js` stay because the registered review widget still uses them.

## Risks
- The detail page type has no board slot today, so the queue may have to sit on its own index page linked from the detail page. The implementation decides this on a running stack and records the choice here.

## Decision recorded 1 Jan 2027: the queue is its own index page
The detail page type has no board slot, so the queue is the index page `WooBatchQueue` at `/woo/:id/queue/:caseReference`: the library's board over `wooAssessment`, four columns on `assessment`, and `onDrop` with the refusal grounds form as its dialog. Both values are in the address because the page filter takes route parameters only (`@route.caseReference`) and the drop call needs the batch id (`@route.id`); the assessments carry the case reference, not the batch id. `npm run check:manifest` passes with it.

Still open: the batch page has to link to this route (the batch's `caseReference` is known only after the batch loads), the progress stats and approval-gated actions, and the grounds form: it opens for every column, but must open only for `deels_openbaar` and `niet_openbaar`, which the declared dialog cannot express yet.

## Header actions for the batch page (notes of 1 Jan 2027)
The vendored JSON schema's `$defs/action` does not describe everything the library does. Two closed library stories already give what the batch page's header needs:

- **The link to the queue**: ConductionNL/nextcloud-vue#3903 lets a detail page's header link build its `href` from fields of the record, with tokens such as `{@object.id}`, and hides the link when a token stays empty. The queue link fills `caseReference` from the batch this way. Check the exact template form in the library before writing it.
- **Ready for review and publish**: ConductionNL/nextcloud-vue#3766 gives header actions `type: "api-call"` with a confirm step. They call `POST .../batches/{id}/ready-for-review` and `POST .../batches/{id}/publish`; the approval chain gates publishing on the server. The inventarislijst download is `GET .../batches/{id}/inventarislijst?format=<fmt>`.

Ready-for-review shows only while the batch is `in_progress`. `CnDetailPage` takes a `visibleWhen` on each header action, read against the page's record in the shared grammar of `src/utils/visibleWhen.js` (`{ field, op, value }`). That condition keeps the old view's rule, and the server refusal stays the real guard.

The old view reads the progress summary from the batch endpoint (`GET .../batches/{id}`, derived summary). The `stats-block` widget counts objects instead (`dataSource: { register, schema, metric: "count", filter }`). Its entry filters resolve `@objectId` and `@object.<field>` on a detail page (`CnStatsBlockWidget`, `resolveFilterTokens.js`), and one block takes several entries, each with its own filter and variant. So the summary is one `stats-block` with four entries, each counting `wooAssessment` with `{ "caseReference": "@object.caseReference", "assessment": "<value>" }`. It counts from the assessments themselves rather than from the batch endpoint's derived summary. The parity test checks the two against each other on a fixture.

The old page also lists "Published files": for each file of the batch's `wooPublication`, whether its title was written into the file (`embeddedTitleRows` in `src/services/`, tested in `embeddedTitleStatus.spec.js`). Those rows are computed in the browser from a nested field, not stored as objects. So no object list can show them as they are. Either keep them as one small registered widget that the detail page mounts (the Definition of done allows a component reduced to that), or store the per-file result on the publication's files and list those. The first keeps this change a page change; the second is a data change for its own story.

## Decisions recorded 1 Jan 2027 (evening)
- **Published files is a registered widget.** `woo-batch-published-files` (`WooBatchPublishedFilesWidget.vue`, registered in `main.js`) shows the reading room link and the per-file rows of `embeddedTitleRows`. It renders nothing before the batch is published.
- **The header actions keep the old labels** (Mark ready for review, Publish to reading room, Download inventarislijst (PDF/A)), so the page adds no new strings beyond the `en` entry for Case progress.
- **Preview and Redact are card actions of the queue board.** Preview (`openWooPreview`) opens a numeric document reference in Files, as the old card did. **Redact:** The assessment has no batch id, so the handler `openWooRedaction` (`src/services/wooQueueHandlers.js`, bound to the router in `main.js`) takes it from the queue's address. The cards also show `redactionStatus` and `sentBackReason`.

- **The redaction facts live on the redaction page.** What OCR read, OpenRegister's verdict and the text layer (REQ-WRT-003) are `redactionFactLabels` in `src/services/`, shown on `WooRedaction` (reached from the card's Redact) and, until it is deleted, still used by the old view. The refused-redaction state (REQ-WRT-002) was already on the redaction page.

- **The review part is a registered widget.** `woo-batch-review` (`WooBatchReviewWidget.vue`) shows why the batch was last sent back while it is in progress, and `BatchReviewPanel` while it is ready for review. A review move sends `cn:page:refresh`, which makes the detail page read the batch again.

Still to do: the view, its registry entry and its three unit specs go (`BatchDetailQueue.spec.js`, the loadBatch block of `PublicationStatsLoad.spec.js`), and the Playwright cases in `tests/e2e/spec-coverage/page-components.spec.ts` move to the detail and queue pages.
