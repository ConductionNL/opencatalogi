# Tasks

## 1. Point at the shared organisation

- [x] 1.1 `publication.organization` and `catalog.organization` `$ref`
      `nc-organisation`.
- [x] 1.2 Remove the `organization` schema from the register descriptor.
- [x] 1.3 Remove the SECOND copy from the `ooapi-catalog-publication` fragment.
      Two descriptors shipped the same slug.
- [x] 1.4 Bump both `info.version` and the register's version, or the
      version-gated import never applies.

## 2. Configuration

- [x] 2.1 Drop `organization` from the object types resolved out of this app's
      own import result. The schema is not ours to resolve.
- [x] 2.2 Resolve `organization_source` / `_register` / `_schema` from
      OpenRegister's directory register instead.
- [x] 2.3 Fail soft when OpenRegister or the projection is absent: leave the
      keys unset rather than failing an import.

- [x] 2.4 Drop the stale seeds the schema left behind: `default-org` and the four
      `"organization": "default-org"` values in `publication_register.json`
      (0.7.0 -> 0.7.1), and the three `organization` demo seeds in
      `opencatalogi_mock_register.json` (1.0.0 -> 1.0.1). With stackiq installed
      the slug resolved to stackiq's schema and the seed failed NOT NULL on its
      required `type` (Rotterdam stack, register 23 x schema 109).

## 3. Frontend

- [x] 3.1 Nothing. `getCollection('organization')` resolves through the three
      config keys and nothing else, so repointing them moves the picker onto the
      shared organisation with no Vue change. Verified by reading the store's
      resolution, not assumed.

## 4. Retirement on an existing instance

Same two-command shape as `document`, and the second refuses if the first was
not run:

1. `occ openregister:organisations:adopt --register publication` — adopts the
   leaf rows into OpenRegister's Organisation, preserving each uuid so stored
   references keep resolving, and recording a merge where the same legal entity
   already exists.
2. `occ openregister:schemas:prune-retired --app opencatalogi --slug organization --apply`

- [x] 4.1 Run on the fleet. The descriptor change alone removes nothing: (live pass, decision 139)
      `ImportHandler` unions schema ids.
  - Laptop demo host, 7 Dec 2026 (localhost-1; Ruben's 7 Dec decision: the laptop counts as the demo host; NC 34.0.0 + PostgreSQL 16, OpenRegister main 9b45fde8, opencatalogi development 18491040, zuiddrecht example set): ran the sequence. `occ openregister:organisations:adopt --register publication` (dry run and --apply) answers that register publication carries no `organization` schema, and `occ openregister:schemas:prune-retired --app opencatalogi --slug organization --apply` then reports not-found=1 (already pruned or never imported), the proof the row is gone on this host.

## 6. Amendment 2026-10-05: rights follow the named unit (row 12.34)

Build only after `openregister/object-organisation-from-a-property` has merged on OpenRegister `development`; before that the annotation is dropped on import. Groups 1 to 4 above (and the items numbered 5.x inside group 4) keep their own state. Read `openspec/woo-build-rules.md` first; for OpenRegister doubles copy `environmentAwareDouble()` from `tests/Unit/Service/SitemapServiceTest.php`.

- [x] 6.1 Declare `x-openregister-organisation: {fromProperty: "organization"}` on `#publication` and bump the schema and register versions (REQ-SHO-102). Verify: `tests/Unit/Settings/PublicationOrganisationAnnotationTest.php::testTheFromPropertyAnnotationSurvivesTheImport` (fails today) and `::testANonMemberIsRefused`.
  - 5 Dec 2026 (lane opencatalogi): OpenRegister main carries REQ-OOP-001 (`OrganisationAnnotation`, `OrganisationFromProperty`, `openregister:organisation:reconcile`). The annotation is a fragment, `register.d/publication-organisation-from-a-property.json`; publication 0.0.26 -> 0.0.27 (the last fragment carries the bump), register 0.7.3 -> 0.7.4 and 0.5.1 -> 0.5.2. Both tests seen red first, then green. Live (NC 34.0.6 + PostgreSQL 16, OpenRegister main 3d8046ac): after `app:enable` the stored publication schema reads version 0.0.27 with `x-openregister-organisation` `{"fromProperty":"organization"}`.
- [x] 6.2 Limit the organisation picker on the publication form to the user's organisations (all for an administrator) (REQ-SHO-102). Verify: `tests/e2e/shared-organisation.spec.ts` "naming the unit is what scopes the rights", carrying `@e2e` REQ-SHO-102, with two seeded organisations and two users.
  - 26 Nov: `tests/e2e/shared-organisation.spec.ts` written from the scenario (two users, three organisations: the officer's draft naming the agency belongs to the agency, the municipality colleague does not see it, the officer's picker offers only the officer's organisations), carrying `@e2e` REQ-SHO-102. Not run: it fails until OpenRegister's `object-organisation-from-a-property` and task 6.1 are on the instance. The picker limit itself is not built, so the task stays open.
  - 30 Nov: picker built. `src/services/publicationOrganisations.js` reads the user's organisations from OpenRegister (`GET /api/organisations`), or every organisation page by page for an administrator (`/api/organisations/search`), and offers none when the read fails; `ViewObject.vue` turns `organization` into a single-choice select over them once read. Unit: `src/services/publicationOrganisations.spec.js`, `src/modals/object/relationFields.spec.js`. The e2e spec is written and runs in the nightly; its first two tests stay red until OpenRegister#10281 (`object-organisation-from-a-property`) is on the instance.
- [x] 6.3 Add the reconcile step to the upgrade notes in `docs/`, and run it on the dev instance as a dry run; paste the listed count in the PR body (REQ-SHO-102). Verify: the pasted dry-run output; a grep for U+2014 on the doc.
  - 5 Dec 2026 (lane opencatalogi): `docs/Administrator/organisaties.md` gains the section and the two commands; no U+2014. Dry run on the lane's instance (fresh install, no publications yet): `Disagreeing 0, changed 0 (dry run, nothing written; add --apply to write)`.
- [x] 6.4 Verification: `TMPDIR` a sibling directory outside the clone; PHPUnit by the `Tests:` line or `--no-coverage`; `run-hydra-gates.sh --base origin/development` counting the gates that ran; once before push `COMPOSER_PROCESS_TIMEOUT=0 composer check:strict` and `npm run lint`, `format`, `check:l10n`, `check:l10n-js`, `check:manifest`, `check:schema-l10n`; one PR with `--base development`, merge development in, never rebase, no `Co-Authored-By`.
  - 5 Dec 2026 (lane opencatalogi, run 2, development ef50fb1, `TMPDIR` outside the clone): `composer check:strict` lint, phpcs (0 errors), phpmd, psalm (no errors), phpstan (no errors) green; its `test:all` skips in a bare checkout, so PHPUnit ran from the app inside the Nextcloud tree: 7830 tests, OK (1 skipped). `npm run lint`, `format`, `check:l10n`, `check:l10n-js`, `check:manifest`, `check:schema-l10n` green. `vendor/bin/hydra-gates --base origin/development`: 85 of 85 applicable gates ran, 2 fail on lines this change does not touch (gate-102 manifest-l10n-coverage: 204 manifest strings without a key in the server `l10n/nl.json` since #3522 slimmed it; gate-123 sig-floor), both queued for the coordinator. Live (NC 34.0.6 + PostgreSQL 16.14, OpenRegister main, ci-seed.sh): `tests/e2e/shared-organisation.spec.ts` 3 passed after two spec fixes: OpenRegister scopes reads to the active organisation, so the stored draft is checked as the administrator and read by the officer once the agency is active; the create button reads "New Publication" and the organisation row is click-to-edit, so the spec opens the row before the select.

Done when merged on `development` with CI green. Row 12.34 becomes `production` only once store releases ship this and the OpenRegister change.
