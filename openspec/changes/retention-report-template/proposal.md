# Retention report as an engine template

## Why
The retention report is app code (`RetentionReport`, `RetentionService::buildReport`, the CSV writer and the route `/api/retention/report`). OpenRegister's report engine now lists objects as rows, so the report can be a template that the engine computes, exports and schedules. Story: ConductionNL/opencatalogi#3935.

## What changes
- A report template `retention` ships in `lib/Settings/register.d/retention-report.json`, owned by opencatalogi.
- The screen and the route read the engine; the old classes, routes and tests are removed in a later step of the same story.

## Deliberate differences still to settle
- The decision columns (`actionTaken`, `decisionBy`, `decisionAt`, `decisionNote`) come from the last entry of `retentionDecisionLog`. The `rows` section lists one row per object or one per list item, not the last item, so these need an engine option or a deliberate difference.
- The archive hotspot column (REQ-THA-003).
- The catalog slug filter is the template parameter `catalog`; the publication-date bounds are the engine's period.
