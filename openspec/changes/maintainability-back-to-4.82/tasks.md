# Tasks: maintainability-back-to-4.82

Decision 30 Nov 2026 07:41Z (FINISH-ORDER.md DECISIONS, opencatalogi maintainability floor, option (c)). Refactors only. In every PR: list the units you touched with their before/after measure, keep the unit, vitest and jest suites green, and finish with `python3 hydra-gates/scripts/lib/floor_check.py raise .` (from a clone of ConductionNL/.github; pinned lizard 1.24.3 and jscpd 4.0.5) so the committed floor rises with the code. Never lower the floor; never touch `lib/Migration/`.

## 0. Floor

- [x] 0.1 Re-measure `.maintainability-floor.json` on `development` 41ea1dc7 with estimator 606ef950: overall 4.70, `component_independence` and `component_entanglement` null (decision 30 Nov 07:41Z option (c)). Verify: `floor_check.py against-floor .` PASS.

## 1. Unit interfacing (4.45 -> 4.86)

- [ ] 1.1 Take the 15 worst units for parameter count from gate 122's estimator report; give each a value object or split it, updating callers and tests. Verify: `floor_check.py measure .` reads `unit_interfacing` higher than before the PR; floor raised in the PR.
- [ ] 1.2 Repeat 1.1 until `unit_interfacing` >= 4.86.

## 2. Unit complexity (4.58 -> 4.87)

- [ ] 2.1 Reshape the branchiest PHP methods, first `WooService::updateAssessment`, `PublicationQueryService::applyReadRuleGuardToRows`, `WooService::createBatch`, `PublicationService::download`, `PublicationService::compareValues`, `DirectoryService::isSelfInstance`, `CatalogAccessListener::guard` and `PlooiDeliveryListener::followUp`, into guard clauses and small named helpers; add a unit test for every helper. Verify: each method's lizard CCN at or below 8; `unit_complexity` higher; floor raised.
- [ ] 2.2 The same for `src/services/datasetViews.js` `missingField` and `viewForm`, with vitest/jest cases for every branch. Verify: lizard CCN at or below 8; floor raised.
- [ ] 2.3 Repeat with the estimator's next worst units until `unit_complexity` >= 4.87.

## 3. Unit size (4.50 -> 4.68)

- [ ] 3.1 Split the longest non-migration methods by step, first `PublicationService::download`, `CatalogiService::getCatalogBySlug`, `ListenerRegistrar::register`, `Application::register` and `PlooiDeliveryService::send`. Verify: each below 40 lines of code; `unit_size` higher; floor raised.
- [ ] 3.2 Repeat until `unit_size` >= 4.68.

## 4. Done

- [ ] 4.1 `floor_check.py measure .` on `development` reads overall >= 4.82 and the committed floor carries it; archive this change.
- [ ] 4.2 Per PR: hydra `scripts/diff-check.sh` (no new findings); once before push `COMPOSER_PROCESS_TIMEOUT=0 composer check:strict` and `npm run lint`. One PR with `--base development`; merge development in, never rebase.
