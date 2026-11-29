# mcp-tool-surface Specification

## Purpose

OpenCatalogi's agent-facing tool surface. OpenRegister derives the read tools from a per-schema `x-openregister-mcp` declaration (ADR-063); two curated `#[McpTool]` service methods cover what derivation cannot (catalog-scoped search, the Nextcloud files of a publication). OpenCatalogi writes no MCP tool provider code. The governed write tools are specified by the `hermiq-ai-tooling` change.

## Requirements

### Requirement: Exactly three curated schemas declare the MCP dialect (REQ-001)
OpenCatalogi MUST declare `x-openregister-mcp` with `enabled: true` on exactly three schemas of its register: `publication`, `catalog` and `theme`, at `components.schemas.<schema>.configuration["x-openregister-mcp"]`. No other schema of the register, and no schema of a `register.d/` fragment, MAY declare it. `document` left the register and organisations are OpenRegister's shared entity, so neither declares the dialect here.

#### Scenario: The derived catalogue contains only the curated schemas
<!-- @e2e exclude Static register shape; proven by McpToolSurfaceDeclarationTest::testOnlyTheCuratedSchemasDeclareTheDialect and DerivedToolSurfaceTest::testTheReadSurfaceHoldsEightTools. -->

- **GIVEN** the OpenCatalogi register is imported
- **WHEN** OpenRegister derives the tool catalogue for app id `opencatalogi`
- **THEN** it holds schema tools for exactly `publication`, `catalog` and `theme`
- **AND** no tool exists for `page`, `menu`, `glossary`, `listing`, `usageCounter` or any OOAPI schema

### Requirement: The derived MCP surface is read-only (REQ-002)
Every verb a schema declares MUST be `search` or `get`, with `scope: "read"` and `readOnlyHint: true`; no schema MAY declare `create`, `update` or `delete`. Rationale (binding): the publication's public read rule matches on `publicationDate`, so any write verb would be a publish verb. The only non-read tools OpenCatalogi serves are the governed writes of `PublicationAgentTools`, specified by `hermiq-ai-tooling`.

#### Scenario: No derived or curated read tool can publish a publication
<!-- @e2e exclude Static tool-surface shape; proven by McpToolSurfaceDeclarationTest::testTheSurfaceIsReadOnly, DerivedToolSurfaceTest::testNoReadToolCanSetThePublicationDate and ::testTheCatalogueCarriesExactlyFourGovernedWrites. -->

- **GIVEN** the derived catalogue for app id `opencatalogi`
- **WHEN** every schema tool and every curated read tool is inspected
- **THEN** each schema tool id ends in `.search` or `.get`
- **AND** no read tool takes `publicationDate` or `published`

### Requirement: Every declared search filter is a real property of its schema (REQ-003)
Every entry of a `search.filters` list MUST name a property in that schema's `properties`, so OpenRegister's `McpAnnotationValidator` accepts the register. The filters MUST be: `publication`: `title`, `organization`, `status`, `publicationDate`, `retentionCategory`; `catalog`: `title`, `organization`, `status`, `listed`, `slug`; `theme`: `title`, `sort`.

#### Scenario: The register imports without a dialect validation error
<!-- @e2e exclude Import validation; proven by McpToolSurfaceDeclarationTest::testEverySearchFilterIsARealProperty and ::testOpenRegistersValidatorAcceptsEveryBlock, which run OpenRegister's own validator. -->

- **GIVEN** the three curated schemas declare their `search.filters`
- **WHEN** OpenRegister's `McpAnnotationValidator::validate()` runs over each block
- **THEN** it returns no `mcp-unknown-filter-property`, `mcp-unknown-verb`, `mcp-bad-scope`, `mcp-bad-hint` or `mcp-missing-enabled` error

### Requirement: Catalog-scoped search survives as a curated service tool (REQ-004)
`PublicationService::searchCatalogPublications(string $catalog, string $query, int $limit = 20)` MUST carry `#[McpTool]` with `scope: 'read'`, `readOnlyHint: true`, `destructiveHint: false` and `idempotentHint: true`. The catalog MUST be required, so the tool never duplicates `opencatalogi.publication.search`, and the search MUST run through the catalog index path (`searchPublications()`, `_rbac: true`), so OpenRegister RBAC filters every row.

#### Scenario: An agent searches within one catalog
<!-- @e2e exclude Agent tool over MCP; proven by PublicationAgentToolsTest and live on 29 Nov 2026 over OpenRegister's /api/mcp (tasks.md, Verification). -->

- **GIVEN** a catalog that spans two registers
- **WHEN** the agent calls `opencatalogi.searchCatalogPublications` with that catalog and a query
- **THEN** results come from both registers in that catalog's scope
- **AND** every returned row passed OpenRegister's RBAC read check

#### Scenario: The tool cannot be called without a catalog
<!-- @e2e exclude Argument validation; proven by PublicationAgentToolsTest. -->

- **GIVEN** an agent calls `opencatalogi.searchCatalogPublications` with a query but no catalog
- **WHEN** the tool checks its arguments
- **THEN** the call is refused with a structured invalid-arguments answer
- **AND** the answer points the agent to `opencatalogi.publication.search` for an unscoped search

### Requirement: The publication file-attachment list survives as a curated service tool (REQ-005)
`PublicationService::listPublicationFiles(string $id)` MUST carry the same read-only `#[McpTool]` attribute and answer the Nextcloud file attachments of one publication through the existing `attachments()` path, so the catalog-scope gate and the RBAC read check on the publication run before any file is listed. Its description MUST say these are Nextcloud files, not structured document objects.

#### Scenario: File attachments are returned for a publication the caller may read
<!-- @e2e exclude Agent tool over MCP; proven by PublicationAgentToolsTest and DerivedToolSurfaceTest::testTheReadServiceDerivesTheTwoCuratedTools. -->

- **GIVEN** a publication in this instance's catalog scope with two shared files
- **WHEN** the agent calls `opencatalogi.listPublicationFiles` with its id
- **THEN** the two files are returned
- **AND** the catalog-scope gate and the RBAC read check on the publication both ran first

#### Scenario: An out-of-scope publication yields no files
<!-- @e2e exclude Scope gate; proven by the attachments() path tests. -->

- **GIVEN** a publication outside every catalog configured on this instance
- **WHEN** the agent calls `opencatalogi.listPublicationFiles` with its id
- **THEN** the answer is `not_found` and no file is listed

### Requirement: No hand-written MCP tool provider remains in OpenCatalogi (REQ-006)
OpenCatalogi MUST NOT ship an `IMcpToolProvider` implementation, because a hand-written tool shadows a derived one. It MUST register `OpenCatalogiScannableServices` (an `IMcpScannableServices`) under the alias `OCA\OpenRegister\Mcp\IMcpScannableServices::opencatalogi`, returning `PublicationService` and `PublicationAgentTools`, so their `#[McpTool]` methods are discovered.

#### Scenario: The derived tools are not shadowed
<!-- @e2e exclude Registration shape; proven by DerivedToolSurfaceTest::testNoRetiredIdShadowsTheDerivedTools. -->

- **GIVEN** the OpenCatalogi register declares the dialect
- **WHEN** the MCP tool catalogue for app id `opencatalogi` is enumerated
- **THEN** `opencatalogi.publication.search` and `opencatalogi.publication.get` are present
- **AND** `opencatalogi.searchCatalog` and `opencatalogi.getPublication` are absent

#### Scenario: The curated service tools are discovered
<!-- @e2e exclude Scanner discovery; proven by DerivedToolSurfaceTest::testTheReadServiceDerivesTheTwoCuratedTools, which runs OpenRegister's AttributeToolScanner. -->

- **GIVEN** `OpenCatalogiScannableServices` names `PublicationService`
- **WHEN** OpenRegister's `AttributeToolScanner` scans it
- **THEN** `opencatalogi.searchCatalogPublications` and `opencatalogi.listPublicationFiles` are registered
- **AND** each declares `scope: "read"` and `readOnlyHint: true`, so Hermiq classifies them as read tools
