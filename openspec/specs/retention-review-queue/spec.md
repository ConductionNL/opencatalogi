# retention-review-queue Specification

## Purpose
Staff review publications whose retention term needs a decision. The queue lists publications by retention status, and a decision (extend the term, depublish now or archive) is taken on one publication or a selection, always with a note. Created by archiving change retention-review-queue (2026-10-30); holds RRQ-001 and RRQ-002, the screens for RET-007 in publication-retention-lifecycle.

## Requirements

### Requirement: A retention decision is taken on one or more publications with a note (RRQ-001)

The retention review page SHALL offer Extend term, Depublish now and Archive
on a row and on a selection. Each MUST open one dialog over the chosen
publications that requires a note, and for Extend term a positive number of
extra months, and SHALL show each publication's current and new end date. The
dialog MUST send one decision per publication, so each keeps its own history
entry, and MUST name every publication the server refused.

#### Scenario: Extending two terms

- **GIVEN** "Woo-besluit over de parkeervergunningen van 2021" ending 4 October 2026 and "Convenant leerlingenvervoer 2016 tot 2026" ending 1 October 2026, both selected
- **WHEN** the officer chooses Extend term, keeps 12 months and writes "Beide spelen nog een rol in het beroep dat loopt tot medio 2027."
- **THEN** the dialog shows 4 Oct 2026 to 4 Oct 2027 and 1 Oct 2026 to 1 Oct 2027
- **AND** two decision requests are sent, each with `extendMonths: 12` and the note
- @e2e exclude covered by src/dialogs/retention/RetentionDecisionDialog.spec.js::shows both new dates when two terms are extended by twelve months and src/dialogs/retention/RetentionDecisionDialog.spec.js::extends each publication with the months and the note (jest)

#### Scenario: No note, no decision

- **GIVEN** the dialog for Archive with an empty note
- **THEN** the confirm button is disabled
- @e2e exclude covered by src/dialogs/retention/RetentionDecisionDialog.spec.js::keeps the confirm button disabled while the note is empty, even for an archive (jest)

### Requirement: The queue lists publications by retention status (RRQ-002)

The page SHALL list the publications whose retention term ends within 30 days
or has ended, with tabs Expiring soon, Review needed, Both and Archived, and
the dashboard widget's counts MUST open it.

#### Scenario: The dashboard count opens the queue

- **WHEN** the officer clicks "Review required" on the retention widget
- **THEN** the retention review page opens
- @e2e exclude covered by src/views/widgets/WidgetData.spec.js::RetentionWidget fetch and click opens the retention review queue in the same tab, every entry, "Retention review required" among them, is wired to it in src/views/widgets/RetentionWidget.vue (jest)
