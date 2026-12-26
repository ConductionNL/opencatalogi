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

#### Scenario: The page lists the shipped features

- **GIVEN** a release package that contains `docs/features.json`
- **WHEN** a user opens Features and roadmap
- **THEN** the page lists the features from that file
- @e2e exclude covered by tests/Unit/Listener/ProvideManifestConfigStateListenerTest.php::testProvidesTheFeaturesFromTheFeaturesFile and ::testProvidesTheShippedFeaturesByDefault (phpunit); this app only provides the list, the page that renders it is CnFeaturesAndRoadmapPage in nextcloud-vue

#### Scenario: No features file

- **GIVEN** an install whose `docs/features.json` is missing or does not hold a list
- **WHEN** a user opens Features and roadmap
- **THEN** the page shows its empty state
- @e2e exclude covered by tests/Unit/Listener/ProvideManifestConfigStateListenerTest.php::testSkipsTheFeaturesWhenTheFileIsMissing and ::testSkipsTheFeaturesWhenTheFileIsNotAList (phpunit); the empty state itself is rendered by CnFeaturesAndRoadmapPage in nextcloud-vue
