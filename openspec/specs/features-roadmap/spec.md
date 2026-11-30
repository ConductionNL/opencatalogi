# features-roadmap Specification

## Purpose
The Features and roadmap page lists the features this release ships. The page itself comes from `@conduction/nextcloud-vue` (`CnFeaturesAndRoadmapPage`); this app provides the list it shows, from the `docs/features.json` the release package carries. Holds FRM-001.

## Requirements

### Requirement: The Features and roadmap page lists the shipped features (FRM-001)

Every render of the app's page template MUST provide the list in
`docs/features.json` as the `features_roadmap_features` initial state, so the
Features and roadmap page shows the features the installed release ships. When
the file is missing, or does not hold a JSON list, the app MUST provide no
list, and the page MUST show its empty state rather than an error.

> @e2e exclude Server-side initial-state provision, asserted by PHPUnit over ProvideManifestConfigStateListener (the shipped file, a missing file, a file that is not a list); the page rendering itself is covered by tests/e2e/spec-coverage/features-roadmap-page.spec.ts.

#### Scenario: The page lists the shipped features

- **GIVEN** a release package that contains `docs/features.json`
- **WHEN** a user opens Features and roadmap
- **THEN** the page lists the features from that file

#### Scenario: No features file

- **GIVEN** an install whose `docs/features.json` is missing or does not hold a list
- **WHEN** a user opens Features and roadmap
- **THEN** the page shows its empty state
