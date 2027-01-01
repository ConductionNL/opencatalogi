# Tasks: harvest-conflict-endpoint

## 1. Route

- [x] 1.1 Write this change with the two scenarios of REQ-HCP-005 as a delta on `harvest-conflict-policies`.
- [ ] 1.2 Add `lib/Harvest/HarvestConflictList.php`: read every OpenCatalogi source's `status=conflict` sync records through OpenRegister (the container-resolved mapper, as `HarvestObligations` does), join each to its local publication and the catalogue slug, and build the row shape of `reviewRows()`. A source that throws is named in `failed`. Verify: `tests/Unit/Harvest/HarvestConflictListTest.php`.
- [ ] 1.3 Add the route `GET /api/harvest/conflicts` and a controller method with its auth attribute next to the other `/api/harvest/*` routes in `appinfo/routes.php`. Verify: `tests/Unit/Controller/HarvestConflictControllerTest.php::testOneListCoversEverySource` and `::testAFailingSourceIsNamedAndTheRestReturn`.

## 2. Proof

- [ ] 2.1 One Newman request for the route. Verify: the collection run.
- [ ] 2.2 `composer check:strict` once before push; the OpenAPI parity test stays green with the route documented.
