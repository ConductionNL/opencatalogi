# Declarative pages: the WOO batch detail

## Why
`WooBatchDetail` (`/woo/:id`) is an 869-line hand-written view. It shows the batch's progress, a four-column document queue, the redaction state, the inventarislijst download and the ready-for-review and publish actions. Every part of it has a shared widget or a page type in `@conduction/nextcloud-vue`, except the queue, which needed a board whose drop sends an endpoint call. That library story (nextcloud-vue#3774) is merged and shipped, so the page can become manifest configuration.

## What changes
- `@conduction/nextcloud-vue` moves to a release that carries the board drop call (`onDrop: { type: "api-call" }`) and the board scoped by a parent record.
- The `WooBatchDetail` entry in `src/manifest.json` stops being `type: "custom"`. It becomes a `detail` page over the WOO batch schema with the progress summary and the redaction state as widgets.
- The document queue is a board view of the assessment schema, scoped to the batch through the route, whose drop sends `PUT /api/woo/batches/{batchId}/documents/{docId}` and asks for the refusal grounds first where the target column needs them.
- The ready-for-review, publish and inventarislijst actions are declared as page actions with the existing rights check.
- `WooBatchDetail.vue`, its specs and the CSS only it used are deleted. `BatchReviewPanel` stays as the registered widget the page mounts for the review surface.

## Out of scope
- Changing the endpoints, the approval workflow or the redaction pipeline.
- The other four pages of the original story 4126; each has its own story.
