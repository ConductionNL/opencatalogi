# Retention report as an engine template

## Why
The retention report is app code (`RetentionReport`, `RetentionService::buildReport`, the CSV writer and the route `/api/retention/report`). OpenRegister's report engine now lists objects as rows, so the report can be a template that the engine computes, exports and schedules. Story: ConductionNL/opencatalogi#3935.

## What changes
- A report template `retention` ships in `lib/Settings/register.d/retention-report.json`, owned by opencatalogi.
- The screen and the route read the engine; the old classes, routes and tests are removed in a later step of the same story.

## Decision columns
The decision columns (`actionTaken`, `decisionBy`, `decisionAt`, `decisionNote`) read the last entry of `retentionDecisionLog` with the engine's `last` column option (ConductionNL/openregister#21927, PR #22029). `actionTaken` shows `pending` when the log is empty, as the old report did. `RetentionReportTemplateTest` proves on a fixture that every column equals the old `RetentionReport` row.

## Deliberate differences
- **Archive hotspot.** The old report replaced `actionTaken` with "kept by hotspot <subject>" when an archive hotspot holds the publication (REQ-THA-003). That hold is evaluated live against the hotspot configuration, not stored on the publication, so a template cannot show it. The report shows the last recorded decision instead; the retention queue keeps showing the holds.
- **Publications without a publication date.** The old report listed them whatever the date bounds. The engine filters the period on `publicationDate`, so they are not listed.
- **Filters.** The catalog slug filter is the template parameter `catalog`; the publication-date bounds are the engine's period.
- **Cell types.** The old rows were text only; the engine keeps numbers as numbers (`retentionTermMonths`) and leaves an absent value empty. The csv shows the same text.
