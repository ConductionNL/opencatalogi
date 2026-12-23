---
status: done
---

# retrofit-2026-05-26-theme-glossary Specification

## Purpose
Provides the theme and glossary modals for managing publication presentation and terminology. The add-publication-theme and view-theme modals offer theme options, list existing themes, and persist a theme, while the glossary view modal displays a selected term and opens it for editing.

## Requirements
### Requirement: Publication theme management (REQ-THEME-001)
The add-publication-theme and view-theme modals MUST offer theme options, list existing themes, save a theme, open the theme for editing, and close on completion.

#### Scenario: Theme saved
- **GIVEN** a theme form with valid input
- **WHEN** the save action runs
- **THEN** the theme MUST be persisted and the modal closed
- @e2e exclude covered by src/modals/theme/AddPublicationThemeSave.spec.js::AddPublicationThemeModal saveTheme sets the theme on the publication, refreshes the themes and closes later (jest)

### Requirement: Glossary term view (REQ-THEME-002)
The glossary view modal MUST display a glossary term, allow selecting a term, open the term for editing, and close on completion.

#### Scenario: Term selected
- **GIVEN** a glossary with multiple terms
- **WHEN** a term is selected
- **THEN** the modal MUST display the selected term
- @e2e exclude covered by src/modals/glossary/ViewGlossaryModal.spec.js::ViewGlossaryModal selectTerm makes the selected term the active glossary term (jest)

