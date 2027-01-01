---
status: done
---

# publication-attachment-defaults Specification

## Purpose
Define how the publication-attachment upload dialog seeds its "Automatically
publish" toggle from per-schema configuration (`configuration.defaultAutoShare`),
so publication types can opt into a default-on toggle without changing the
per-upload override behaviour. Implemented in `src/modals/generic/UploadFiles.vue`.

## Requirements
### Requirement: Schema MAY opt in via `configuration.defaultAutoShare`

The upload dialog MUST seed its "Automatically publish" toggle as on by
default when a Publication schema sets `configuration.defaultAutoShare: true`.
The key lives on the existing `OpenRegister.Schema.configuration` JSON column
(no migration), and absence MUST be treated as `false`.

#### Scenario: Schema opts in
- GIVEN a publication schema with `configuration.defaultAutoShare: true`
- WHEN a user opens the attachment-upload dialog on a publication of that schema
- THEN the "Automatically publish" toggle MUST be on by default
- AND the user MUST be able to flip the toggle off before submitting
- @e2e exclude covered by src/modals/generic/UploadFilesLogic.spec.js::UploadFiles applySchemaDefaults seeds the share toggle for <publication> (jest)

#### Scenario: Schema does not opt in
- GIVEN a publication schema with no `defaultAutoShare` key in `configuration`
- WHEN a user opens the attachment-upload dialog on a publication of that schema
- THEN the "Automatically publish" toggle MUST be off by default (current behaviour)
- @e2e exclude covered by src/modals/generic/UploadFilesLogic.spec.js::UploadFiles applySchemaDefaults seeds the share toggle for <publication> (jest)

#### Scenario: Schema explicitly opts out
- GIVEN a publication schema with `configuration.defaultAutoShare: false`
- WHEN a user opens the attachment-upload dialog on a publication of that schema
- THEN the "Automatically publish" toggle MUST be off by default
- AND the behaviour MUST be identical to the missing-key case
- @e2e exclude covered by src/modals/generic/UploadFilesLogic.spec.js::UploadFiles applySchemaDefaults seeds the share toggle for <publication> (jest)

### Requirement: Schema-driven default MUST NOT lock the toggle

The schema configuration MUST only seed the **initial** value of the toggle.
The user MUST always be able to flip it before submitting an upload; the seed
MUST NOT disable or lock the control.

#### Scenario: User overrides schema default before upload
- GIVEN the dialog opened with the toggle seeded `true` from schema config
- WHEN the user flips the toggle to off and submits the upload
- THEN the `share` field in the request MUST be `false`
- AND the backend MUST receive the user's explicit choice, not the schema default
- @e2e exclude covered by src/modals/generic/UploadFilesLogic.spec.js::UploadFiles addAttachments sends the share the user chose, not the schema default it was seeded with (jest)

### Requirement: Lookup MUST fail closed

Any failure path MUST result in the toggle being off — never on. This covers
network errors, 404s, malformed schema responses, missing `@self.schema`,
a missing `configuration` block, and non-boolean key values. The schema's
strict boolean `true` is the only signal that flips the seed.

#### Scenario: Schema API returns an error
- GIVEN the schema lookup fetch returns an HTTP error or times out
- WHEN the dialog opens
- THEN the toggle MUST be off
- AND the dialog MUST remain usable (the error MUST NOT block upload)
- @e2e exclude covered by src/modals/generic/UploadFilesLogic.spec.js::UploadFiles applySchemaDefaults seeds the share toggle for <publication> and keeps the share toggle off when the lookup fails (jest)

#### Scenario: Active publication has no schema reference
- GIVEN the active publication has no `@self.schema`
- WHEN the dialog opens
- THEN the toggle MUST be off
- AND no schema fetch SHOULD be attempted
- @e2e exclude covered by src/modals/generic/UploadFilesLogic.spec.js::UploadFiles applySchemaDefaults seeds the share toggle for <publication> (jest)

#### Scenario: Schema config has a non-boolean `defaultAutoShare`
- GIVEN the schema's `configuration.defaultAutoShare` is a non-`true` value (string, number, null, object)
- WHEN the dialog opens
- THEN the toggle MUST be off
- AND only the strict boolean `true` MUST trigger the on-by-default seed
- @e2e exclude covered by src/modals/generic/UploadFilesLogic.spec.js::UploadFiles applySchemaDefaults seeds the share toggle for <publication> (jest)

### Requirement: Library consumers MAY override the schema lookup

The `CnFilesTab` library component MUST accept a `defaultShare` prop
that overrides the schema lookup when non-null. This lets consumers
seed the toggle from their own source of truth (e.g. user
preferences, route parameters, A/B test) without performing the
schema fetch.

#### Scenario: Consumer passes an explicit defaultShare
<!-- @e2e exclude `CnFilesTab` is a component of @conduction/nextcloud-vue, so its test belongs in that repository, and no test there names the share toggle yet (story ConductionNL/nextcloud-vue#3707); this app has no test of its own for it -->
- GIVEN a consumer mounts `CnFilesTab` with `:default-share="true"` on a schema with `defaultAutoShare: false`
- WHEN the dialog renders
- THEN the toggle MUST be on (the prop wins)
- AND no schema fetch is required (the prop bypasses the lookup)

#### Scenario: Consumer hides the toggle entirely
<!-- @e2e exclude `CnFilesTab` is a component of @conduction/nextcloud-vue, so its test belongs in that repository, and no test there names the share toggle yet (story ConductionNL/nextcloud-vue#3707); this app has no test of its own for it -->
- GIVEN a consumer mounts `CnFilesTab` with `:show-share-toggle="false"`
- WHEN the dialog renders
- THEN the toggle MUST NOT be visible
- AND the upload request MUST NOT include a `share` form field (omission = "do not auto-share")

### Requirement: Existing deprecated `configuration.autoPublish` MUST remain untouched

This spec MUST NOT read, write, or migrate `configuration.autoPublish`
(deprecated per `OpenRegister.MetadataHydrationHandler::$deprecatedKeys`),
which has different semantics — "share all attachments when the parent object
is published". The two keys MUST coexist on the same `configuration` block
without interaction.

#### Scenario: Schema has both keys set
- GIVEN a schema with `autoPublish: true` and `defaultAutoShare: false`
- WHEN the upload dialog opens
- THEN the toggle MUST be off (driven only by `defaultAutoShare`)
- AND any object-publish behaviour driven by `autoPublish` MUST be unchanged
- @e2e exclude covered by src/modals/generic/UploadFilesLogic.spec.js::UploadFiles applySchemaDefaults seeds the share toggle for <publication> (jest)

