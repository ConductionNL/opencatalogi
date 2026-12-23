---
status: done
---

# retrofit-2026-05-26-app-shell-settings Specification

## Purpose
Provides the OpenCatalogi application shell and settings configuration, letting administrators load and persist the app configuration, select a register, and auto-resolve its matching schemas. Computes the user's permission set, injecting an admin permission so manifest navigation gated on admin resolves, and presents a catalog-driven main menu built from the loaded catalog collection.

## Requirements
### Requirement: Settings configuration (REQ-SHELL-001)
The settings view MUST load the current configuration, settings, and version info, MUST resolve register and schema options, MUST auto-select the OpenCatalogi register and matching schemas, and MUST react to register changes by updating the schema options.

#### Scenario: Schema options follow register
- **GIVEN** the settings view with a register selected
- **WHEN** the register selection changes
- **THEN** the schema options MUST be updated for the new register
- @e2e exclude covered by src/views/settings/SettingsLogic.spec.js::Settings schema options lists the schema options of %j, one case per register schema list (jest)

### Requirement: Settings persistence and import (REQ-SHELL-002)
The settings view MUST save publishing options and the full configuration, and MUST run a manual import on request.

#### Scenario: Save all persists configuration
- **GIVEN** modified settings
- **WHEN** save-all runs
- **THEN** the configuration and publishing options MUST be persisted
- @e2e exclude covered by src/views/settings/SettingsChecks.spec.js::Settings saveAll stores every object type with the mapping's register and its schema, with the publishing options in src/views/settings/SettingsLogic.spec.js::Settings save and sync actions saves the publishing options and shows back what the backend stored (jest)

### Requirement: Admin-aware navigation permissions (REQ-SHELL-003)
The app shell MUST compute the user's permission set and MUST inject an `admin` permission for admin users so manifest navigation entries gated on `permission: "admin"` resolve correctly, and MUST preload the catalog collection on creation so nav and publication routes can resolve the active catalog slug.

#### Scenario: Admin flag injected
- **GIVEN** the current user is an administrator
- **WHEN** the permission set is computed
- **THEN** the set MUST include `admin`
- @e2e exclude covered by src/AppPermissions.spec.js::App permissions adds admin to the permission set of an administrator (jest)

### Requirement: Catalog-driven main menu (REQ-SHELL-004)
The main menu MUST present catalog-driven navigation items resolved from the catalog collection and MUST open external links.

#### Scenario: Nav items follow catalogs
- **GIVEN** a loaded catalog collection
- **WHEN** the main menu renders
- **THEN** its navigation items MUST correspond to the catalogs
- @e2e exclude covered by src/navigation/CatalogNavigation.spec.js::CatalogNavigation hands CnAppNav the manifest with one entry per catalog (jest)

### Requirement: First-use walkthrough (REQ-SHELL-005)

The app MUST show the getting-started walkthrough on a user's first visit and
MUST record that the user has seen it, so it does not open again. The footer
MUST offer a menu item that replays the walkthrough on request.

#### Scenario: walkthrough opens once

- **GIVEN** a user who has not seen the walkthrough
- **WHEN** they open the app for the first time
- **THEN** the getting-started walkthrough MUST open
- **AND** it MUST NOT open again on their next visit
- @e2e exclude covered by tests/Unit/Manifest/WalkthroughManifestTest.php::testTheGettingStartedTourOpensOnTheFirstVisitOnly and tests/Unit/Listener/WalkthroughStateListenerTest.php::testTheKeyIsTheManifestsCompletionKey (phpunit)

#### Scenario: walkthrough can be replayed

- **GIVEN** a user who has seen the walkthrough
- **WHEN** they choose the restart tutorial item in the footer menu
- **THEN** the walkthrough MUST open again
- @e2e exclude covered by tests/Unit/Manifest/WalkthroughManifestTest.php::testTheMenuReplaysTheGettingStartedTour (phpunit)

### Requirement: An administrator re-imports the shipped configuration after an update (REQ-CRR-004)

After an app update the app MUST import its shipped register configuration
when the shipped version is newer than the installed one. On the settings page
an administrator SHALL be able to start that import by hand with Reimport, and
with Force import even when the versions are equal.

#### Scenario: An update brings a newer configuration
@e2e exclude the import runs as an app repair step during `occ upgrade` / an app update, before any page is opened; there is no screen in the flow. Covered by the repair-step PHPUnit test.

- **GIVEN** an installation whose imported configuration is older than the shipped one
- **WHEN** the app is updated
- **THEN** the shipped configuration is imported without anyone pressing a button

#### Scenario: An administrator forces the import

- **GIVEN** an administrator on the settings page and a configuration that is already current
- **WHEN** they choose Force import
- **THEN** the shipped configuration is imported again and the page reports the result
