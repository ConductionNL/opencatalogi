# Tasks: procedure-named-files-get-generic-names

Decision 30 Nov 2026 07:41Z (FINISH-ORDER.md DECISIONS, gate-119 procedure-code baseline, option (c)). Renames only: no URL, config key, schema slug or l10n key changes. After each group, run `python3 hydra-gates/scripts/lib/check_procedure_code.py . --list` (from a clone of ConductionNL/.github) and lower `.procedure-code-baseline.json` in the same PR to the count it reports.

## 0. Baseline

- [x] 0.1 Raise `.procedure-code-baseline.json` from 34 to 52, the count on `development` de367f23, so `development` and every PR go green on gate-119 (decision 30 Nov 07:41Z option (c)). Verify: `check_procedure_code.py .` reports `counted 52 file(s), baseline 52`.

## 1. lib/Service/Woo becomes lib/Service/Disclosure

- [x] 1.1 `git mv lib/Service/Woo lib/Service/Disclosure`, change the namespace to `OCA\OpenCatalogi\Service\Disclosure` in every file, and update every `use`, DI registration in `lib/AppInfo/Application.php`, `@covers`/`@uses` and test path under `tests/Unit/Service/Woo/`. Verify: the full unit suite's failing set equals `development`'s; `grep -rn 'Service\\Woo\\' lib tests` is empty; gate-119 counts 16 fewer files (52 -> 36, measured by moving the folder in a scratch copy), baseline lowered to match.
  - Done: 22 classes and 30 test files moved, namespace `OCA\OpenCatalogi\Service\Disclosure` (tests `...\Tests\Unit\Service\Disclosure`), every `use`, string class name and `require_once` of the shared test support updated; live specs, open changes and `openspec/parity/capabilities.json` cite the new paths (archived changes keep theirs). Unit suite 7765 tests, no failures. gate-119 counts 36; baseline lowered to 36.

## 2. PHP classes get generic names

- [ ] 2.1 Rename `WooIndexFieldMapper` -> `PublicationIndexFieldMapper`, `WooReadAttribution` -> `ReadAttribution`, `DossiqWooForward` -> `DossiqRequestForward`, with their tests and every reference. Verify: unit suite as in 1.1; baseline lowered.
- [ ] 2.2 Rename `Command\WooReadinessCommand` -> `Command\IndexReadinessCommand` and `Repair\SeedWooProcessingActivity` -> `Repair\SeedProcessingActivity`, updating `appinfo/info.xml`; the occ command name and the repair step's effect stay the same. Verify: `occ list` on a booted instance shows the same command name; unit suite as in 1.1; baseline lowered.
- [ ] 2.3 Rename `Controller\WooIncidentsController` -> `Controller\PipelineIncidentsController` and its route names in `appinfo/routes.php`; the URLs stay. Verify: `tests/Unit/OpenApiParityTest.php` green with unchanged paths; the route-reachability gate; baseline lowered.

## 3. Frontend files get generic names

- [ ] 3.1 Move `src/dialogs/woo/WooAssessmentDialog(.spec)` to `src/dialogs/assessment/AssessmentDialog(.spec)`, `src/services/wooBatches(.spec).js` to `src/services/publicationBatches(.spec).js`, `src/views/settings/WooIncidents.vue` and `wooIncidents.js` to `PipelineIncidents.vue` and `pipelineIncidents.js`, `src/views/settings/WooIndexRegistration.spec.js` to `IndexRegistration.spec.js`, and `src/views/woo/WooRedaction(.spec)` and `WooBatchDetailQueue.spec.js` to `src/views/disclosure/Redaction(.spec)` and `BatchDetailQueue.spec.js`; update `src/registry.js`, `Settings.vue` and every import. Manifest page ids and component registry keys the manifest names stay. Verify: `npm run lint`, the vitest and jest suites and `npm run build` green; `check:manifest` green; baseline lowered.

## 4. Verification

- [ ] 4.1 Per group PR: `TMPDIR` a sibling directory outside the clone; hydra `scripts/diff-check.sh` (no new findings); once before push `COMPOSER_PROCESS_TIMEOUT=0 composer check:strict` and `npm run lint`, `check:l10n`, `check:l10n-js`, `check:manifest`. One PR with `--base development`; merge development in, never rebase.
