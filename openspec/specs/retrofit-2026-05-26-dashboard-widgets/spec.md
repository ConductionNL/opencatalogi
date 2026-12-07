---
status: done
---

# retrofit-2026-05-26-dashboard-widgets Specification

## Purpose
Provides the OpenCatalogi dashboard and its widgets, deriving metrics such as total, published, concept, and depublished counts, KPIs, publications-by-category data, and an activity chart from loaded publications. Offers quick actions to create and open publications, persists layout changes, and includes a side bar plus catalogs, unpublished-publications, and unpublished-attachments widgets that fetch and refresh their data on show.

> @e2e exclude Whole-spec reverse-engineered dashboard-widget component-logic capability — every scenario asserts computed/derived state (published/concept/depublished counts derived from loaded publications, layout-change persistence, side-bar publication-types fetched and filtered, widget refresh on show). These are deterministic computed-property / lifecycle assertions verified by vitest over the dashboard and widget components with seeded publication data; the dashboard surface itself is already real-UI covered under dashboard::load-dashboard-data and ::load-unpublished-widgets (the latter exercising the NC /apps/dashboard widgets).

## Requirements
### Requirement: Dashboard metrics (REQ-DASH-001)
The dashboard MUST load publication data and derive metrics: total/published/concept/depublished counts, KPIs, publications-by-category data, and an activity chart, only rendering data sections when data is available.

#### Scenario: Counts derived from publications
- **GIVEN** a set of loaded publications in mixed states
- **WHEN** the dashboard computes metrics
- **THEN** the published, concept, and depublished counts MUST reflect those states

### Requirement: Dashboard actions and layout (REQ-DASH-002)
The dashboard MUST offer quick actions to create a publication and open a publication, MUST resolve a schema name for display, MUST expose widget definitions, and MUST persist a layout change.

#### Scenario: Layout change persisted
- **GIVEN** the dashboard layout is rearranged
- **WHEN** the layout-change handler runs
- **THEN** the new layout MUST be persisted

### Requirement: Dashboard side bar (REQ-DASH-003)
The dashboard side bar MUST fetch catalogs and publication types, MUST offer adding a publication or an attachment and viewing a publication, MUST filter the publication-type options, and MUST clean up its state on teardown.

#### Scenario: Publication types fetched and filtered
- **GIVEN** the side bar mounts
- **WHEN** publication types are fetched
- **THEN** the filtered publication-type options MUST be derived from the fetched set

### Requirement: Dashboard widgets (REQ-DASH-004)
The catalogs, unpublished-publications, and unpublished-attachments widgets MUST fetch their data, map results to display items, and refresh on show.

#### Scenario: Widget refreshes on show
- **GIVEN** a dashboard widget
- **WHEN** the widget is shown
- **THEN** it MUST fetch data and present the resulting items

### Requirement: The dashboard counts catalogues and publications (REQ-CRR-005)

The app's own dashboard MUST show how many catalogues and publications the
user can see. The publication count SHALL be split into concept, published
and depublished. It does not show an attachment count (dropped 7 Dec 2026 by
coordinator decision: it summed the files of a page of at most 1,000
publications, which cost every dashboard load a 1,000-row read and was wrong
past that page; no OpenRegister count of the files exists).

#### Scenario: An officer opens the dashboard

- **GIVEN** an officer who can see 3 catalogues and 40 publications
- **WHEN** they open the dashboard
- **THEN** it shows 3 catalogues and 40 publications

#### Scenario: Nothing exists yet

- **GIVEN** a new installation without catalogues
- **WHEN** an administrator opens the dashboard
- **THEN** each count shows 0
