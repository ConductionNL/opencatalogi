# Tasks: opencatalogi-mcp-adoption

## Implementation Tasks

### Task 1: Declare the MCP dialect on the 5 curated schemas (must / MVP)
- **spec_ref**: `openspec/specs/mcp-tool-surface/spec.md#requirement-exactly-five-curated-schemas-declare-the-mcp-dialect-req-001`
- **files**: `lib/Settings/publication_register.json`
- **acceptance_criteria**:
  - GIVEN `publication`, `catalog`, `document`, `organization`, `theme` WHEN edited THEN each carries `configuration["x-openregister-mcp"]` (beside the existing `autoPublish` key) with `enabled: true` and a `tools` block holding only `search` and `get`, each with `scope: "read"` and `readOnlyHint: true`
  - GIVEN the same five schemas WHEN their `search.filters` are read THEN every entry is a real property of that schema (per REQ-003's list)
  - GIVEN the whole file WHEN grepped for `x-openregister-mcp` THEN exactly 5 occurrences are found, and no `create`/`update`/`delete` verb appears anywhere
  - GIVEN each edit WHEN `python3 -m json.tool lib/Settings/publication_register.json` runs THEN it exits 0, and no `authorization`, `autoPublish` or property key is altered or dropped
- [x] Implement
- [x] Test
  - Built 17 Nov in `lib/Settings/register.d/mcp-tool-surface.json` (the app's per-change fragment, ADR-037) on the three curated schemas that still exist: `publication`, `catalog`, `theme`. `document` was removed from the register, and organisations are OpenRegister's shared `nc-organisation`, so neither can declare the dialect. The publication filter `publicatiedatum` is now `publicationDate`. `tests/Unit/Settings/McpToolSurfaceDeclarationTest.php` merges the shipped register and runs OpenRegister's own `McpAnnotationValidator` over each block.

### Task 2: Add the two curated `#[McpTool]` methods to `PublicationService` (must / MVP)
- **spec_ref**: `openspec/specs/mcp-tool-surface/spec.md#requirement-catalog-scoped-search-survives-as-a-curated-service-tool-req-004`
- **files**: `lib/Service/PublicationService.php`
- **acceptance_criteria**:
  - GIVEN `searchCatalogPublications(string $catalog, string $query, int $limit = 20)` WHEN added THEN it carries `#[McpTool(scope: 'read', readOnlyHint: true, destructiveHint: false, idempotentHint: true)]`, requires `$catalog`, and delegates to the existing `searchPublications()` path so `_rbac: true` still filters every row
  - GIVEN `listPublicationFiles(string $id)` WHEN added THEN it carries the same read-only attribute and delegates to the existing `attachments()` path so `isObjectInCatalogScope()` and the RBAC read check both still run
  - GIVEN the two descriptions WHEN read THEN `listPublicationFiles` explicitly contrasts itself with the `document` schema tools, and `searchCatalogPublications` directs unscoped searches to `opencatalogi.publication.search`
  - GIVEN the touched file WHEN scoped PHPCS runs THEN it is clean and the SPDX docblock tags are intact
- [x] Implement
- [x] Test
  - Built 17 Nov; also declares `reach: 'user'` and `subject`/`action`. Argument checks and answer shapes live in `lib/Service/Publication/AgentToolAnswer.php`; tests in `tests/Unit/Service/PublicationAgentToolsTest.php`.

### Task 3: Add the scannable-services opt-in and delete the provider (must / MVP)
- **spec_ref**: `openspec/specs/mcp-tool-surface/spec.md#requirement-no-hand-written-mcp-tool-provider-remains-in-opencatalogi-req-006`
- **files**: `lib/Mcp/OpenCatalogiScannableServices.php` (new), `lib/Mcp/OpenCatalogiToolProvider.php` (delete), `tests/Unit/Mcp/OpenCatalogiToolProviderTest.php` (delete), `lib/AppInfo/Application.php`
- **acceptance_criteria**:
  - GIVEN `OpenCatalogiScannableServices` WHEN added THEN it implements `IMcpScannableServices`, returns `[PublicationService::class]`, and is registered under the alias `OCA\OpenRegister\Mcp\IMcpScannableServices::opencatalogi`
  - GIVEN `lib/AppInfo/Application.php` WHEN read THEN the `IMcpToolProvider::opencatalogi` alias and the `use OCA\OpenCatalogi\Mcp\OpenCatalogiToolProvider;` import are gone
  - GIVEN the repo WHEN `grep -rn "OpenCatalogiToolProvider" lib/ tests/` runs THEN it returns nothing
  - GIVEN the test suite WHEN run the CI way THEN there are zero new failures against a self-measured baseline (the deleted provider test is removed, not skipped)
- [x] Implement
- [x] Test
  - Built 17 Nov. The alias now lives in `lib/Mcp/McpRegistrar.php` (Application.php calls it). The provider's four golden/shape tests and their fixture went with it, and the test stub for `IMcpToolProvider` became one for `IMcpScannableServices`.

### Task 4: Verify the derived surface and record the migration (must / MVP)
- **spec_ref**: `openspec/specs/mcp-tool-surface/spec.md#requirement-the-mcp-surface-is-read-only-no-write-verb-is-declared-req-002`
- **files**: `CHANGELOG.md`
- **acceptance_criteria**:
  - GIVEN the register is re-imported WHEN `McpAnnotationValidator::validate()` runs THEN no `mcp-unknown-filter-property`, `mcp-unknown-verb`, `mcp-bad-scope`, `mcp-bad-hint` or `mcp-missing-enabled` error is returned
  - GIVEN the MCP catalogue for app id `opencatalogi` WHEN enumerated THEN it contains exactly 12 tools — `{publication,catalog,document,organization,theme}.{search,get}` plus `searchCatalogPublications` and `listPublicationFiles` — and `opencatalogi.searchCatalog` / `opencatalogi.getPublication` are ABSENT (no shadow)
  - GIVEN the same catalogue WHEN every tool is inspected THEN no tool can write `publicatiedatum` or `published`
  - GIVEN `CHANGELOG.md` WHEN read THEN it records the ADR-063 migration and the breaking tool-id changes
- [x] Implement
- [x] Test
  - Implement done 17 Nov (CHANGELOG). The validator half is covered by `McpToolSurfaceDeclarationTest`; with three schemas the catalogue holds 8 tools, not 12.
  - Test built 28 Nov: `tests/Unit/Mcp/DerivedToolSurfaceTest.php` derives the catalogue in process the way OpenRegister does, with no instance: the schema tools from the `x-openregister-mcp` blocks of the merged shipped register, the service tools by running OpenRegister's own `AttributeToolScanner` over `OpenCatalogiScannableServices`. It asserts the 8 read tools (search and get on `publication`, `catalog`, `theme`, plus `searchCatalogPublications` and `listPublicationFiles`), that `opencatalogi.searchCatalog` and `opencatalogi.getPublication` are absent and no id is served twice, and that no read tool takes `publicationDate` or `published`; the only non-read tools are the governed writes of `PublicationAgentTools` (hermiq-ai-tooling). Skipped with its reason when OpenRegister is not next to the app.

## Verification
- [x] All tasks checked off
- [x] `openspec validate opencatalogi-mcp-adoption --type change --strict` passes
  - 29 Nov 2026 (b-opencatalogi): `npx @fission-ai/openspec validate opencatalogi-mcp-adoption --type change --strict` answers "Change 'opencatalogi-mcp-adoption' is valid" after the delta spec was amended to the built surface: three curated schemas (`publication`, `catalog`, `theme`; `document` left the register and organisations are OpenRegister's shared entity), `publicationDate` for `publicatiedatum`, `PublicationAgentTools` beside `PublicationService` in the scannable services, the intro moved into the canonical spec's Purpose, each requirement under 500 characters.
- [x] Manual testing against acceptance criteria (catalog-scoped search returns rows; no write tool exists)
  - 29 Nov 2026 (b-opencatalogi, live: Nextcloud 34.0.6 + PostgreSQL 16 with APCu as the distributed cache (the MCP session lives there), OpenRegister main, opencatalogi development 130f2157, Zuiddrecht example set), over OpenRegister's `POST /apps/openregister/api/mcp` (initialize, then `tools/list` and `tools/call` with the `Mcp-Session-Id`): the catalogue lists 12 `opencatalogi.*` tools. The 8 read tools carry `readOnlyHint: true` and `scope: read`: `theme.search`, `theme.get`, `catalog.search`, `catalog.get`, `publication.search`, `publication.get`, `searchCatalogPublications`, `listPublicationFiles`; `opencatalogi.searchCatalog` and `opencatalogi.getPublication` are absent. `searchCatalogPublications` with `{catalog: "publications", query: "verlichting", limit: 3}` answers `success: true` with the publication "Inspectierapport openbare verlichting wijk Lindelaan 2026"; `publication.search` with `pageSize: 2` answers rows. No read tool takes `publicationDate` or `published`. The other 4 tools are the governed writes of `hermiq-ai-tooling` (`createDraftPublication`, `publishPublication`, `depublishPublication`, `archivePublication`, `readOnlyHint: false`), which that change adds behind its approval flow; "no write tool exists" holds for the surface this change declares, as `DerivedToolSurfaceTest` asserts.
- [x] Code review against spec requirements
  - 29 Nov 2026 (b-opencatalogi), against the amended spec: REQ-001/003 `lib/Settings/register.d/mcp-tool-surface.json` declares the dialect on exactly `publication`, `catalog`, `theme`, `search`/`get` only, every filter a real property; REQ-002 no schema declares a write verb, the only non-read tools are the four governed writes of `PublicationAgentTools` (`hermiq-ai-tooling`); REQ-004 `PublicationService::searchCatalogPublications()` requires the catalog (refusal `invalid_arguments` naming `opencatalogi.publication.search`) and runs `index()` -> `searchPublications()` with `_rbac: true`; REQ-005 `listPublicationFiles()` runs `attachments()` (catalog-scope gate + RBAC read) and its description says Nextcloud files, not document objects; REQ-006 no `IMcpToolProvider` in `lib/`, `OpenCatalogiScannableServices` registered by `McpRegistrar`.

## Tests (company-wide ADR-009)
- [x] PHPUnit unit tests for the two new `PublicationService` methods (`tests/Unit/`); zero new failures vs a self-measured baseline
- [x] All tests pass (CI-way, in the container)
  - 29 Nov 2026 (b-opencatalogi, development 2c001548, OpenRegister main abdb1d7d beside the app): `phpunit -c phpunit-unit.xml --no-coverage` Tests: 7733, Errors: 4, the 4 inherited `DirectoryServiceTest` errors development has; `tests/Unit/Mcp` + `McpToolSurfaceDeclarationTest` 26/26 with OpenRegister present (none skipped).
- Newman/Postman: N/A — no HTTP endpoint is added. The MCP surface is served by OpenRegister's `/api/mcp`.
- Browser tests (Playwright MCP): N/A — no UI change.

## Documentation (company-wide ADR-010)
- [x] `docs/` records the curated MCP schema set, the read-only posture, and why no write verb is declared (publish = a writable date field)
- Screenshots: N/A — no user-facing UI is added or changed.

## i18n (company-wide ADR-005)
- N/A — no new user-facing strings. Tool descriptions are agent-facing prose read by an LLM, not UI copy.
