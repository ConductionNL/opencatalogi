# Tasks: harvest-conflict-endpoint

## 1. Route

- [x] 1.1 Write this change with the two scenarios of REQ-HCP-005 as a delta on `harvest-conflict-policies`.
- [x] 1.2 Add `lib/Harvest/HarvestConflictList.php`: read every OpenCatalogi source's `status=conflict` sync records through OpenRegister (the container-resolved mapper, as `HarvestObligations` does), join each to its local publication and the catalogue slug, and build the row shape of `reviewRows()`. A source that throws is named in `failed`. Verify: `tests/Unit/Harvest/HarvestConflictListTest.php`.
- [x] 1.3 Add the route `GET /api/harvest/conflicts` and a controller method with its auth attribute next to the other `/api/harvest/*` routes in `appinfo/routes.php`. Verify: `tests/Unit/Harvest/HarvestConflictListTest.php::testListJoinsConflictsOfEverySourceWithTheirPublication` and `::testAFailingSourceIsNamedAndTheRestStillReturns`, and `tests/Unit/Controller/HarvestConflictControllerTest.php`.

## 2. Proof

- [x] 2.1 One Newman request for the route. Verify: `tests/integration/harvest-conflict-list.postman_collection.json`.
- [ ] 2.2 `composer check:strict` once before push (CI runs the same gates; the sig-floor gate is still open); the OpenAPI parity test stays green with the route documented.
