---
status: done
or_dep: IAppConfig
audit_ref: .claude/audit-2026-05-03/02-spec-rewrite.md
---

# Admin Settings

> **NEEDS-REWRITE notice:** This spec was rewritten as part of
> `opencatalogi-adopt-or-abstractions` (Phase 7 + Phase 8). The
> duplicated IAppConfig patterns, the hardcoded version constant, and
> the bespoke configuration validation described in the previous version
> are replaced by citations of OR's `IAppConfig` conventions. The Phase
> 8 magic-number keys are added to the inventory table. See the REMOVED
> section and Breaking Changes.
>
> Upstream dependency: OR `IAppConfig` conventions.

## Purpose

The admin settings module provides the configuration interface for
opencatalogi. After the Phase 7 rewrite, this spec cites OR's `IAppConfig`
conventions as the authoritative source for key naming, validation,
secret handling, and default values. opencatalogi MUST NOT redefine these
conventions locally — the convention is owned upstream and consumed here.

Phase 8 promotes three hardcoded class constants to admin-config keys;
those keys are added to the inventory table below.

## Requirements

### Requirement: every admin-config key follows the OR `IAppConfig` naming convention (SET-OR-001)

Every configuration key opencatalogi reads or writes via `IAppConfig` MUST
follow OR's snake_case naming convention with a namespace prefix where
required. The inventory table in this spec is the single canonical list
operators read.

When a key is added, renamed, or removed, the inventory table MUST be
updated in the same spec change. A PR that adds a config key without an
inventory update MUST be rejected.

> @e2e exclude Code-contract / documentation-audit requirement (config keys follow OR snake_case naming + the inventory table is the canonical list) — no UI surface; verified by code review against the inventory table and a grep-based key audit, not a browser flow.

#### Scenario: reviewer audits the admin-settings spec

@e2e exclude covered by tests/Unit/Service/AdminConfigInventoryTest.php::testEveryConfigKeyReadInLibHasAnInventoryRow (every literal `IAppConfig` key in lib/ has a row here) (phpunit)

- **WHEN** a reviewer audits this spec,
- **THEN** they find every key opencatalogi reads or writes via
  `IAppConfig`, with default value, type, validation rule, and a sentence
  describing effect,
- **AND** there are no keys in code that are absent from this table.

### Requirement: secrets are stored per OR conventions (SET-OR-002)

Any configuration key that carries a secret (token, credential, password) MUST be marked sensitive per OR's `IAppConfig` convention so that it does not leak through generic settings dumps.

> @e2e exclude Backend secret-storage contract (sensitive flag on IAppConfig keys so secrets do not appear in generic dumps) — no UI surface; verified by PHPUnit asserting the sensitive marking and absence from a generic config dump.

#### Scenario: a secret key is stored

- **GIVEN** a setting carries a secret value,
- **WHEN** stored via `IAppConfig`,
- **THEN** the secret is marked sensitive per OR convention,
- **AND** it does NOT appear in plain-text generic dumps.
- @e2e exclude covered by tests/Unit/Settings/NoPlainTextSecretInAppConfigTest.php::testTheSettingsWriterStoresNoSecretShapedKey and tests/Unit/Settings/NoPlainTextSecretInAppConfigTest.php::testEverySecretShapedLiteralKeyIsWrittenSensitive (no secret-shaped key is written without `sensitive: true`, which keeps it out of generic dumps) (phpunit)

### Requirement: configuration defaults are declared in the inventory table (SET-OR-003)

Every key's default value MUST be declared in the inventory table below.
Hardcoded class constants that serve as defaults MUST be promoted to
admin-config keys with the same default values (see Phase 8 keys in the
inventory).

> @e2e exclude Backend default-resolution contract (unset IAppConfig key returns the inventory default, no class constant consulted at runtime) — no UI surface; verified by PHPUnit reading a never-set key and asserting the inventory default.

#### Scenario: reading a key that was never set

@e2e exclude covered by tests/Unit/Service/AdminConfigInventoryTest.php::testAKeyNeverSetReadsItsInventoryDefault (the default `SettingsService` reads for each key it owns equals the inventory row) and ::testSettingsServiceAnswersTheInventoryDefaultsForUnsetKeys (an unset key reads as its inventory default) (phpunit)

- **GIVEN** an admin has not configured a given key,
- **WHEN** the application reads that key via `IAppConfig`,
- **THEN** the default value from the inventory table is returned,
- **AND** no class constant is consulted at runtime.

### Requirement: `MIN_OPENREGISTER_VERSION` constant deleted (SET-OR-004)

`lib/Service/SettingsService.php` and `lib/Contract/SettingsServiceInterface.php`
MUST NOT define or use a `MIN_OPENREGISTER_VERSION` constant. The methods that take a
minimum version default to `OpenRegisterCompatibility::REQUIRED_VERSION`, the one place the
setup check (`OpenRegisterVersionCheck`) reads. The minimum OR version is enforced by Nextcloud's dependency check
driven by `appinfo/info.xml` `<dependencies>`. The constant is deleted in
Phase 8.

> @e2e exclude Source-code-structure contract (MIN_OPENREGISTER_VERSION constant removed; minimum version enforced by appinfo/info.xml dependency check) — no UI surface; verified by a grep assertion over SettingsService.php plus the NC install-time dependency check.

#### Scenario: minimum-version constant no longer exists

@e2e exclude covered by tests/Unit/Service/MinimumOpenRegisterVersionTest.php::testNeitherFileMentionsTheOldConstant (neither file mentions the constant) and ::testTheDefaultMinimumComesFromTheSetupCheck (the three methods default to OpenRegisterCompatibility::REQUIRED_VERSION) (phpunit)

- **WHEN** a developer greps `lib/Service/SettingsService.php` for
  `MIN_OPENREGISTER_VERSION`,
- **THEN** the constant is not found,
- **AND** the install-time dependency check in `appinfo/info.xml` enforces
  the minimum OR version instead.

### Requirement: auto-configuration cites OR configuration service (SET-OR-005)

The auto-configuration path (`autoConfigure()`) MUST use OR's
`ConfigurationService` for register/schema discovery. It MUST NOT
implement its own register-slug-matching logic if OR's service provides
equivalent discovery.

#### Scenario: auto-configuration discovers registers via OR
<!-- @e2e exclude autoConfigure() calls OpenRegister's ConfigurationService on the server, not observable in a page -->

- **GIVEN** the auto-configuration path runs,
- **WHEN** `autoConfigure()` resolves registers and schemas,
- **THEN** it MUST call OR's `ConfigurationService` for discovery,
- **AND** it MUST NOT run a bespoke register-slug-matching routine.

### Requirement: admin settings page loads and saves configuration (SET-OR-006)

The `Settings.vue` admin page MUST, on load, fetch the current settings
(`GET /api/settings`) and publishing options (`GET /api/settings/publishing`).
It MUST persist configuration changes via `POST /api/settings` and
publishing options via `POST /api/settings/publishing`.

Configuration values MUST be sourced from `IAppConfig`; display values
MUST follow OR's data types.

#### Scenario: load admin settings

- **GIVEN** the admin opens the settings page,
- **WHEN** `Settings.vue` loads,
- **THEN** it MUST fetch `GET /api/settings` and
  `GET /api/settings/publishing`.

#### Scenario: save admin settings

- **GIVEN** the admin edits configuration,
- **WHEN** the settings are saved,
- **THEN** a `POST /api/settings` request MUST be sent.

### Requirement: An administrator puts the instance in staging (REQ-STG-001)

The OpenCatalogi admin settings SHALL offer Instance mode with the values production and staging, stored as app config `instance_mode` (default `production`). Changing it SHALL ask for confirmation and write an audit entry with the user, the old and the new value. While it is `staging`, every OpenCatalogi page SHALL show a banner saying the instance is in staging and nothing leaves it, using the `nextcloud-vue` environment banner when the installed version exports it and an OpenCatalogi notice otherwise. The settings SHALL list the OpenRegister webhooks and integriq synchronisations that are enabled, as things OpenCatalogi does not stop.

#### Scenario: An administrator turns staging on

- **GIVEN** an administrator in the OpenCatalogi admin settings
- **WHEN** they set Instance mode to staging and confirm
- **THEN** every OpenCatalogi page shows the staging banner
- **AND** the settings list the enabled OpenRegister webhooks by name

### Requirement: Nothing leaves the instance in staging (REQ-STG-002)

`OCA\OpenCatalogi\Service\OutboundGate::allow(string $channel): bool` SHALL answer `false` when `instance_mode` is `staging` or cannot be read. These calls SHALL ask it first, and on `false` SHALL store a `dryRunDelivery` object (`channel`, `payload`, `at`, `user`, `reason`) instead of sending, and SHALL return a result marked `dryRun: true`: `NationalIndexService::deliver()`, `NationalIndexService::deliverToPlooi()`, `PlooiDeliveryService::deliver()`, `WooRegistrationService::request()`, `BroadcastService::sendBroadcastRequest()` and `DirectoryService::syncDirectory()` when it would announce. A dry run SHALL NOT set `plooiStatus`, `plooiDeliveredAt`, a withdrawal `acknowledgedAt` or the registration answer. A `grep` test SHALL assert that no other class in `lib/` constructs an HTTP client or dispatches the gateway delivery event.

#### Scenario: An officer rehearses the whole flow and nothing leaves
<!-- @e2e exclude Outbound calls are server-side; proven by OutboundGateWiringTest::testEveryChannelRecordsADryRunInStaging, which drives each named method with a recording HTTP client and event dispatcher and fails on today's code because each one sends. -->

- **GIVEN** an instance in staging with integriq installed and PLOOI delivery on for the catalogue
- **WHEN** an officer publishes a Woo publication, announces it to the national index and requests the Woo-index registration
- **THEN** no HTTP request leaves and no gateway delivery event is dispatched
- **AND** three `dryRunDelivery` records hold what would have been sent
- **AND** the publication's `plooiStatus` is empty

#### Scenario: The mode cannot be read
<!-- @e2e exclude Fail-closed path; proven by OutboundGateTest::testAnUnreadableModeDoesNotAllow. -->

- **GIVEN** an app config read that throws
- **WHEN** a channel asks the gate
- **THEN** the gate answers no and the dry run names the reason

#### Scenario: The officer reviews what would have gone out

- **GIVEN** an instance in staging after a rehearsal
- **WHEN** the officer opens Dry runs in OpenCatalogi
- **THEN** each would-be delivery is listed with its channel, time and payload

### Requirement: The public surface is closed to anonymous callers in staging (REQ-STG-003)

A middleware, `OCA\OpenCatalogi\Middleware\StagingMiddleware`, registered in `Application::register()`, SHALL answer every `#[PublicPage]` route of OpenCatalogi with 503, `X-Robots-Tag: noindex, nofollow`, and a JSON body `{error: "staging"}` when `instance_mode` is `staging` (or unreadable) and the caller is not signed in. robots.txt SHALL answer `Disallow: /` in staging. A signed-in user SHALL see the public routes as an anonymous reader would in production, so the officer can check the result.

#### Scenario: A harvester meets a staging instance
<!-- @e2e exclude Public endpoint status codes; proven by StagingMiddlewareTest::testEveryPublicRouteAnswers503ToAnonymousInStaging, which reads every PublicPage route from appinfo/routes.php and the controllers' attributes and fails on today's code because they answer 200. -->

- **GIVEN** an instance in staging
- **WHEN** an anonymous client requests the sitemap index, a DiWoo sitemap page, `/api/dcat` and robots.txt
- **THEN** the first three answer 503 with `noindex`
- **AND** robots.txt disallows everything

#### Scenario: The officer checks the public view
<!-- @e2e exclude THEN is the anonymous public API answer (HTTP), not a page -->

- **GIVEN** an instance in staging and a signed-in officer
- **WHEN** the officer opens the public publications API for a publication they published
- **THEN** they see it as a reader would

### Requirement: The admin page splits into tabs
The OpenCatalogi admin page MUST be one `CnAdminSettingsShell` in the board look with an underline tab strip General, Publishing, Harvesting and Federation (board OcCatalogueSettings, hydra admin-settings-tabs). It MUST mount only the open tab's sections, MUST keep the open tab in the URL fragment, and MUST keep every section the page had on one of the tabs: General holds the version card, Data storage, Instance mode and Rights per group; Publishing holds Publishing options and Council documents; Harvesting holds Woo-index harvester readiness, GitHub harvest and Harvest feeds; Federation holds Federation sync.

#### Scenario: An admin opens the Harvesting tab
- **GIVEN** an administrator on /settings/admin/opencatalogi
- **WHEN** they open the Harvesting tab
- **THEN** the address MUST end in `#harvest`
- **AND** the page MUST show Woo-index harvester readiness, GitHub harvest and Harvest feeds
- **AND** the sections of the other tabs MUST NOT be mounted

#### Scenario: A harvested publication links to its feed
@e2e exclude Asserted in src/components/widgets/PublicationVisibilityWidget.harvestedFrom.spec.js.
- **GIVEN** a publication harvested from a feed
- **WHEN** its page shows the "Harvested from" line
- **THEN** the feed's name MUST link to /settings/admin/opencatalogi#harvest

### Requirements synced from the admin-settings change

The requirements below come from the change `admin-settings` (archived 2026-11-30). They describe the observable behaviour of the settings endpoints, the repair step and the admin page; the conventions they rely on stay owned by OpenRegister per SET-OR-001 to SET-OR-006.

### Requirement: Retrieve current settings (REQ-SET-001)


**Priority:** Must  
**Status:** Implemented

The system MUST expose a read endpoint that returns the current object type configuration together with the list of available OpenRegister registers and their schemas.

**Scenario 1.1 — Full settings response when OpenRegister is available**

GIVEN OpenRegister is installed and at least one register exists  
WHEN a GET request is made to `/api/settings` by an authenticated user  
THEN the response status is 200  
AND the body includes `objectTypes` array with all 7 types: `["catalog", "listing", "organization", "theme", "page", "menu", "glossary"]`  
AND the body includes `openRegisters: true`  
AND the body includes `availableRegisters` as an array where each entry has `id`, `title`, `slug`, and a `schemas` array of full schema objects  
AND the body includes `configuration` with keys `{type}_source`, `{type}_schema`, `{type}_register` for each of the 7 types, plus the 3 publishing option keys

**Scenario 1.2 — Response when OpenRegister is not installed**

GIVEN OpenRegister is not installed or not enabled  
WHEN a GET request is made to `/api/settings`  
THEN the response status is 200  
AND `openRegisters` is `false`  
AND `availableRegisters` is an empty array  
AND `configuration` still returns any previously stored config key values

**Scenario 1.3 — Endpoint accessible to non-admin authenticated users**

GIVEN a user who is authenticated but NOT an admin  
WHEN a GET request is made to `/api/settings`  
THEN the response status is 200 (not 403)

### Requirement: Update settings via POST (REQ-SET-002)


**Priority:** Must  
**Status:** Implemented

The system MUST provide an admin-only endpoint to update schema/register mappings for any combination of the 7 object types.

**Scenario 2.1 — Successful settings update**

GIVEN an admin user  
AND a valid POST body with one or more `{type}_schema` and `{type}_register` keys  
WHEN a POST request is made to `/api/settings`  
THEN the response status is 200  
AND the response body reflects the updated configuration  
AND the updated values are persisted to `IAppConfig`

**Scenario 2.2 — Non-admin update is rejected**

GIVEN a user who is authenticated but NOT an admin  
WHEN a POST request is made to `/api/settings`  
THEN the response status is 403  
AND no configuration values are changed

**Scenario 2.3 — Partial update preserves existing values**

GIVEN an existing configuration with all 21 object type keys set  
WHEN a POST request is made with only `catalog_schema` and `catalog_register`  
THEN only those two keys are updated  
AND all other keys retain their previous values

### Requirement: Load configuration from publication_register.json (REQ-SET-003)


**Priority:** Must  
**Status:** Implemented

The system MUST import schema and register definitions from `lib/Settings/publication_register.json` using OpenRegister's `ConfigurationService::importFromApp()`.

**Scenario 3.1 — Successful load from JSON file**

GIVEN `lib/Settings/publication_register.json` exists and is valid JSON  
AND OpenRegister is installed  
WHEN a GET request is made to `/api/settings/load` by an admin  
THEN `x-openregister.sourceUrl` and `sourceType` are injected into the JSON if not already present  
AND `ConfigurationService::importFromApp()` is called with the parsed JSON  
AND `updateObjectTypeConfiguration()` is called to map imported schema slugs to IDs in `IAppConfig`  
AND the response reports the number of registers, schemas, and objects imported

**Scenario 3.2 — Slug-to-ID mapping after import**

GIVEN a successful import that creates schemas with known slugs (`catalog`, `listing`, etc.)  
WHEN `updateObjectTypeConfiguration()` runs  
THEN for each of the 7 object types whose schema slug matches an imported schema  
AND the `{type}_schema` config key is set to the new schema's ID  
AND the `{type}_register` config key is set to the corresponding register's ID

### Requirement: Auto-configure registers and schemas by slug matching (REQ-SET-004)


**Priority:** Should  
**Status:** Implemented

The system SHOULD provide an `autoConfigure()` function that discovers the publication register and matches schemas by title without requiring manual mapping.

**Scenario 4.1 — Auto-configuration finds publication register**

GIVEN OpenRegister has one or more registers installed  
AND at least one register's slug contains the substring `"publication"`  
WHEN `autoConfigure()` is called  
THEN that register is selected as the publication register  
AND for each of the 7 object types, a schema whose title matches the type name is located  
AND `{type}_register` and `{type}_schema` config keys are populated with the matched IDs

**Scenario 4.2 — Auto-configuration skips types with no matching schema**

GIVEN no schema exists whose title matches a particular object type  
WHEN `autoConfigure()` is called  
THEN that object type's config keys are left unchanged  
AND the other types that did match are still configured correctly

### Requirement: Track configuration version (REQ-SET-006)


**Priority:** Must  
**Status:** Implemented

The system MUST persist the app version at the time of a successful import and expose a comparison endpoint so the admin UI can detect when a re-import is needed.

**Scenario 6.1 — Version stored after successful import**

GIVEN a successful call to `loadSettings()`  
WHEN the import completes without error  
THEN the current app version is stored as `configuredVersion` in `IAppConfig`

**Scenario 6.2 — Version comparison detects upgrade**

GIVEN app version is `"0.7.9"` and stored `configuredVersion` is `"0.7.8"`  
WHEN `shouldLoadSettings()` is called  
THEN `version_compare("0.7.9", "0.7.8", ">")` returns `true`  
AND the function returns `true` (import needed)

**Scenario 6.3 — Version comparison on identical versions**

GIVEN app version equals stored `configuredVersion`  
WHEN `shouldLoadSettings()` is called  
THEN the function returns `false` (no import needed)

### Requirement: Manual import trigger with optional force parameter (REQ-SET-007)


**Priority:** Must  
**Status:** Implemented

The system MUST expose an admin-only endpoint to manually trigger configuration import, with a `force` flag that bypasses the version-compare guard.

**Scenario 7.1 — Manual import when versions match without force**

GIVEN app version equals stored `configuredVersion`  
WHEN a POST to `/api/settings/import` is made with `{"force": false}` (or force omitted)  
THEN `shouldLoadSettings()` returns `false`  
AND the import is skipped  
AND the response indicates the import was not needed

**Scenario 7.2 — Manual import with force=true**

GIVEN app version equals stored `configuredVersion`  
WHEN a POST to `/api/settings/import` is made with `{"force": true}`  
THEN the import proceeds regardless of version match  
AND the response includes `success: true`, import counts, and updated version info

**Scenario 7.3 — Manual import requires admin**

GIVEN a non-admin authenticated user  
WHEN a POST to `/api/settings/import` is made  
THEN the response status is 403

### Requirement: Publishing options (REQ-SET-008)


**Priority:** Should  
**Status:** Implemented

The system SHOULD expose three boolean publishing flags: `auto_publish_attachments`, `auto_publish_objects`, and `use_old_style_publishing_view`. All default to `false`.

**Scenario 8.1 — Default publishing options**

GIVEN a fresh installation with no previously stored publishing options  
WHEN `GET /api/settings/publishing` is called  
THEN the response is `{"auto_publish_attachments": false, "auto_publish_objects": false, "use_old_style_publishing_view": false}`

**Scenario 8.2 — Publishing options included in main settings response**

GIVEN publishing options are configured  
WHEN `GET /api/settings` is called  
THEN `configuration` includes all three publishing keys with their current values

### Requirement: Get and update publishing options separately (REQ-SET-009)


**Priority:** Should  
**Status:** Implemented

The system SHOULD provide dedicated endpoints for reading and updating publishing options independently of the main settings.

**Scenario 9.1 — Successful publishing options update**

GIVEN an admin user  
WHEN a POST to `/api/settings/publishing` is made with `{"auto_publish_attachments": true}`  
THEN the response status is 200  
AND `auto_publish_attachments` is now `"true"` in `IAppConfig`  
AND the other two flags retain their previous values

**Scenario 9.2 — Non-admin update rejected**

GIVEN a non-admin authenticated user  
WHEN a POST to `/api/settings/publishing` is made  
THEN the response status is 403

**Scenario 9.3 — Publishing options readable by non-admin**

GIVEN a non-admin authenticated user  
WHEN a GET to `/api/settings/publishing` is made  
THEN the response status is 200  
AND the current flags are returned

### Requirement: Version info endpoint (REQ-SET-010)


**Priority:** Must  
**Status:** Implemented

The system MUST expose a version info endpoint showing the current app version, the stored configured version, and whether they match.

**Scenario 10.1 — Version info when import is up to date**

GIVEN app version `"0.7.9"` and `configuredVersion` = `"0.7.9"`  
WHEN `GET /api/settings/version` is called  
THEN the response is `{"appVersion": "0.7.9", "configuredVersion": "0.7.9", "match": true}`

**Scenario 10.2 — Version info when import is needed**

GIVEN app version `"0.7.9"` and `configuredVersion` = `"0.7.8"`  
WHEN `GET /api/settings/version` is called  
THEN `match` is `false`  
AND the admin UI can display a "Re-import recommended" notice

### Requirement: Repair step for install/upgrade (REQ-SET-011)


**Priority:** Must  
**Status:** Implemented

The system MUST execute the `InitializeSettings` repair step on app install and upgrade to bootstrap the configuration without manual admin intervention.

**Scenario 11.1 — Repair step when OpenRegister is available**

GIVEN the app is installed or upgraded  
AND OpenRegister is installed  
WHEN the Nextcloud repair pipeline runs `InitializeSettings`  
THEN `SettingsService::loadSettings(force: false)` is called  
AND the repair step output reports the number of registers, schemas, and objects imported

**Scenario 11.2 — Repair step when OpenRegister is absent**

GIVEN the app is installed or upgraded  
AND OpenRegister is NOT installed  
WHEN the Nextcloud repair pipeline runs `InitializeSettings`  
THEN a warning is logged indicating OpenRegister is missing  
AND the repair step exits cleanly without throwing an exception

**Scenario 11.3 — Repair step is idempotent**

GIVEN the app is already configured with the current version  
WHEN `InitializeSettings` runs again (e.g., on a second repair pass)  
THEN `shouldLoadSettings()` returns `false`  
AND no duplicate import is performed

### Requirement: Nextcloud admin settings page (REQ-SET-012)


**Priority:** Must  
**Status:** Implemented

The system MUST provide a Nextcloud admin settings panel, accessible from `/settings/admin/{appid}`, rendered by `AdminRoot.vue` loaded via the `settings.js` webpack entry point.

**Scenario 12.1 — Admin settings page renders for admin user**

GIVEN an admin user  
WHEN they navigate to the Nextcloud admin settings and open the OpenCatalogi section  
THEN the settings page renders without errors  
AND `CnVersionInfoCard` is the first element  
AND the register/schema mapping UI for all 7 object types is visible  
AND the publishing options toggles are visible

**Scenario 12.2 — Admin settings page is NOT accessible as a frontend route**

GIVEN `AdminRoot.vue` is the `settings.js` entry root  
WHEN the vue-router is initialized  
THEN `AdminRoot.vue` has no route entry in `src/router/`  
AND navigating to any vue-router URL does not render `AdminRoot.vue`

**Scenario 12.3 — Settings page loads configuration on mount**

GIVEN the admin settings page is opened  
WHEN `Settings.vue` is mounted  
THEN it calls `GET /api/settings` via `@nextcloud/axios`  
AND populates the register/schema dropdowns with the returned `availableRegisters`  
AND displays the current mapping for each of the 7 object types

### Requirement: Enrich register listings with full schema objects (REQ-SET-013)


**Priority:** Should  
**Status:** Implemented

The system SHOULD enrich each entry in `availableRegisters` with the full schema objects (not just schema IDs) so the frontend mapping component can render schema dropdowns without a second API call.

**Scenario 13.1 — Schema enrichment on GET /api/settings**

GIVEN a register with ID `"1"` that owns schemas with IDs `"10"` and `"11"`  
WHEN `GET /api/settings` is called  
THEN `availableRegisters[0].schemas` contains two entries  
AND each entry has at minimum `id`, `title`, and `slug` fields (full schema objects from `SchemaMapper::find()`)

**Scenario 13.2 — Empty schemas array for register with no schemas**

GIVEN a register that has no schemas  
WHEN `GET /api/settings` is called  
THEN that register's `schemas` key is an empty array (not absent, not null)

### Requirement: Database migration history (REQ-SET-014)


**Priority:** Must  
**Status:** Implemented

The system MUST maintain all four database migrations in `lib/Migration/`. These are executed automatically by Nextcloud's migration system during app install or upgrade and MUST NOT be modified after they have been released.

**Scenario 14.1 — Migrations run in order on fresh install**

GIVEN a fresh Nextcloud installation with no prior OpenCatalogi data  
WHEN OpenCatalogi is installed  
THEN Nextcloud's migration system runs all 4 migrations in date order  
AND the resulting database state is consistent with the current app version

**Scenario 14.2 — Migrations are idempotent on upgrade**

GIVEN OpenCatalogi is already installed and migrations 1–3 have been applied  
WHEN the app is upgraded to a version that includes migration 4  
THEN only migration 4 runs  
AND migrations 1–3 are skipped (already applied)

**Scenario 14.3 — No existing migration files are modified**

GIVEN any of the 4 migration classes  
WHEN a code review is performed  
THEN none of the existing migration files have been modified after their initial release  
AND any schema changes in future versions introduce NEW migration files

#### Non-functional requirements of the admin-settings change

##### Security

- All write endpoints (`POST /api/settings`, `GET /api/settings/load`, `POST /api/settings/publishing`, `POST /api/settings/import`) MUST use `#[AuthorizedAdminSetting(Application::APP_ID)]`
- Read-only endpoints (`GET /api/settings`, `GET /api/settings/publishing`, `GET /api/settings/version`) carry `#[NoAdminRequired]` — they return no sensitive data
- Error responses MUST use static generic messages; `$e->getMessage()` MUST NOT be returned to clients
- All exceptions MUST be logged server-side with `$this->logger->error('Context', ['exception' => $e])`

##### Translations

- All user-visible strings in `Settings.vue` and `AdminRoot.vue` MUST use `t('opencatalogi', '...')` (ADR-007)
- Both `l10n/en.js` and `l10n/nl.js` MUST contain all keys used in the settings UI
- Translation keys MUST be in sentence case and English (ADR-007)

##### Frontend patterns

- `AdminRoot.vue` MUST NOT be registered in the vue-router (ADR-004)
- All `await store.action()` calls MUST be wrapped in `try/catch` with user-facing error feedback (ADR-004)
- All components used in templates MUST be imported AND registered in `components: {}` (ADR-004)
- Labels for all `NcSelect` elements MUST use the `inputLabel` prop — no manual `<label>` elements (ADR-004)
- Import from `@conduction/nextcloud-vue`, never directly from `@nextcloud/vue` (ADR-004)

## Change history

The following requirements described patterns that duplicated OR's `IAppConfig`
conventions. They are retained for traceability; implementation MUST NOT
re-introduce them.

| ID | Title | Reason removed |
|----|-------|----------------|
| SET-005 | Check and install/update OpenRegister dependency (minimum version 0.1.7) | REMOVED — re-implements Nextcloud's native dependency check; `appinfo/info.xml` `<dependencies>` is the only enforcement mechanism. The PHP `MIN_OPENREGISTER_VERSION` constant and any runtime version check in `SettingsService` are deleted. Superseded by SET-OR-004. |

SET-001 through SET-004, SET-006 through SET-017 are superseded by SET-OR-001
through SET-OR-006. Observable behaviours are preserved; the convention
ownership is now explicitly cited to OR's `IAppConfig`.

REQ-SET-005 (check and install the OpenRegister dependency) of the admin-settings change is not synced as a requirement: it is the SET-005 row above, removed and superseded by SET-OR-004.

## Admin-Config Key Inventory

This table is the **single canonical list** of all keys opencatalogi reads or
writes via `IAppConfig`. All keys use snake_case. Operators MUST set the
required keys before first use.

### Register / Schema Mappings (required)

| Key | Type | Default | Required | Description |
|-----|------|---------|----------|-------------|
| `catalog_source` | string | `"openregister"` | Yes | Always "openregister" |
| `catalog_register` | string | `""` | Yes | OpenRegister register ID for catalog objects |
| `catalog_schema` | string | `""` | Yes | OpenRegister schema ID for catalog objects |
| `listing_source` | string | `"openregister"` | Yes | Always "openregister" |
| `listing_register` | string | `""` | Yes | OpenRegister register ID for listing objects |
| `listing_schema` | string | `""` | Yes | OpenRegister schema ID for listing objects |
| `organization_source` | string | `"openregister"` | Yes | Always "openregister" |
| `organization_register` | string | `""` | Yes | OpenRegister register ID for organization objects |
| `organization_schema` | string | `""` | Yes | OpenRegister schema ID for organization objects |
| `theme_source` | string | `"openregister"` | Yes | Always "openregister" |
| `theme_register` | string | `""` | Yes | OpenRegister register ID for theme objects |
| `theme_schema` | string | `""` | Yes | OpenRegister schema ID for theme objects |
| `page_source` | string | `"openregister"` | Yes | Always "openregister" |
| `page_register` | string | `""` | Yes | OpenRegister register ID for page objects |
| `page_schema` | string | `""` | Yes | OpenRegister schema ID for page objects |
| `menu_source` | string | `"openregister"` | Yes | Always "openregister" |
| `menu_register` | string | `""` | Yes | OpenRegister register ID for menu objects |
| `menu_schema` | string | `""` | Yes | OpenRegister schema ID for menu objects |
| `glossary_source` | string | `"openregister"` | Yes | Always "openregister" |
| `glossary_register` | string | `""` | Yes | OpenRegister register ID for glossary objects |
| `glossary_schema` | string | `""` | Yes | OpenRegister schema ID for glossary objects |
| `publications_register` | string | `""` | Yes | OpenRegister register ID for publication objects |
| `publications_schema` | string | `""` | Yes | OpenRegister schema ID for publication objects |
| `ooapi_courses_source` | string | `"openregister"` | Yes | Always "openregister". See [ooapi-catalog-publication spec](../../changes/ooapi-catalog-publication/specs/ooapi-catalog-publication/spec.md) (OOAPI-010). |
| `ooapi_courses_register` | string | `""` | Yes | OpenRegister register ID for materialized `course` objects (OOAPI-003). |
| `ooapi_courses_schema` | string | `""` | Yes | OpenRegister schema ID for materialized `course` objects. |
| `ooapi_programs_source` | string | `"openregister"` | Yes | Always "openregister". |
| `ooapi_programs_register` | string | `""` | Yes | OpenRegister register ID for materialized `program` objects. |
| `ooapi_programs_schema` | string | `""` | Yes | OpenRegister schema ID for materialized `program` objects. |
| `ooapi_offerings_source` | string | `"openregister"` | Yes | Always "openregister". |
| `ooapi_offerings_register` | string | `""` | Yes | OpenRegister register ID for materialized `offering` objects. |
| `ooapi_offerings_schema` | string | `""` | Yes | OpenRegister schema ID for materialized `offering` objects. |

### OOAPI 5.0 Catalog Publication

| Key | Type | Default | Required | Description |
|-----|------|---------|----------|-------------|
| `ooapi_consumers` | string | `""` | No | Comma-separated Nextcloud usernames allowed to read OOAPI 5.0 feeds (OOAPI-008). Empty (default) allows any authenticated Nextcloud user — the underlying "credential" is that account's own Nextcloud app-password, no bespoke token store. Per-catalog scoping is NOT implemented; the allowlist is instance-wide. |

### Publishing Options

| Key | Type | Default | Required | Description |
|-----|------|---------|----------|-------------|
| `auto_publish_attachments` | string (bool) | `"false"` | No | When `"true"`, auto-create public share links for attachments on published objects. See [auto-publishing spec](../auto-publishing/spec.md). |
| `auto_publish_objects` | string (bool) | `"false"` | No | When `"true"`, auto-publish objects matching a catalog on creation. See [auto-publishing spec](../auto-publishing/spec.md). |
| `use_old_style_publishing_view` | string (bool) | `"false"` | No | Use legacy publishing view layout. |
| `publication_languages` | string (JSON list) | `["nl","en"]` | No | The languages editors can write a publication or catalogue in, as BCP 47 tags. Dutch is the source language and is always kept first. See [publication-translations](../../changes/archive/2026-11-24-publication-translations/design.md) (D6). |

### Broadcast Configuration (removed)

The two keys Phase 8 promoted from class constants, `broadcast_max_retries` and
`broadcast_request_timeout`, are removed by
[opencatalogi-delegate-broadcast-to-or-webhooks](../../changes/opencatalogi-delegate-broadcast-to-or-webhooks/):
broadcasts are retried by the retry policy of OpenRegister's
`opencatalogi.federation.broadcast` webhook (3 attempts, exponential, 30 s
timeout), and direct delivery makes one attempt with a fixed 30 s timeout. The
app reads neither key; `occ config:app:delete opencatalogi <key>` clears a
stored value. See [federation/spec.md](../federation/spec.md) FED-OR-001.

### Sitemap Configuration (Phase 8 — promoted from class constants)

| Key | Type | Default | Required | Description |
|-----|------|---------|----------|-------------|
| `sitemap_max_per_page` | int | `1000` | No | Maximum entries per sitemap page. Previously `SitemapService::MAX_PER_PAGE = 1000`. |

### Metadata-Quality Scoring (MQA/FAIR)

| Key | Type | Default | Required | Description |
|-----|------|---------|----------|-------------|
| `quality_weight_findability` | int | `25` | No | MQA dimension weight for findability (PQM-001). |
| `quality_weight_accessibility` | int | `25` | No | MQA dimension weight for accessibility (PQM-001). |
| `quality_weight_interoperability` | int | `20` | No | MQA dimension weight for interoperability (PQM-001). |
| `quality_weight_reusability` | int | `20` | No | MQA dimension weight for reusability (PQM-001). |
| `quality_weight_contextuality` | int | `10` | No | MQA dimension weight for contextuality (PQM-001). |

> The per-catalog DQV exposure toggle (PQM-002) is a `dqvExposure` field on the
> `catalog` object (not an `IAppConfig` key), mirroring `hasDcat` — it defaults off.

### Further Keys Read in `lib/`

Each row gives the type, the default an unset key reads as, the validation the
reading code applies and the effect. Registers and schemas named here are
OpenRegister IDs.

| Key | Type | Default | Required | Description |
|-----|------|---------|----------|-------------|
| `allow_internal_directories` | string (`yes`/`no`) | `"no"` | No | Validation: only `"yes"` counts, any other value is `"no"`. Effect: lets directory sync follow a URL that resolves to an internal address (a development switch). |
| `banner_dismissals_<uid>` | string (JSON list) | `"[]"` | No | Prefix key, one per user. Validation: a value that is not a JSON list reads as empty. Effect: the banners that user dismissed, so they are not shown again. |
| `comment_period_form_template` | string | `""` | No | Validation: used only when it contains `{remedy}`; `{remedy}` and `{id}` are URL-encoded. Effect: the reaction form link of a comment period; empty falls back to the app's own form. |
| `comment_period_schema` | string | `""` | No | OpenRegister schema ID of comment periods. Effect: comment-period checks and withdrawal read it; empty means none is configured. |
| `cors_allowed_origins` | string | `"*"` | No | Effect: the `Access-Control-Allow-Origin` value of the public API controllers. |
| `default_catalog_groups` | string (comma separated) | `""` | No | Validation: names are trimmed, empty ones dropped. Effect: the groups that may read and edit the first catalog when its scope is private; none leaves it to administrators. |
| `default_catalog_scope` | string (`public`/`private`) | `"public"` | No | Effect: a public scope lists the first catalog in the federated directory, a private one restricts it to `default_catalog_groups`. An empty stored value means the admin has not chosen yet. |
| `default_directory_url` | string (URL) | `https://directory.opencatalogi.nl/apps/opencatalogi/api/directory` | No | Effect: the directory the app offers as its default. |
| `depublication_schema` | string | `""` | No | OpenRegister schema ID of depublication records, read when a comment period is withdrawn. |
| `error_report_schema` | string | `""` | No | OpenRegister schema ID of error reports; empty refuses intake. |
| `instance_aliases` | string (comma separated) | `""` | No | Validation: lower-cased, trimmed, `host` or `host:port`. Effect: extra names under which this instance recognises itself, so directory sync skips itself. |
| `local_federation_hosts` | string (comma separated) | `""` | No | Validation: lower-cased, trimmed host names. Effect: hosts a directory entry may name although they are local (development SSRF allowlist). |
| `metadata_suggestion_schema` | string | `""` | No | OpenRegister schema ID that stores metadata suggestions. |
| `obligation_source_schema` | string | `""` | No | OpenRegister schema ID of the sources that obligations are read from. |
| `onboarding_completed_version` | string (number) | `""` | No | Written by the setup flow with the setup version it completed. Effect: tells the app whether the first-run setup is up to date. |
| `public_api_cache_seconds` | string (number) | `"60"` | No | Validation: read as an integer. Effect: how long an anonymous public answer may be cached; signed-in callers are never cached. |
| `publication_register` | string | `""` | No | OpenRegister register ID of publications, used by the Woo and catalog scope services. |
| `publication_schema` | string | `""` | No | OpenRegister schema ID of publications, used by retention, most-viewed and the catalog scope backfill. |
| `publication_url_catalog` | string | `"publications"` | No | Validation: trimmed. Effect: the catalog slug used to build a link to a publication. |
| `publication_url_template` | string | `""` | No | Validation: used only when it contains `{id}`, which is URL-encoded. Effect: the link to a publication on the site; empty uses the portal page when portaliq is installed. |
| `quality_weight_<dimension>` | int | see the metadata-quality table | No | Prefix key for the five dimensions listed above. Validation: read as an integer. |
| `search_backend` | string (`database`/`elasticsearch`) | `"database"` | No | Validation: anything but `elasticsearch` reads as `database`. Effect: which search backend the health check probes. |
| `search_backend_url` | string (URL) | `""` | No | Effect: the address the health check probes for an Elasticsearch backend. |
| `service_status_schema` | string | `""` | No | OpenRegister schema ID of service status components on the portal index. |
| `status_staleness_hours` | int | `24` | No | Effect: after this many hours without a report a service status component reads as stale. |
| `sync_interval_seconds` | int | `3600` | No | Validation: clamped between 900 and 86400 when read and when written. Effect: how often the directory sync job runs. |
| `woo_request_schema` | string | `""` | No | OpenRegister schema ID of Woo requests, read when records are handed over. |

### Instance Settings Reported by `SettingsService`

| Key | Type | Default | Required | Description |
|-----|------|---------|----------|-------------|
| `publication_review_required` | string (bool) | `"true"` | No | Validation: only `"true"` counts. Effect: review is on until an administrator turns it off; publications then need a review before they are published (REQ-PLC-001). |
| `dcat_instance_title` | string | `"OpenCatalogi"` | No | Effect: the title of the instance in the DCAT catalogue feed. |
| `dcat_publisher_name` | string | `""` | No | Effect: the publisher name in the DCAT feed, unless a catalog names its own. |
| `dcat_publisher_uri` | string (URI) | `""` | No | Effect: the publisher URI in the DCAT feed, unless a catalog names its own. |
| `dcat_default_license` | string (URI) | `"http://creativecommons.org/publicdomain/zero/1.0/"` | No | Effect: the licence of a dataset that names none. |
| `dcat_contact_point` | string | `""` | No | Effect: the contact point in the DCAT feed, unless a catalog names its own. |
| `woo_index_registration_status` | string | `"not_registered"` | No | Effect: where the registration with the Woo index stands. |
| `woo_index_registration_url` | string (URL) | `""` | No | Effect: the Woo index address the instance registered with. |
| `woo_index_registration_at` | string (date-time) | `""` | No | Effect: when the registration was made. |
| `woo_index_registration_answer` | string | `""` | No | Effect: the answer the Woo index gave to the registration. |
| `channel_sources` | string (JSON object) | `"{}"` | No | Effect: the sources that feed each publication channel. |
| `search_indexing` | string | `"allowed"` | No | Effect: whether search engines may index the public pages. |
| `publication_embargo_lift_groups` | string (JSON list) | `["admin"]` | No | Effect: the groups that may lift an embargo (REQ-PSG-002). |

### Version Tracking

| Key | Type | Default | Required | Description |
|-----|------|---------|----------|-------------|
| `installed_version` | string | `""` | No | Last-configured app version. Used to detect upgrades and trigger settings reload. |

## Breaking Changes

| Breaking change | Old behaviour | New behaviour |
|---|---|---|
| `SettingsService::MIN_OPENREGISTER_VERSION = '0.1.7'` removed | PHP runtime version check called in SettingsService | Constant deleted; Nextcloud's `appinfo/info.xml` `<dependencies>` enforces the minimum OR version at install time. Code that reads the constant will throw a `ClassConstant not found` error. |
| `BroadcastService::MAX_RETRIES` / `REQUEST_TIMEOUT` promoted | Class constants 3 / 30 hardcoded | Read from `IAppConfig` keys `broadcast_max_retries` / `broadcast_request_timeout` (defaults unchanged). Code that reads the constants directly will throw. |
| `SitemapService::MAX_PER_PAGE` promoted | Class constant 1000 hardcoded | Read from `IAppConfig` key `sitemap_max_per_page` (default unchanged). |

## API Endpoints

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/settings` | Get current settings (authenticated) |
| PUT | `/api/settings` | Update settings — canonical write, OR AppHost dialect (admin only) |
| POST | `/api/settings` | Update settings — legacy alias for `PUT`, delegates to it (admin only) |
| GET | `/api/settings/load` | Load settings from publication_register.json (admin only) |
| GET | `/api/settings/publishing` | Get publishing options (authenticated) |
| POST | `/api/settings/publishing` | Update publishing options (admin only) |
| GET | `/api/settings/version` | Get version info (authenticated) |
| POST | `/api/settings/import` | Manually trigger configuration import (admin only) |

## References

- OR `IAppConfig` conventions (upstream dependency)
- `.claude/audit-2026-05-03/02-spec-rewrite.md` (Stream 2 NEEDS-REWRITE rationale)
- `.claude/audit-2026-05-03/04-hardcoded.md` (Stream 4 — Phase 8 magic-number cleanup)
- `openspec/changes/opencatalogi-adopt-or-abstractions/` (Phase 7 + Phase 8 implementation change)
- ADR-022 — Apps consume OR abstractions
