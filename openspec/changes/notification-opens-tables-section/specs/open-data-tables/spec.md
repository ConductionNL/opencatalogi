## MODIFIED Requirements

### Requirement: The publication page shows a failed table (REQ-DFA-004)

The Tables section on the publication page SHALL show a failed table with "Import failed", its `lastError`, the time of the failure and Retry. The notification's `Open publication` action SHALL name the Tables section (`"section": "pub-tables"` on its `object-detail` target), so the link opens the publication page on that section.

#### Scenario: The editor follows the notification
@e2e exclude a notification link from a background import; covered by PublishedTableNotificationSchemaTest::testTheRuleLinksToThePublication (phpunit), the failed state by PublicationTablesWidget.spec.js
- **GIVEN** a table that failed to import
- **WHEN** the editor opens the notification's link
- **THEN** the publication page opens on its Tables section, which shows "Import failed" and the refused row
