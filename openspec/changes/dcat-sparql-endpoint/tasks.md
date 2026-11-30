# Tasks: dcat-sparql-endpoint

Read `openspec/woo-build-rules.md` first. On hold per decision 28 Nov 2026 option (c) (FINISH-ORDER.md DECISIONS, opencatalogi#3301): start only when OpenRegister offers a query endpoint, or a permissively licenced engine qualifies (see the proposal). Do not write a SPARQL parser.

## 1. SPARQL endpoint

- [ ] 1.1 (moved from `dcat-catalogue-completion` 3.2) Delegate to OpenRegister's query endpoint, or add the qualifying SPARQL library (record its name, version and licence in the PR body; `composer audit` clean), with the graph cache invalidated on publication and catalogue events, and `GET`/`POST /api/sparql` with its CORS preflight (REQ-DSE-001). Verify: `tests/Unit/Controller/SparqlEndpointTest.php::testASelectQueryListsTheDatasetsOfATheme` (fails today), `::testAnUpdateIsRefused`, `::testServiceAndLoadAreRefused`, `::testTheRowCapIsSaid`; `tests/Unit/OpenApiParityTest.php` stays green with the route documented.
- [ ] 1.2 (moved from `dcat-catalogue-completion` 3.3) Live: run the scenario query against the dev instance and paste the answer in the PR body (REQ-DSE-001). Verify: the pasted answer. (live pass, decision 139)

## 2. Docs

- [ ] 2.1 Replace the "SPARQL" paragraph of `docs/features/dcat-linked-data-and-donl.md` with the endpoint's address, its limits and an example query. Verify: a grep for U+2014 on the changed doc.
- [ ] 2.2 Set parity row 8.8 to built in `openspec/parity/capabilities.json` once 1.1 is merged.

## 3. Verification

- [ ] 3.1 Once before push: `COMPOSER_PROCESS_TIMEOUT=0 composer check:strict`, then `npm run lint`, `format`, `check:l10n`, `check:manifest`. One PR with `--base development`; merge development in, never rebase.
