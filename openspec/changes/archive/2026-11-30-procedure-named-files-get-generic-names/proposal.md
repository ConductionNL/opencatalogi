---
kind: code
depends_on: []
---

# Proposal: procedure-named-files-get-generic-names

## Summary

Code is generic and named by what it does (decision 182, hydra gate-119 procedure-code). Since the gate's baseline was set on 30 Oct 2026 (34 files), 25 files whose path or class names the Woo procedure landed on `development` and 7 left it, so `development` counts 52 and every PR inherited a red gate-119.

Decision 30 Nov 2026 07:41Z (coordinator, delegated by Ruben; FINISH-ORDER.md DECISIONS, "opencatalogi gate-119 procedure-code baseline", option (c)): one PR raises `.procedure-code-baseline.json` to 52 so `development` goes green today, plus this change, which renames the files to generic names and lowers the ratchet as files move. The raise and this change ship in the same PR.

## Why

A file named after a procedure hard-codes that procedure. The ratchet only holds when the baseline comes back down; this change is the way down. It renames, it does not change behaviour.

## What changes

Each group below moves files to a generic path or name, updates every reference, and lowers `.procedure-code-baseline.json` in the same PR to the count `check_procedure_code.py` then reports (the gate fails a PR that leaves the baseline above the count).

1. `lib/Service/Woo/` becomes `lib/Service/Disclosure/` (namespace `OCA\OpenCatalogi\Service\Disclosure`). Every file in it whose class name is already generic stops counting: `BatchPublicationWriter`, `CaseDocuments`, `DocumentRedactor`, `LocalCategoryAdmission`, `PipelineIncidentSettings`, `PipelineIncidents`, `RedactionNotVerifiableException`, `RedactionRun`, `RefusalGrounds`, `RefusalGroundsUnavailableException`, `StatutoryTerm` (moves with the folder; group 6 of `woo-request-intake-hands-over-to-dossiq` still removes it), `TermEngineUnavailableException`, `TermRefusedException`, `WithheldDocumentStore`, `WithheldDocuments`, `WithheldResolution`.
2. PHP classes added since the baseline get generic names: `WooIndexFieldMapper` -> `PublicationIndexFieldMapper`, `WooReadAttribution` -> `ReadAttribution`, `Command\WooReadinessCommand` -> `Command\IndexReadinessCommand`, `Controller\WooIncidentsController` -> `Controller\PipelineIncidentsController`, `Repair\SeedWooProcessingActivity` -> `Repair\SeedProcessingActivity`, `Service\Woo\DossiqWooForward` -> `Service\Disclosure\DossiqRequestForward`.
3. Frontend files added since the baseline get generic names: `src/dialogs/woo/WooAssessmentDialog(.spec).{vue,js}` -> `src/dialogs/assessment/AssessmentDialog`, `src/services/wooBatches(.spec).js` -> `src/services/publicationBatches`, `src/views/settings/WooIncidents.vue` and `wooIncidents.js` -> `PipelineIncidents.vue` and `pipelineIncidents.js`, `src/views/settings/WooIndexRegistration.spec.js` -> `IndexRegistration.spec.js`, `src/views/woo/WooRedaction(.spec)` and `WooBatchDetailQueue.spec.js` -> `src/views/disclosure/Redaction(.spec)` and `BatchDetailQueue.spec.js`.

## What does not change

- URLs, route paths, OCS and API paths, app config keys, schema and register slugs, manifest page ids and every user-visible string (l10n keys) stay as they are. Only PHP class names, namespaces, file paths, route names in `appinfo/routes.php` and JS module paths change.
- `WooRequestController`, `WooRequestIntake`, `WooRequestService`, `WooRequestStore` and `Repair\HandWooRequestsToDossiq` are left to `woo-request-intake-hands-over-to-dossiq` group 6, which removes them; renaming them first would only move the conflict.
- The files counted at the 30 Oct baseline whose class name itself carries Woo (`WooService`, `WooCategoryRegistry`, `WooController`, `WooReadinessService`, ...) are not in scope; they stay counted under the lowered baseline.

## Fail closed

A rename that misses a reference fails at boot (DI) or at import; each group's PR runs the full unit suite, the vitest/jest suites, `npm run build` and a container boot check, and changes no behaviour a test can see.

## Dependencies

None. Group 1 should land before group 2's `DossiqRequestForward` move.
