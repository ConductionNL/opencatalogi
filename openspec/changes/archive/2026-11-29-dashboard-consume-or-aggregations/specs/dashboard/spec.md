# Dashboard spec delta: dashboard-consume-or-aggregations

## MODIFIED Requirements

### Requirement: Dashboard overview view (DSH-010)
The system SHALL provide a `Dashboard.vue` overview whose counts are uncapped. The total and the concept, published and depublished KPIs MUST come from OpenRegister's ad-hoc count (`GET /api/objects/aggregations/{register}/{schema}/value?metric=count`): total, live (`publicationDate` on or before now) and ended (live and `depublicationDate` on or before now), giving concept = total - live, published = live - ended, depublished = ended. The "Publications by Category" chart MUST count each catalogue's register and schema pair the same way. A count that cannot be read MUST fall back to the bounded page.

**Priority:** Should **Status:** Implemented

#### Scenario: dashboard overview shows the publication count
<!-- @e2e exclude Count source; proven by tests/vitest/publicationStatusCounts.spec.js "counts total, live and ended at the same moment and derives the statuses" and src/views/dashboard/DashboardStatusCounts.spec.js "reads every count from the aggregation totals". -->

- **GIVEN** `Dashboard.vue` renders the overview with the publication register and schema configured
- **WHEN** it displays the total and the per-status KPI tiles
- **THEN** each count is read from OpenRegister's ad-hoc `value?metric=count` endpoint
- **AND** a zero count stays zero rather than falling back to the page

#### Scenario: more than one page of publications is counted in full
<!-- @e2e exclude Needs more than 1,000 seeded publications; proven live on 25 Nov 2026 (1,178 publications, KPI 1,178; archive tasks.md, Spec + verification) and by DashboardStatusCounts.spec.js "counts each category from the uncapped pair counts, not the fetched page". -->

- **GIVEN** a catalogue with more publications than the 1,000-row page the dashboard fetches
- **WHEN** `Dashboard.vue` renders its KPI tiles and category chart
- **THEN** the KPI and the chart totals match the true totals, not the page size

#### Scenario: a count cannot be read
<!-- @e2e exclude Failure path; proven by DashboardStatusCounts.spec.js "falls back to the fetched page without aggregation totals" and "counts the fetched page when no pair count could be read". -->

- **GIVEN** no register and schema are configured, or OpenRegister refuses a count
- **WHEN** the dashboard loads
- **THEN** the KPI tiles and the chart count the bounded page instead
