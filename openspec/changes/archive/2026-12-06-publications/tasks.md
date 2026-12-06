# Tasks: publications

## Phase 1 — Deduplication check

- [x] 1. **Deduplication check**: search `openspec/specs/` and `lib/Service/` for any capability that overlaps with `findObjectLocation` (cross-schema UUID scan) and `extractFilterValues` (filter normalisation). Document findings in a comment on this task. If no overlap is found, record "no overlap found". If overlap is found, evaluate whether the helper should be extracted to `PublicationService` or another shared service rather than remaining a private controller method.
  - **Files to check**: `lib/Service/PublicationService.php`, `lib/Service/CatalogiService.php`, OpenRegister `lib/Service/ObjectService.php`
  - **Acceptance criteria**: findings documented; any extractable helper identified and tracked as a follow-up issue.
  - **Done**: no overlap found. Both helpers have moved since this change was written: `findObjectLocation` now lives on `PublicationQueryService` (public, behind `PublicationQueryServiceInterface`) and resolves through OpenRegister's `ObjectService` within the catalog's own register × schema pairs; the platform-wide UNION ALL scan was replaced on purpose (#733/#734). `extractFilterValues` no longer exists: the catalog scope comes from the catalog only (`CatalogScopeIds::forCatalog`) and caller scope parameters are stripped (`CallerScope::strip`). No follow-up extraction needed.

## Phase 2 — Route ordering verification

- [x] 2. **Verify wildcard route placement** (`appinfo/routes.php`): confirm that all `{catalogSlug}` routes (GET, OPTIONS) are declared after every specific named route (`/api/themes`, `/api/glossary`, etc.).
  - **Spec ref**: `specs/publications/spec.md` REQ-PUB-012
  - **Acceptance criteria**: a grep or automated test confirms no specific named route appears after the first `{catalogSlug}` route in `routes.php`. Route-ordering regression test added to the PHPUnit suite.
  - **Done**: `tests/Unit/AppInfo/PublicationsRouteOrderTest.php` pins the order for `/api/` and its `/api/v1/` aliases. It found the publications OPTIONS preflights declared before named OPTIONS routes (`/api/dcat`, `/api/feeds/{catalogSlug}`, …), so `/api/{catalogSlug}` answered their preflights; `appinfo/routes.php` now declares that block directly before the GET wildcard block.

## Phase 3 — CORS header verification

- [x] 3. **Verify CORS headers on all six endpoint variants**: make real HTTP requests (curl or PHPUnit HTTP test) to each of the six public endpoints and confirm `Access-Control-Allow-Origin` and friends are present on both GET and OPTIONS responses.
  - **Spec ref**: `specs/publications/spec.md` REQ-PUB-010
  - **Endpoints**: `/{slug}`, `/{slug}/{id}`, `/{slug}/{id}/attachments`, `/{slug}/{id}/download`, `/{slug}/{id}/uses`, `/{slug}/{id}/used`
  - **Acceptance criteria**: all 12 responses (6 × GET + 6 × OPTIONS) carry required CORS headers. Missing headers are fixed in `PublicationsController`.
  - **Left open**: needs live HTTP requests against a running instance.
  - 25 Nov: missing headers fixed. The 404 (unknown catalogue), 410 (tombstone), 500 and refusal answers of the six endpoints left `PublicationsController` without `Access-Control-Allow-Origin`, so a portal's browser read them as network errors; every return of `index`/`show`/`attachments`/`download`/`uses`/`used` now goes through `withCors()` (`tests/Unit/Controller/PublicationsCorsOnErrorsTest.php`, red on development, green here). The 12 live requests are written as `tests/e2e/publications-cors.spec.ts` (written, runs in nightly); the task stays open until that run is green.
  - 25 Nov, live: `tests/e2e/publications-cors.spec.ts` 1 passed / 0 failed on a sandbox reference stack (NC 34, nginx, php-fpm, MariaDB, Redis, OpenRegister main). curl with an `Origin` header on a public publication: all 12 responses (6 GET, 6 OPTIONS) answer 200 with `Access-Control-Allow-Origin: *`.

## Phase 4 — findObjectLocation coverage

- [x] 4. **Add unit test for `findObjectLocation` — object found**: mock `IDBConnection` to return a row from the UNION ALL query; assert the method returns `['register' => int, 'schema' => int]`.
  - **Spec ref**: REQ-PUB-002, REQ-PUB-014
  - **File**: `tests/Unit/Controller/PublicationsControllerTest.php`
  - **Done**: covered by `PublicationQueryServiceTest::testFindObjectLocationLocatesViaObjectService` and `testFindObjectLocationContinuesPastMissingPair` (the lookup now goes through `ObjectService`, not `IDBConnection`).

- [x] 5. **Add unit test for `findObjectLocation` — object not found**: mock `IDBConnection` to return zero rows; assert the method returns `null`.
  - **Spec ref**: REQ-PUB-014
  - **Acceptance criteria**: test passes; controller returns `404` when `findObjectLocation` returns null.
  - **Done**: covered by `PublicationQueryServiceTest::testFindObjectLocationReturnsNullWhenNotFound` / `testFindObjectLocationFailsClosedWithoutConstraint`, and `PublicationsControllerTest::testShowReturns404WhenPublicationNotFound` for the 404.

- [x] 6. ~~**Add unit test for `findObjectLocation` — table name parsing**: assert that tables named `oc_openregister_table_3_7` are correctly parsed as `register_id = 3`, `schema_id = 7`.~~ Struck 24 Nov 2026: obsolete, see "Left open" below.
  - **Spec ref**: REQ-PUB-014
  - **Left open**: obsolete: there is no table-name parsing any more; the raw-SQL scan over `oc_openregister_table_*` was replaced by the `ObjectService` lookup (#734).

## Phase 5 — extractFilterValues coverage

- [x] 7. ~~**Add unit tests for `extractFilterValues` covering all seven input formats**:~~ Struck 24 Nov 2026: obsolete, see "Left open" below.
  - Single numeric (`1` → `[1]`)
  - Simple array (`[1,2,3]` → `[1,2,3]`)
  - OR array (`{ "or": [1,2,3] }` → `[1,2,3]`)
  - OR string (`{ "or": "1,2,3" }` → `[1,2,3]`)
  - AND array (`{ "and": [1,2] }` → `[1,2]`)
  - AND string (`{ "and": "1,2" }` → `[1,2]`)
  - Comma-separated string (`"2,5,7"` → `[2,5,7]`)
  - **Spec ref**: REQ-PUB-013
  - **File**: `tests/Unit/Controller/PublicationsControllerTest.php`
  - **Acceptance criteria**: all seven formats produce correct integer arrays; existing `[or]` behaviour for tilburg-woo-ui confirmed.
  - **Left open**: obsolete: `extractFilterValues` was removed; the scope is the catalog's own (see task 1).

## Phase 6 — Multi-schema ordering restriction

- [x] 8. **Add test for universal-ordering restriction on multi-schema catalogs**: pass a non-universal `_order` parameter (e.g., `_order[naam]=asc`) to the list endpoint for a catalog with two schemas; assert the parameter is stripped and the request succeeds without a 500 or malformed query.
  - **Spec ref**: REQ-PUB-004
  - **Acceptance criteria**: non-universal order fields are absent from the `searchObjectsPaginated` call; universal fields (`uuid`, `created`, `updated`, `published`, `depublished`) are passed through unchanged.
  - **Done**: covered by `PublicationQueryServiceTest::testCatalogSearchQueryKeepsUniversalSelfOrderKeysAcrossRegisters` / `testCatalogSearchQueryDropsAnOrderWithNoUniversalFieldAcrossRegisters` and `PublicationsControllerTest::testIndexWithOrderStrippedForMultiRegister` / `testIndexWithEmptyOrderAfterStripping`.

## Phase 7 — 404 error response quality

- [x] 9. **Verify 404 responses contain `message` and no internal details**: for both the "unknown slug" and "unknown UUID" cases, assert the response body has a `message` key and does NOT include stack traces, SQL, or internal paths.
  - **Spec ref**: REQ-PUB-011
  - **Acceptance criteria**: existing PHPUnit assertions confirm `$response->getData()['message']` is set; `assertStringNotContainsString('SELECT', ...)` guard added.
  - **Done**: `PublicationsControllerTest::testUnknownCatalogSlugAnswersACleanNotFound`, `testUnknownUuidAnswersACleanNotFound` (storage error text stays out of the body) and `testAFailedReadKeepsTheExceptionOutOfTheBody`.

## Phase 8 — Seed data

- [x] 10. ~~**Add seed data to `lib/Settings/publication_register.json`**: add the 5 Dutch publication objects defined in `design.md` (Seed Data section) under `components.objects[]`. Each object must use the `@self` envelope with matching `register`, `schema`, and a unique `slug`.~~ Struck 24 Nov 2026: superseded, see "Left open" below.
  - **Spec ref**: ADR-001 seed data requirements
  - **Files**: `lib/Settings/publication_register.json`
  - **Acceptance criteria**:
    - `importFromApp()` imports all 5 objects without error on a clean install.
    - Re-import (idempotency) skips objects whose slug already exists.
    - After import, the admin UI shows 5 publications in the default catalog.
  - **Left open**: superseded by the canonical rule that the installed register carries no example publications (REQ-EPD-001, `PublicationStateServiceTest::testTheInstalledRegisterCarriesNoExamplePublications`); example publications live in the on-request demo data (`opencatalogi_mock_register.json`), which already carries five.

## Phase 9 — @spec traceability

- [x] 11. **Add `@spec` PHPDoc tags** to `PublicationsController` and `PublicationService` linking to this change:
  - File-level header docblock: `@spec openspec/changes/archive/2026-12-06-publications/tasks.md`
  - `list()` method: `@spec openspec/changes/archive/2026-12-06-publications/tasks.md#task-2` (REQ-PUB-001)
  - `show()` method: `@spec openspec/changes/archive/2026-12-06-publications/tasks.md#task-4` (REQ-PUB-002)
  - `findObjectLocation()`: `@spec openspec/changes/archive/2026-12-06-publications/tasks.md#task-4` (REQ-PUB-014)
  - `extractFilterValues()`: `@spec openspec/changes/archive/2026-12-06-publications/tasks.md#task-7` (REQ-PUB-013)
  - **Spec ref**: ADR-003 backend spec-traceability requirement
  - **Files**: `lib/Controller/PublicationsController.php`, `lib/Service/PublicationService.php`
  - **Done**: tags added to the `PublicationsController` header and class, `index()` (the list endpoint), `show()`, `PublicationQueryService::findObjectLocation()` and the `PublicationService` header. There is no `extractFilterValues()` to tag (task 7).

## Phase 10 — Spec sync

- [x] 12. **Sync delta spec to canonical spec**: after all tasks above are verified, run `/opsx:sync` to fold `openspec/changes/archive/2026-12-06-publications/specs/publications/spec.md` back into `openspec/specs/publications/spec.md` and confirm the canonical spec is up-to-date.
  - **Acceptance criteria**: `openspec/specs/publications/spec.md` reflects all REQ-PUB-001 through REQ-PUB-015 entries with their final implementation notes.
  - **Done** (6 Dec 2026): PUB-001 to PUB-015 were already in `openspec/specs/publications/spec.md`; the final implementation notes are folded in. PUB-013 now says the catalog alone sets the scope (`CatalogScopeIds::forCatalog`, `CallerScope::strip`; `extractFilterValues` is gone), PUB-014 says the location lookup runs through `ObjectService` within the catalog's own pairs (the UNION ALL scan was removed, #733/#734), PUB-010 adds the error answers with CORS, PUB-011 the clean 404 body, PUB-012 the OPTIONS and `/api/v1/` order, PUB-004 the stripped-order case; the outdated "Helper Methods" section is rewritten.

## Phase 11 — tilburg-woo-ui compatibility

- [x] 13. ~~**Test with tilburg-woo-ui**~~ Carried forward 6 Dec 2026 to `openspec/changes/publications-work-with-tilburg-woo-ui` (decision 2026-12-06T10:12:29Z: not a lane task, listed in BLOCKED-EXTERNAL.md; the rest of this change archives).: start a local OpenCatalogi dev environment, point tilburg-woo-ui at the local instance, and confirm:
  - Publication list loads with pagination and facets.
  - `?schemas[or]=…` filter syntax returns correct results.
  - Single publication detail page loads including attached files.
  - Relation traversal (`/uses`, `/used`) returns expected objects.
  - No CORS errors appear in the browser console.
  - **Acceptance criteria**: all five checks pass; any regression is filed as a follow-up bug.

  - **Left open**: needs a live instance and tilburg-woo-ui in a browser.