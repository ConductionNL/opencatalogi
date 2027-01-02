# The HarvestFeed page is manifest config

## Why
`HarvestFeed` (`/settings/harvest/:sourceId`) is a routed `type: "custom"` page backed by a 567-line view, `HarvestFeedDetailView`. Its manifest note says it stays custom because it reads three OpenRegister endpoints (feed status, sync records, flow runs) that no single page type combined. The shared detail page now reads one record from an endpoint (`entitySource: "endpoint"` with `recordPath` and `attach`) and the flow-runs widget `CnFlowRunsWidget` exists, so the page can share the fleet's header, actions and cards.

## What changes
- `HarvestFeed` becomes a `type: "detail"` page over the feed status endpoint. Its header carries the run actions (Run now, Switch on or off, Open the source in OpenRegister).
- The last and next run show as stats. The sync records counted per status show as stat widgets with an endpoint source and a value field, or, when one endpoint does not answer all counts, as one small registered section that reads the sync-records endpoint.
- The flow's runs are listed by `CnFlowRunsWidget`. The errors of the last 20 runs, with a run's errors in a dialog, are one registered section over the flow-runs answer; its dialog stays as a file under `src/modals/`.
- The `type: "custom"` manifest entry, the `HarvestFeedDetailView` registry entry and the hand-written view are removed, unless a registered section the page mounts reuses part of the file.
- Every function the old page offered stays reachable from the page with the same rights check: the feed routes stay administrator-only, and a record that does not exist or may not be seen renders the shared not-found state.

## Out of scope
A generic count-by-status widget for nextcloud-vue is its own library story. The harvest routes and their rights checks do not change.

Story: ConductionNL/opencatalogi#4224
