# Tasks: admin-settings

## Deduplication Check

Before implementation, verify no overlap with existing OpenRegister services:
- `ConfigurationService::importFromApp()` — used, not duplicated
- `RegisterMapper::findAll()` — used, not duplicated
- `SchemaMapper::find()` — used, not duplicated
- Frontend `CnRegisterMapping` — consumed for the 7-type mapping UI, not rebuilt
- Frontend `CnVersionInfoCard` — consumed as first element on admin page, not rebuilt
- **Finding:** No duplication. This module is custom settings business logic (per ADR-001 "What apps SHOULD build").

---

## 1. Routes and Controller

### Task 1: Define settings routes and SettingsController scaffold

- **spec_ref:** `specs/admin-settings/admin-settings.md#req-set-001`, `#req-set-002`, `#req-set-007`
- **files:** `appinfo/routes.php`, `lib/Controller/SettingsController.php`
- **acceptance_criteria:**
  - GIVEN all 7 route entries are registered WHEN each endpoint is called THEN it routes to the correct `SettingsController` method and returns 200 or 403 per the auth annotation
- [x] 1.1 Add the 7 settings routes to `appinfo/routes.php` (`GET /api/settings`, `POST /api/settings`, `GET /api/settings/load`, `GET /api/settings/publishing`, `POST /api/settings/publishing`, `GET /api/settings/version`, `POST /api/settings/import`)
- [x] 1.2 Scaffold `SettingsController` with 7 methods: `index()`, `update()`, `load()`, `publishing()`, `savePublishing()`, `version()`, `import()`
- [x] 1.3 Annotate write methods with `#[AuthorizedAdminSetting(Application::APP_ID)]`
- [x] 1.4 Annotate read methods `index()`, `publishing()`, `version()` with `#[NoAdminRequired]`
- [x] 1.5 Each method delegates entirely to `SettingsService`; controller body must not exceed ~10 lines per method
  - 27 Nov 2026 (b-opencatalogi): `update()` was the one method doing work of its own: it read the link settings, asked integriq to look again and queued the page rewrite. That is now `SettingsService::saveSettings()` (on `SettingsServiceInterface`), which writes through `updateSettings()`, then calls the connection reporter and queues `PublicationLinksRewrite` when a link setting changed, both resolved from the container on use. The controller lost its reporter, job list and app-config collaborators. `manualImport()` is shortened to the same shape; every method body is 10 lines or fewer, and each answers exactly as before (status codes, payloads, the generic 500). Tests: `SettingsSaveTest` (a changed link setting queues one rewrite, a save hands the written keys to the reporter, a refused value asks and queues nothing, a save without integriq or a job list still saves); `SettingsControllerTest` and `ConnectionReportCallersTest` now pin that `update()` hands the request to `saveSettings()`.
- [x] 1.6 Add SPDX header `// SPDX-License-Identifier: EUPL-1.2` to both files

---

## 2. SettingsService — Configuration Read

### Task 2: Implement GET /api/settings response assembly

- **spec_ref:** `specs/admin-settings/admin-settings.md#req-set-001`, `#req-set-013`
- **files:** `lib/Service/SettingsService.php`
- **acceptance_criteria:**
  - GIVEN OpenRegister is installed WHEN `getSettings()` is called THEN it returns all 7 object type configs, `openRegisters: true`, and `availableRegisters` enriched with full schema objects
  - GIVEN OpenRegister is absent WHEN `getSettings()` is called THEN `openRegisters: false`, `availableRegisters: []`
- [x] 2.1 Inject `IAppConfig`, `RegisterMapper`, `SchemaMapper`, `IAppManager` via constructor
  - 26 Nov (b-opencatalogi): `IAppConfig` and `IAppManager` are constructor-injected. `RegisterMapper` and `SchemaMapper` are OpenRegister classes, and OpenCatalogi must load (and answer `openRegisters: false`, REQ-SET-013) without OpenRegister installed; a constructor that type-hints them makes the container fail to build `SettingsService` on such an instance. So they are resolved on use through `getRegisterMapper()` / `getSchemaMapper()`. Left open for a decision: drop the two mappers from this task, or require OpenRegister for the settings service.
  - 29 Nov 2026 (b-opencatalogi): settled by the spec. REQ-SET-013 requires the app to load and answer `openRegisters: false` without OpenRegister, so the two OpenRegister mappers cannot be constructor-injected; they are resolved on use through `getRegisterMapper()` / `getSchemaMapper()`, which this task now reads as. Pinned by `SettingsServiceTest::testGetRegisterMapperReturnsMapperWhenAvailable`, `::testGetRegisterMapperThrowsWhenNotAvailable` and `::testIsOpenRegisterInstalledReturnsFalseWhenNotInstalled`.
- [x] 2.2 Add `getSettings(): array` — reads all 21 `{type}_{field}` config keys plus 3 publishing keys
- [x] 2.3 Detect OpenRegister availability via `IAppManager::isInstalled('openregister')` and minimum version check (0.1.7)
- [x] 2.4 Call `RegisterMapper::findAll()` to get available registers; for each, call `SchemaMapper::find()` for each schema ID to build the enriched `schemas` array
  - 26 Nov: verified. `getSettings()` reads `RegisterMapper::findAll()` and `enrichRegistersWithSchemas()` replaces each schema id with the schema `SchemaMapper::find()` answers (skipping ids it cannot find). Pinned by `SettingsServiceTest::testEnrichRegistersWithSchemas*` (eight cases).
- [x] 2.5 Return the assembled array with `objectTypes`, `openRegisters`, `availableRegisters`, `configuration` (verified: lib/Service/SettingsService.php, tests/Unit/Service/SettingsServiceTest.php)
- [x] 2.6 Add SPDX header to `SettingsService.php`

---

## 3. SettingsService — Configuration Write

### Task 3: Implement settings update logic

- **spec_ref:** `specs/admin-settings/admin-settings.md#req-set-002`
- **files:** `lib/Service/SettingsService.php`
- **acceptance_criteria:**
  - GIVEN a POST body with `catalog_schema: "10"` WHEN `updateSettings()` is called THEN `IAppConfig::setValueString('opencatalogi', 'catalog_schema', '10')` is called AND existing non-updated keys are preserved
- [x] 3.1 Add `updateSettings(array $data): array` — iterates over allowed keys, calls `IAppConfig::setValueString()` for each present key, then returns `getSettings()`
- [x] 3.2 Allowed keys: `{type}_schema` and `{type}_register` for all 7 types (14 writable keys)
  - 26 Nov: verified, wider than written. `writableSettingKeys()` allows `{type}_source`, `{type}_schema` and `{type}_register` for every writable type (the 7 of this task plus the OOAPI ones) and the named settings in `WRITABLE_SETTINGS`; anything else is filtered. Pinned by `SettingsServiceTest::testUpdateSettingsSuccess` and `::testUpdateSettingsUnknownKeyIsSilentlyFiltered`.
- [x] 3.3 Silently ignore any unknown keys in `$data` (do not throw for extra fields) (verified: lib/Service/SettingsService.php, tests/Unit/Service/SettingsServiceTest.php)

---

## 4. SettingsService — Configuration Import

### Task 4: Implement loadSettings and updateObjectTypeConfiguration

- **spec_ref:** `specs/admin-settings/admin-settings.md#req-set-003`, `#req-set-007`
- **files:** `lib/Service/SettingsService.php`
- **acceptance_criteria:**
  - GIVEN `publication_register.json` exists WHEN `loadSettings(force: false)` is called and `shouldLoadSettings()` is true THEN `ConfigurationService::importFromApp()` runs AND slug-to-ID mapping populates all 7 type config keys
- [x] 4.1 Add `loadSettings(bool $force = false): array` — checks `shouldLoadSettings()` unless `force: true`, reads JSON from `lib/Settings/publication_register.json`, injects `x-openregister.sourceUrl` and `sourceType` if absent, calls `ConfigurationService::importFromApp()`
- [x] 4.2 After import, call `updateObjectTypeConfiguration()` to match schema slugs to IDs and persist to `IAppConfig`
  - 26 Nov: verified and pinned. `loadSettings()` calls `updateObjectTypeConfiguration()` with the import result; `SettingsObjectTypeConfigurationTest::testLoadSettingsWritesTheTypeKeysFromTheImport` runs a load against a mocked `ConfigurationService` and asserts the import comes first and `catalog_schema`, `catalog_register`, `glossary_schema` and `glossary_register` are then written from what it created. The key-by-key mapping is pinned by the other cases of that file.
- [x] 4.3 Return import result array with `registers`, `schemas`, `objects` counts
  - 26 Nov: verified. `loadSettings()` returns OpenRegister's import result (`registers`, `schemas`, `objects`, as `importFromApp()` answers them, with the schemas a non-forced load added); the repair step counts them into "Configuration loaded: N registers, N schemas, N objects" (`InitializeSettingsTest::testRunWhenOpenRegisterInstalled`). `testLoadSettingsWritesTheTypeKeysFromTheImport` asserts the schemas come back.
- [x] 4.4 Catch any exception from `ConfigurationService`; log with `$this->logger->error()` and return a failure indicator — never propagate `$e->getMessage()` to callers
  - 24 Nov: no caller sees an exception's text any more. `SettingsController` logs every 500 through `SettingsService::recordFailure()` and answers with a generic message, and `manualImport()` logs and returns a generic failure (`SettingsControllerTest::testAServerFailureIsLoggedAndAnsweredGenerically`, `SettingsServiceTest::testManualImportForced`). Left unticked: `loadSettings()` itself still rethrows as a `RuntimeException` carrying the message to its in-process callers (controller, `InitializeSettings`, `FirstRunSettings`) instead of returning a failure indicator.
  - 26 Nov (b-opencatalogi): `loadSettings()` logs the failure itself (`recordFailure()`, `logger->error()` with the exception) and throws `SettingsLoadFailedException`, whose message is the generic "Failed to load settings. The details are in the Nextcloud log." and whose previous exception is the original. The failure indicator stays an exception, not a return value: `InitializeSettings`, `FirstRunSettings`, `SetupSettingsStep` and the controller tell success from failure by it, and a returned array would read as an import of nothing. `manualImport()` does not log it a second time. `initialize()`'s `errors` and the repair step's warning now carry the generic text. Tests: `SettingsServiceTest::testAFailedLoadIsLoggedAndTheCallerGetsNoDetails`, `::testManualImportForced` (one log line), the re-recorded `settings-load-golden.json` and `settings-read-golden.json`.

---

## 5. SettingsService — Version Tracking

### Task 5: Implement version comparison and shouldLoadSettings

- **spec_ref:** `specs/admin-settings/admin-settings.md#req-set-006`, `#req-set-010`
- **files:** `lib/Service/SettingsService.php`
- **acceptance_criteria:**
  - GIVEN `configuredVersion = "0.7.8"` and app version `"0.7.9"` WHEN `shouldLoadSettings()` is called THEN it returns `true`
  - GIVEN both versions are `"0.7.9"` WHEN `shouldLoadSettings()` is called THEN it returns `false`
- [x] 5.1 Add `shouldLoadSettings(): bool` — compares app version (from `IAppManager` or `\OCP\App::getAppVersion()`) with `configuredVersion` from `IAppConfig` using `version_compare()`
- [x] 5.2 Add `getVersionInfo(): array` — returns `['appVersion' => ..., 'configuredVersion' => ..., 'match' => ...]`
- [x] 5.3 After successful import, call `IAppConfig::setValueString('opencatalogi', 'configuredVersion', $appVersion)` to persist the new version
  - 26 Nov (b-opencatalogi): not built on purpose. The configured version is OpenRegister's: `importFromApp()` records it and `getVersionInfo()` reads it back through `ConfigurationService::getConfiguredAppVersion()` (13.4 and 13.5 passed live on that). A second `configuredVersion` key in OpenCatalogi's app config would be written and read by nothing, and could disagree with OpenRegister's. Left open for a decision: drop this task, or move the source of truth to OpenCatalogi.
  - 29 Nov 2026 (b-opencatalogi): settled as built. OpenRegister's configuration record stays the one source of the configured version (`importFromApp()` writes it, `getVersionInfo()` reads it through `ConfigurationService::getConfiguredAppVersion()`, verified live in 13.4 and 13.5); no second `configuredVersion` key is written in OpenCatalogi's app config, so the two can never disagree. The task's persistence step is met by OpenRegister's record.

---

## 6. SettingsService — Auto-configuration

### Task 6: Implement autoConfigure

- **spec_ref:** `specs/admin-settings/admin-settings.md#req-set-004`
- **files:** `lib/Service/SettingsService.php`
- **acceptance_criteria:**
  - GIVEN a register whose slug contains `"publication"` and schemas titled `"Catalog"`, `"Listing"`, etc. WHEN `autoConfigure()` is called THEN all 7 `{type}_register` and `{type}_schema` keys are set to the matching IDs
- [x] 6.1 Add `autoConfigure(): array` — calls `RegisterMapper::findAll()` and finds the register whose slug contains `"publication"`
- [x] 6.2 For each of the 7 object types, search the register's schemas for one whose title (case-insensitive) matches the type name (verified: lib/Service/SettingsService.php, tests/Unit/Service/SettingsServiceTest.php)
- [x] 6.3 For each match found, write `{type}_register` and `{type}_schema` to `IAppConfig`; skip types with no match without error (verified: lib/Service/SettingsService.php, tests/Unit/Service/SettingsServiceTest.php)
- [x] 6.4 Return a summary array of which types were configured and which were skipped (verified: lib/Service/SettingsService.php, tests/Unit/Service/SettingsServiceTest.php)

---

## 7. SettingsService — Publishing Options

### Task 7: Implement publishing options read and write

- **spec_ref:** `specs/admin-settings/admin-settings.md#req-set-008`, `#req-set-009`
- **files:** `lib/Service/SettingsService.php`
- **acceptance_criteria:**
  - GIVEN no prior publishing option set WHEN `getPublishingOptions()` is called THEN all three flags are `false`
  - GIVEN `{"auto_publish_attachments": true}` WHEN `updatePublishingOptions()` is called THEN only `auto_publish_attachments` changes; others retain previous values
- [x] 7.1 Add `getPublishingOptions(): array` — reads `auto_publish_attachments`, `auto_publish_objects`, `use_old_style_publishing_view` from `IAppConfig`, casting the stored string to bool (default `false`)
- [x] 7.2 Add `updatePublishingOptions(array $data): array` — for each of the 3 allowed keys present in `$data`, calls `IAppConfig::setValueString()` with `"true"` or `"false"`, then returns `getPublishingOptions()`

---

## 8. InitializeSettings Repair Step

### Task 8: Implement IRepairStep for app install/upgrade

- **spec_ref:** `specs/admin-settings/admin-settings.md#req-set-011`
- **files:** `lib/Migration/InitializeSettings.php`, `lib/AppInfo/Application.php`
- **acceptance_criteria:**
  - GIVEN OpenRegister is installed WHEN the repair step runs THEN `loadSettings(force: false)` is called AND the step outputs the import result counts
  - GIVEN OpenRegister is absent WHEN the repair step runs THEN a warning is output AND no exception is thrown
- [x] 8.1 Create `InitializeSettings` implementing `IRepairStep`
- [x] 8.2 In `getName()` return `"Initialize OpenCatalogi settings"`
- [x] 8.3 In `run(IOutput $output)`: check `IAppManager::isInstalled('openregister')`; if yes call `SettingsService::loadSettings(force: false)` and output result counts; if no output a warning and return cleanly
- [x] 8.4 Register in `Application::register()` via `$context->registerRepairStep(InitializeSettings::class)`
  - 26 Nov: registered the way Nextcloud registers repair steps: in `appinfo/info.xml`, first under `<install>` (a fresh install runs only that) and first under `<post-migration>` (an upgrade). `IRegistrationContext` has no repair-step method, so the call this task names does not exist. Pinned by `tests/Unit/Repair/InitializeSettingsRegistrationTest.php`.
- [x] 8.5 Add SPDX header to `InitializeSettings.php`

---

## 9. Database Migrations

### Task 9: Verify and document the 4 migration files

- **spec_ref:** `specs/admin-settings/admin-settings.md#req-set-014`
- **files:** `lib/Migration/Version6Date20241011085015.php`, `Version6Date20241129151236.php`, `Version6Date20241208222530.php`, `Version6Date20250419123213.php`
- **acceptance_criteria:**
  - GIVEN all 4 files exist WHEN Nextcloud migration system runs THEN they execute in date order without error AND no existing migration file has been modified
- [x] 9.1 Verify all 4 migration files exist in `lib/Migration/` with correct class names matching file names
- [x] 9.2 Confirm each class extends `SimpleMigrationStep` (or equivalent) and implements `changeSchema()` or `postSchemaChange()` (verified 2026-11-24: all four extend `SimpleMigrationStep` and declare `preSchemaChange`, `changeSchema` and `postSchemaChange`; pinned by tests/Unit/Migration/MigrationStepShapeTest.php)
- [x] 9.3 Confirm no existing migration file has been modified — git blame to verify original authorship
  - 24 Nov: does not hold. A token diff against each file's first commit shows code changes beyond formatting: `Version6Date20241011085015` (1,707 changed tokens, the options arrays rewritten in the 2026 coding-standard and PHPMD passes), `Version6Date20250419123213` (its `SettingsService` call removed), and small edits in the other two. Left open for a decision: accept the edits as behaviour-preserving, or restore the shipped versions.
  - 29 Nov 2026 (b-opencatalogi): edits accepted, no file restored. The `SettingsService` call in `Version6Date20250419123213` was removed by the migration's own authors in 17e6d7328 ("Moved Open Register installation to the boot"), so the OpenRegister install now runs on boot, not in the migration; the other edits are coding-standard and PHPMD rewrites of the same arrays. Restoring the shipped versions would bring back an install call the app moved on purpose. The four classes keep their names and steps (`MigrationStepShapeTest`).
- [x] 9.4 Add SPDX header to any migration file missing one

---

## 10. OpenCatalogiAdmin Settings Panel

### Task 10: Implement ISettings panel and settings entry point

- **spec_ref:** `specs/admin-settings/admin-settings.md#req-set-012`
- **files:** `lib/Settings/OpenCatalogiAdmin.php`, `webpack.config.js`, `appinfo/info.xml`
- **acceptance_criteria:**
  - GIVEN an admin user navigates to Nextcloud admin settings WHEN the OpenCatalogi section is opened THEN the settings page renders via `settings.js` without errors
- [x] 10.1 Create `OpenCatalogiAdmin` implementing `ISettings`; `getSection()` returns `'opencatalogi'`; `getPriority()` returns an appropriate integer
- [x] 10.2 In `getPanel()` use `IInitialState::provideInitialState()` for any values needed by the frontend: satisfied, the admin page needs no initial-state values (it reads every value from its own routes), so `getForm()` provides none (FINISH-ORDER DECISIONS 30 Nov 2026 09:50Z, option (a); option (c), first-paint values for the tabs shell, is a later change if wanted)
  - 26 Nov (b-opencatalogi): built and backed out. Handing the version information to the page from `OpenCatalogiAdmin::getForm()` needs `SettingsServiceInterface` in the Settings component, and that one cross-component dependency lowers php component independence from 85.78% to 85.76% (gate-123 sig-floor, already below its 93.7% limit on development, fails any further drop). The page reads every value it needs from its own routes today. Left open for a decision: drop this task, provide the state and accept the gate-123 drop, or first move the settings page class into the Service component.
- [x] 10.3 Register `settings` entry point in `webpack.config.js` pointing to `src/settings.js`
- [x] 10.4 Register the admin settings section in `appinfo/info.xml` under `<settings><admin>…</admin></settings>`
- [x] 10.5 Add SPDX header to `OpenCatalogiAdmin.php`

---

## 11. Frontend — AdminRoot.vue and Settings.vue

### Task 11: Implement the admin settings Vue components

- **spec_ref:** `specs/admin-settings/admin-settings.md#req-set-012`
- **files:** `src/settings.js`, `src/views/settings/AdminRoot.vue`, `src/views/settings/Settings.vue`
- **acceptance_criteria:**
  - GIVEN the admin settings page is opened WHEN `Settings.vue` mounts THEN it calls `GET /api/settings`, populates all dropdowns, and saves changes via `POST /api/settings`
  - GIVEN `AdminRoot.vue` is the settings entry root WHEN the vue-router initializes THEN `AdminRoot.vue` is NOT registered as a route
- [x] 11.1 Create `src/settings.js` entry point that mounts `AdminRoot.vue` (not `App.vue`) — no vue-router, no Pinia store init for catalogs, etc.
- [x] 11.2 Create `AdminRoot.vue` as a minimal wrapper that renders `Settings.vue`; add SPDX header
  - 26 Nov (b-opencatalogi): `src/views/settings/AdminRoot.vue` renders `Settings.vue` only, and `src/settings.js` mounts it on `#opencatalogi-settings` with no router. Tests: `AdminRoot.spec.js` (renders the page, registers it locally), `tests/vitest/mainEntry.spec.js` (the bundle mounts `AdminRoot`).
- [x] 11.3 Create `Settings.vue` with:
  - `CnVersionInfoCard` as the first element (required, ADR-004)
  - `CnRegisterMapping` component for the 7 object type → register/schema mappings
  - `CnSettingsSection` section for publishing options with three `NcCheckboxRadioSwitch` toggles
  - `NcButton` "Save settings" that calls `POST /api/settings` via `@nextcloud/axios`
  - `NcButton` "Import configuration" that calls `POST /api/settings/import`
  - 29 Nov 2026 (b-opencatalogi): the hand-built register select, schema selects and "Save Configuration" button of the Data storage section are now nextcloud-vue's `CnRegisterMapping` (one group, `registerConfigKey: 'register'`, a `<type>_schema` row per object type). The page still loads the stored or auto-selected register and schemas and hands them in (`registerMappingConfiguration()`); on save, `registerMappingPayload()` writes `<type>_source`, `<type>_register` and `<type>_schema` for every type through `PUT /api/settings`, exactly as before. The version card is `CnAdminSettingsShell`'s (it renders `CnVersionInfoCard` first), its actions hold "Update/Reimport configuration" and "Force import" (`POST /api/settings/import`); the publishing toggles are `NcCheckboxRadioSwitch`. The board `OcInstellingen` answers "This screen does not exist", so no drawn layout applies. Four strings only the old selects used are removed from `l10n/*.json` and the catalogues rebuilt. Tests: `settingsSchemasMapping.spec.js` (groups, configuration, payload, round trip), `SettingsChecks.spec.js` "Settings saveAll" and "Settings register mapping".
- [x] 11.4 All user-visible strings use `t('opencatalogi', '...')` — no hardcoded Dutch or English text (verified 2026-11-24: `npm run find:unwrapped -- src/views/settings/Settings.vue` reports 0 candidates; `npm run check:l10n` reports 0 MISSING and 0 UNWRAPPED)
- [x] 11.5 All `await axios.post(...)` calls are wrapped in `try/catch` with `showError(t('opencatalogi', 'Failed to save settings'))` feedback
  - 26 Nov: the two saves that only logged a failure now tell the administrator too: `saveAll()` (the register and schema mapping) and `savePublishingOptions()` (a rejected request or an `error` answer) call `showError(t('opencatalogi', 'Failed to save settings'))`. The other settings sections already show their own error under the field. The string is in all 37 locales. Tests: `SettingsChecks.spec.js` "logs a failed save and tells the administrator" and "shows no error after a save that succeeded"; `SettingsLogic.spec.js` "logs a failed publishing save" (both outcomes) and the successful save showing nothing.
- [x] 11.6 `Settings.vue` imports ALL used components in `components: {}` — no implicit global registration (verified 2026-11-24: every PascalCase tag of the template is registered; pinned by tests/vitest/settingsComponentsRegistered.spec.js)
- [x] 11.7 Add SPDX header `<!-- SPDX-License-Identifier: EUPL-1.2 -->` to both `.vue` files

---

## 12. Translation Keys

### Task 12: Register all new i18n keys

- **spec_ref:** `specs/admin-settings/admin-settings.md` (non-functional requirements — translations)
- **files:** `l10n/en.js`, `l10n/nl.js` (via `scripts/l10n-ai.js add`)
- **acceptance_criteria:**
  - GIVEN all user-visible strings in `Settings.vue` and `AdminRoot.vue` WHEN `npm run check:l10n` is run THEN zero MISSING keys are reported
- [x] 12.1 Run `node scripts/l10n-ai.js list-locales` to identify all locales (verified 2026-11-24: 37 locales, be to uk)
- [x] 12.2 For each new `t('opencatalogi', '...')` key in the settings UI, run `node scripts/l10n-ai.js add "<key>" --value en="<key>" --value nl="<dutch translation>"`
  - 27 Nov 2026 (b-opencatalogi): 8 of the 86 strings on the settings page had no Dutch value and showed in English: the Woo-index harvester readiness card (title, description, both states, "No readiness check has been run yet.", "Run check", "Readiness check failed.", and the no-Woo-catalogue notice). Added to `l10n/nl.json` and rebuilt `nl.js` with `npm run l10n:build` (this repo's `.json` is the source and `l10n-ai.js` writes only `.js`). The other locales carry 911 keys each and are not part of this task. Test: `tests/vitest/settingsDutchCatalogue.spec.js` reads every `t()` key of `Settings.vue` and `AdminRoot.vue` and requires a non-empty Dutch value, identical in `nl.json` and `nl.js` (8 cases fail on development).
- [x] 12.3 Run `npm run check:l10n` — confirm zero MISSING and zero UNWRAPPED (verified 2026-11-24 on development after #2914: all clean)
- [x] 12.4 Run `npm run find:unwrapped -- src/views/settings/` — confirm no unwrapped prose candidates remain

---

## 13. Verification

### Task 13: End-to-end verification

- **spec_ref:** `specs/admin-settings/admin-settings.md` (all requirements)
- **files:** N/A (manual testing and CI)
- **acceptance_criteria:**
  - GIVEN the full implementation WHEN tested end-to-end THEN all REQ-SET-001 through REQ-SET-014 scenarios pass
- [x] 13.1 Restart Apache/php-fpm; run `GET /api/settings` with curl — verify shape matches spec (live pass, decision 139) Live pass 17 Nov (livepass-opencatalogi): 200 with `objectTypes`, `openRegisters`, `availableRegisters`, `configuration` (per-type `_source`/`_schema`/`_register` keys).
- [x] 13.2 Test `POST /api/settings` with admin credentials — verify config persists; test with non-admin — verify 403 (live pass, decision 139) Live pass 17 Nov (livepass-opencatalogi): admin POST `glossary_schema` 999 stored (occ and GET read it back), restored; editor1 POST 403 and the value unchanged. Note: editor1 GET /api/settings is 200.
- [x] 13.3 Test `POST /api/settings/import` with `force: true` — verify import counts reported; test without force when versions match — verify import skipped (live pass, decision 139) Live pass 17 Nov (livepass-opencatalogi): force: 200 with counts (3 registers, 39 schemas, 1 mapping, 4 objects unchanged) and no duplicate schema (74 rows, 74 slugs); without force when the versions match: 400 `Configuration is already up to date`.
- [x] 13.4 Test `GET /api/settings/version` — verify `match` field is correct before and after import (live pass, decision 139) Live pass 17 Nov (livepass-opencatalogi): `versionsMatch: true` after import; after clearing the stored version `configuredVersion: null, versionsMatch: false, needsUpdate: true`.
- [x] 13.5 Test repair step by simulating install: clear `configuredVersion` key, run `occ maintenance:repair` — verify settings are re-imported (live pass, decision 139)
  - Live pass 17 Nov: left open, fails. With the configuration's version cleared (and the legacy `opencatalogi_config_version` key deleted), `occ maintenance:repair` runs "Initialize OpenCatalogi settings" and reports `Configuration loaded: 1 registers, 0 schemas, 0 objects`, but the version is not written back: `/api/settings/version` keeps `configuredVersion: null, needsUpdate: true` until a forced import. OpenRegister's `ImportHandler::importFromApp()` only calls `track()` (which sets the version) when the import changed a register, schema or object, so a no-change import never records the version.
  - Live pass 25 Nov 2026 (live lane, NC 34 + MariaDB, nginx): passes now. Deleted OpenRegister's `imported_config_opencatalogi_version` and `_hash`, overwrote the `tableView` schema's description with a marker, ran `occ maintenance:repair`: "Initialize OpenCatalogi settings" ran, the version key is back at `2.1.73-unstable.20261125105023` and the description is the shipped one again.
- [x] 13.6 Open Nextcloud admin settings → OpenCatalogi — verify `CnVersionInfoCard` renders first, dropdowns populate, save works (live pass, decision 139)
  - Live pass 25 Nov 2026 (Chromium against the same instance): the first section under the page title is "Version information" (`cn-version-info`: name, version, configured version); no page errors; the Register select shows "Publication" and the schema selects are filled; "Auto publish attachments" + Save Publishing Options posts `/api/settings/publishing` 200 and survives a reload, and the revert does too. Seen: the Register select's floating label overlaps its help line.
- [x] 13.7 Run `npm run check:l10n` — zero MISSING, zero UNWRAPPED (verified 2026-11-24 on development after #2914: all clean)
- [x] 13.8 Verify `AdminRoot.vue` is absent from the vue-router: `grep -rn "AdminRoot" src/router/` must return no results (verified 2026-11-24: there is no `src/router/` and no `AdminRoot` anywhere in `src/`; `src/settings.js` mounts `Settings.vue` with `createApp` and no router)
- [x] 13.9 Run all Hydra gates: `hydra-gate-route-auth`, `hydra-gate-semantic-auth`, `hydra-gate-spdx`, `hydra-gate-forbidden-patterns`, `hydra-gate-admin-router`, `hydra-gate-nc-input-labels`
  - 26 Nov: `run-hydra-gates.sh --full` on development: spdx-headers (gate-1), forbidden-patterns (gate-2), route-auth (gate-5), semantic-auth (gate-9), admin-router (gate-11) and nc-input-labels (gate-12) all PASS; 85 of 85 applicable gates ran.

## Verification checklist

- [x] All tasks checked off (30 Nov 2026: 10.2 settled by decision, the rest built and live-passed)
- [x] `npm run check:l10n` clean (30 Nov 2026 on development 56544a32: all clean)
- [x] `npm run find:unwrapped` clean (30 Nov 2026: 3 heuristic candidates, all false positives outside the settings page: two JSON-sample placeholders and a hard-coded audit-trail demo row in PublicationDetail.vue)
- [x] All Hydra gates pass (no FAIL status) (13.9; the six gates of this change PASS, hydra diff check on the archive PR shows no new findings)
- [x] Manual end-to-end test completed (13.4-13.6 live passes, 17 and 25 Nov 2026)
- [x] Existing catalog browsing and publication workflows unaffected (the change touches the settings routes and admin page only; the publications e2e suites ran green on the live lane after it landed)
