---
kind: code
depends_on: []
---

# Proposal: maintainability-back-to-4.82

## Summary

The maintainability floor (`.maintainability-floor.json`, hydra-gates `floor_check.py`, gate 122's estimator, profile five-star) was set on 12 Nov 2026 at 4.89 on 3f50f70d with estimator 391d6ca5. Today's estimator (606ef950) measures that same commit 4.82 and no longer rates `component_independence` or `component_entanglement` (null), so the push check `against-floor` could never pass again. `development` (41ea1dc7) measures 4.70: real decay since 12 Nov.

Decision 30 Nov 2026 07:41Z (coordinator, delegated by Ruben; FINISH-ORDER.md DECISIONS, "opencatalogi maintainability floor (b-opencatalogi 06:52:35Z)", option (c)): re-measure the floor on `development` now (4.70, nulls for the two component ratings), and this change raises the floor as its refactors land, back to at least 4.82. The re-measured floor and this change ship in the same PR.

## Where the 0.12 went

Both commits measured with estimator 606ef950, lizard 1.24.3, jscpd 4.0.5 (`floor_check.py measure`):

| Property | 3f50f70d (12 Nov) | 41ea1dc7 (30 Nov) | Change |
| --- | --- | --- | --- |
| overall (low end) | 4.82 | 4.70 | -0.12 |
| duplication | 4.02 | 4.29 | +0.27 |
| unit_size | 4.68 | 4.50 | -0.18 |
| unit_complexity | 4.87 | 4.58 | -0.29 |
| unit_interfacing | 4.86 | 4.45 | -0.41 |
| module_coupling | 5.46 | 5.44 | -0.02 |

Duplication got better; the loss is in the units: longer methods, more branches per method and more parameters per method.

## What changes

Refactors only, no behaviour change. Each PR takes the worst units of one property (gate 122's estimator in `report` mode names them), splits or reshapes them, keeps every test green, and raises the floor in the same PR with `floor_check.py raise .` (it writes only when the new measurement is higher).

1. Unit interfacing (4.45 -> 4.86): methods with many parameters take a value object or are split.
2. Unit complexity (4.58 -> 4.87): the branchiest methods (today first `WooService::updateAssessment`, `PublicationQueryService::applyReadRuleGuardToRows`, `WooService::createBatch`, `PublicationService::download`, `PublicationService::compareValues`, `DirectoryService::isSelfInstance`, `CatalogAccessListener::guard`, `PlooiDeliveryListener::followUp`, and in `src/` `datasetViews.js` `missingField` and `viewForm`) become guard clauses, lookup tables or small named helpers.
3. Unit size (4.50 -> 4.68): the longest non-migration methods (`PublicationService::download`, `CatalogiService::getCatalogBySlug`, `ListenerRegistrar::register`, `Application::register`, `PlooiDeliveryService::send`, ...) are split by step.

## Out of scope

- Migrations (`lib/Migration/`): a shipped migration is never rewritten.
- The two component ratings: the estimator no longer rates them; they stay null until it does.

## Done

`floor_check.py measure .` on `development` reads overall >= 4.82, and the committed floor says so.
