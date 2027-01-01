# Tasks: harvest-conflict-endpoint

## 1. Route

- [x] 1.1 Write this change with the two scenarios of REQ-HCP-005 as a delta on `harvest-conflict-policies`.
- [x] 1.2 Add `lib/Harvest/HarvestConflictList.php`: read every OpenCatalogi source's `status=conflict` sync records through OpenRegister (the container-resolved mapper, as `HarvestObligations` does), join each to its local publication and the catalogue slug, and build the row shape of `reviewRows()`. A source that throws is named in `failed`. Verify: `tests/Unit/Harvest/HarvestConflictListTest.php`.
- [x] 1.3 Add the route `GET /api/harvest/conflicts` and a controller method with its auth attribute next to the other `/api/harvest/*` routes in `appinfo/routes.php`. Verify: `tests/Unit/Harvest/HarvestConflictListTest.php::testListJoinsConflictsOfEverySourceWithTheirPublication` and `::testAFailingSourceIsNamedAndTheRestStillReturns`, and `tests/Unit/Controller/HarvestConflictControllerTest.php`.

## 2. Proof

- [x] 2.1 One Newman request for the route. Verify: `tests/integration/harvest-conflict-list.postman_collection.json`.
- [ ] 2.2 `composer check:strict` once before push (CI runs the same gates; the sig-floor gate is still open); the OpenAPI parity test stays green with the route documented.

## 3. Bulk resolve (opencatalogi#4215)

- [x] 3.1 `HarvestConflictResolver` and `OpenRegisterReader::resolveRecord`: resolve each key on its own through OpenRegister's resolver and name the keys that fail. Verify: `tests/Unit/Harvest/HarvestConflictResolverTest.php`.
- [x] 3.2 Route `POST /api/harvest/conflicts/resolve` and `HarvestConflictController::resolve`. Verify: `tests/Unit/Controller/HarvestConflictControllerTest.php`.
- [x] 3.3 Two Newman requests for the route (a malformed key is named; a merge is refused). Verify: `tests/integration/harvest-conflict-list.postman_collection.json`; not run from the sandbox, which has no reference stack.
