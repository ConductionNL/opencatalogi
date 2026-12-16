# navigation

## ADDED Requirements

### Requirement: The app chrome entries sit in the Advanced foldout (NAF-001)

The navigation's Advanced foldout SHALL hold Documentation, then Store, Reports, Features & roadmap and Flows, in that
order, each with its icon. The menu SHALL have no Restart tutorial entry; the tour SHALL stay reachable from the
Personal settings dialog. Documentation SHALL sit in the foldout only until the documentation site is corrected, as a
recorded exception to ADR-126 Decision 2, which keeps it in the footer; it SHALL then move back to the footer.

#### Scenario: Opening the Advanced foldout

- **GIVEN** an OpenCatalogi user on any page
- **WHEN** the user opens Advanced at the bottom of the navigation
- **THEN** it SHALL list Documentation, Store, Reports, Features & roadmap and Flows, in that order, each with an icon

> @e2e exclude Covered by tests/e2e/app-chrome.spec.ts ("Advanced holds Documentation, then Store, Reports, Features & roadmap and Flows").

#### Scenario: Replaying the tour

- **GIVEN** a user who has finished the tour
- **WHEN** the user opens Personal settings
- **THEN** its Walkthrough section SHALL offer to take the tour again
- **AND** the menu SHALL have no Restart tutorial entry

> @e2e exclude The Personal settings dialog and its Walkthrough section come from CnAppRoot in @conduction/nextcloud-vue; the menu's lack of the entry is covered by tests/e2e/app-chrome.spec.ts.
