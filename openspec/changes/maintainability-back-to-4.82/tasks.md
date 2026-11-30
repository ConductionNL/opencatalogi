# Tasks: maintainability-back-to-4.82

Decision 30 Nov 2026 07:41Z (FINISH-ORDER.md DECISIONS, opencatalogi maintainability floor, option (c)). Refactors only. In every PR: list the units you touched with their before/after measure, keep the unit, vitest and jest suites green, and finish with `python3 hydra-gates/scripts/lib/floor_check.py raise .` (from a clone of ConductionNL/.github; pinned lizard 1.24.3 and jscpd 4.0.5) so the committed floor rises with the code. Never lower the floor; never touch `lib/Migration/`.

## 0. Floor

- [x] 0.1 Re-measure `.maintainability-floor.json` on `development` 41ea1dc7 with estimator 606ef950: overall 4.70, `component_independence` and `component_entanglement` null (decision 30 Nov 07:41Z option (c)). Verify: `floor_check.py against-floor .` PASS.

## 1. Unit interfacing (4.45 -> 4.86)

- [ ] 1.1 Take the 15 worst units for parameter count from gate 122's estimator report; give each a value object or split it, updating callers and tests. Verify: `floor_check.py measure .` reads `unit_interfacing` higher than before the PR; floor raised in the PR.
- [ ] 1.2 Repeat 1.1 until `unit_interfacing` >= 4.86.

## 2. Unit complexity (4.58 -> 4.87)

- [x] 2.1 Reshape the branchiest PHP methods, first `WooService::updateAssessment`, `PublicationQueryService::applyReadRuleGuardToRows`, `WooService::createBatch`, `PublicationService::download`, `PublicationService::compareValues`, `DirectoryService::isSelfInstance`, `CatalogAccessListener::guard` and `PlooiDeliveryListener::followUp`, into guard clauses and small named helpers; add a unit test for every helper. Verify: each method's lizard CCN at or below 8; `unit_complexity` higher; floor raised.
  - In so far (helper, opencatalogi#3450): `PublicationService::compareValues` 11 -> 6 (+ `compareAsDates`), `DirectoryService::isSelfInstance` 11 -> 4 (+ `matchesAnAlias`), `CatalogAccessListener::guard` 11 -> 8 (+ `isCatalogSave`, `changeOf`, `actsAsAdministratorOrSystem`), `PlooiDeliveryListener::followUp` 11 -> 7 (+ `followUpOfADelivered`), `PublicationQueryService::applyReadRuleGuardToRows` 11 -> 7 (+ `rowsWithReadRules`, `pagedEnvelope`, `withPageLocalTotal`). The existing suites pin every helper (each mutated once and seen red), plus `PublicationQueryServiceTest::testRowGuardLowersAPageLocalTotalByEachHiddenRow` for the one rule nothing pinned. Left: `WooService::updateAssessment` (16) and `WooService::createBatch` (11), which wait for the namespace move in opencatalogi#3449, and `PublicationService::download` (11), which task 3.1 splits by step.
  - Finished (cloud/b-opencatalogi-maintainability-woo-plooi): `WooService::updateAssessment` 16 -> 3 (+ `assertValidAssessment` 4, `assertCitableGrounds` 5, `requireAssessmentStore` 4, `stampAssessment` 4), `WooService::createBatch` 11 -> 6 (+ `requireBatchStore` 5, `assertNoOpenBatch` 2); `PublicationService::download` is 5 since 3.1. `WooServiceTest` gains `testAnUnknownAssessmentIsRefused`, `testUpdateAssessmentNeedsTheRegisterAndSchema` and `testGroundsAreStoredOnceAsSettledCodes`; the existing cases pin the open-batch refusal, the batch store and the citable-grounds check. All eight methods now CCN <= 8.
- [x] 2.2 The same for `src/services/datasetViews.js` `missingField` and `viewForm`, with vitest/jest cases for every branch. Verify: lizard CCN at or below 8; floor raised.
  - opencatalogi#3450: `viewForm` 11 -> 2 (+ `oneOf`, `text`, `listOf`), `missingField` 16 -> 3 (+ a per-kind `Map` of `tableLacks`, `chartLacks`, `mapLacks`), every unit CCN <= 4; `src/services/datasetViews.spec.js` gains cases for every branch and is green on the old and new code. With 2.1's five methods the floor rose 4.70 -> 4.71 (unit_complexity 4.58 -> 4.60, unit_size 4.50 -> 4.51).
- [ ] 2.3 Repeat with the estimator's next worst units until `unit_complexity` >= 4.87.

## 3. Unit size (4.50 -> 4.68)

- [x] 3.1 Split the longest non-migration methods by step, first `PublicationService::download`, `CatalogiService::getCatalogBySlug`, `ListenerRegistrar::register`, `Application::register` and `PlooiDeliveryService::send`. Verify: each below 40 lines of code; `unit_size` higher; floor raised.
  - In so far (helper, branch cloud/b-opencatalogi-help-maintainability-back-to-4.82-unit-size), lizard NLOC before -> after: `PublicationService::download` 63 -> 27 (CCN 11 -> 5; + `buildDownloadZip` 31, `readAndRemoveZip` 9, `removeTemporaryFile` 6), `CatalogiService::getCatalogBySlug` 61 -> 30 (+ `queryCatalogBySlug` 25), `ListenerRegistrar::register` 77 -> 9 (+ `registerObjectSaveFollowUps` 29, `registerCatalogListeners` 20, `registerPublicationChecks` 23, `registerRegisterAndPageListeners` 8; listener order unchanged, `ComponentRegistrarsTest` pins it), `Application::register` 60 -> 15 (+ `registerAppHostObservability` 21, `registerAppHostPages` 30). `ApplicationRegisterInvariantTest` follows `register()` into the helpers; `PublicationServiceTest::testDownloadReturnsZipOnSuccess` now pins the temp ZIP's removal (mutated once, seen red). Floor 4.71 -> 4.72 (unit_size 4.51 -> 4.52, unit_complexity 4.60 -> 4.63, unit_interfacing 4.45 -> 4.46). Left: `PlooiDeliveryService::send`, which waits for the namespace move in opencatalogi#3449 (that PR touches the file).
  - Finished (cloud/b-opencatalogi-maintainability-woo-plooi): `PlooiDeliveryService::send` 56 -> 21 NLOC (CCN 8 -> 7; + `findPublication` 12, `attemptDelivery` 22, `storeFields` 13). `PlooiDeliveryServiceTest` gains `testWithoutOpenRegisterNothingIsDelivered` and `testTheStoredPublicationCarriesNoSelfMetadata`. All five methods now below 40 NLOC. With 2.1 the floor rose 4.72 -> 4.73 (unit_size 4.52 -> 4.53, unit_complexity 4.62 -> 4.64, unit_interfacing 4.45 -> 4.47).
- [ ] 3.2 Repeat until `unit_size` >= 4.68.

## 4. Done

- [ ] 4.1 `floor_check.py measure .` on `development` reads overall >= 4.82 and the committed floor carries it; archive this change.
- [ ] 4.2 Per PR: hydra `scripts/diff-check.sh` (no new findings); once before push `COMPOSER_PROCESS_TIMEOUT=0 composer check:strict` and `npm run lint`. One PR with `--base development`; merge development in, never rebase.
