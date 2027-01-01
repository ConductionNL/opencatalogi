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

## Gaps found 1 Jan 2027, against the manifest schema on nextcloud-vue `development`
Read from `src/schemas/app-manifest.schema.json`, `$defs/action`, which is also the shape of a `type:'detail'` page's `headerActions`.

- **The link to the queue cannot carry the case reference.** Header actions are page-level and get no record context. `params` on a `navigate` action are literal only, and `query` tokens read a row, which a header action does not have. So `/woo/:id/queue/:caseReference` is not reachable from a header action of the batch page. The general fix is a library change letting a detail page's header actions read the page record (`@object.caseReference`). The alternative is to filter the queue on the batch id, which the assessments do not carry.
- **Status-dependent actions are not declarable.** Ready-for-review shows only while the batch is `in_progress`. The action shape has `permission` but no condition on the record, because `visible` exists only as a runtime function. Until the library has a declarative condition, ready-for-review and publish need registered handlers (`handler: "<registry name>"`) that refuse outside the right status.
- **The handlers are registered functions, not a view.** `POST .../batches/{id}/ready-for-review`, `POST .../batches/{id}/publish` (approval-gated on the server) and the download `GET .../batches/{id}/inventarislijst?format=<fmt>` become three small functions in `src/registry.js`.
- **The progress summary comes from the batch endpoint** (`GET .../batches/{id}`, derived summary), not from counting objects. The in-grid `stats-block` of `PublicationDetail` fits only if it can read an endpoint. Otherwise the summary stays a registered widget.
