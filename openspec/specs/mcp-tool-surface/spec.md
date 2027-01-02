# mcp-tool-surface Specification

## Purpose

OpenCatalogi's agent-facing tool surface. OpenRegister derives the read tools from a per-schema `x-openregister-mcp` declaration (ADR-063); two curated `#[McpTool]` service methods cover what derivation cannot (catalog-scoped search, the Nextcloud files of a publication). OpenCatalogi writes no MCP tool provider code. The governed write tools (REQ-007 to REQ-011) came with the `hermiq-ai-tooling` change.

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

### Requirement: Write actions are curated tools with allow-listed properties (REQ-007)
OpenCatalogi MUST expose exactly four write tools as `#[McpTool]` methods registered through `IMcpScannableServices::opencatalogi`: `createDraftPublication`, `publishPublication`, `depublishPublication` and `archivePublication`. Each tool MUST write only its allow-listed properties, checked server-side before any write. No write tool MAY exist for any other schema, and no tool MAY declare scope `delete`. Reach values use Hermiq's `ToolReachResolver` vocabulary.

#### Scenario: The catalogue carries exactly four write tools with honest metadata

- GIVEN the MCP tool catalogue for app id `opencatalogi`,
- WHEN every tool with a non-read scope is inspected,
- THEN exactly four are found: `createDraftPublication` (scope `create`, reach `instance`), `publishPublication` (scope `update`, reach `external`), `depublishPublication` (scope `update`, reach `external`) and `archivePublication` (scope `update`, reach `instance`),
- AND no write tool exists for `catalog`, `document`, `organization`, `theme` or any other schema, and none declares scope `delete`,
- AND the publish and depublish descriptions state that harvested, sitemapped and federated copies are not recalled by a withdrawal.

> @e2e exclude backend catalogue metadata — covered by PHPUnit against the attribute scanner output; no UI surface.

#### Scenario: A draft cannot arrive published

- GIVEN an agent calls `opencatalogi.createDraftPublication` with a `publicationDate` argument,
- WHEN the tool validates its arguments,
- THEN the call is rejected with a structured invalid-arguments error, as it is for `depublicationDate`, `status` or a retention property,
- AND no object is created; a call with only `title`, `summary`, `description`, `organization` and `themes` creates a draft with no `publicationDate`, invisible to the `public` group.

> @e2e exclude backend argument-validation path — covered by PHPUnit; the public-invisibility consequence is asserted in the REQ-009 e2e flow.

### Requirement: Every write runs the existing RBAC'd path as the granting user (REQ-008)
Each write tool MUST delegate to the same `PublicationService`/ObjectService write path the UI uses, with `_rbac: true` and the catalog-scope checks running unchanged, acting as the granting user of the agent's session. A write the UI path would refuse for that user MUST fail identically through the tool, with the same domain error. The tool layer owns argument validation, the property allow-list, staging, and attribution — never a bypass of an existing check.

#### Scenario: An agent cannot publish what its human may not

- GIVEN a user without write access to a publication,
- WHEN an agent granted by that user calls `opencatalogi.publishPublication` for it,
- THEN the phase-2 write is denied by OpenRegister RBAC exactly as the UI write would be,
- AND `publicationDate` is unchanged.

> @e2e exclude backend gate parity — covered by PHPUnit invoking the tool path and the service path against the same fixture user.

### Requirement: Publish, depublish, and archive execute only after a server-verified human approval (REQ-009)
The human approval is the publication lifecycle's own review (decision 25 Nov 2026, Ruben). `publishPublication` MUST publish only publications a person moved to `approved`, through the publish button's checks and lifecycle transition, as the granting user. `depublishPublication` and `archivePublication` MUST NOT write the publication; each stages a task for a publisher. The gate holds in OpenCatalogi's tool path, whatever the client. `createDraftPublication` is single-phase.

#### Scenario: The canonical batch-publish chat flow

- GIVEN twelve draft dataset descriptions an agent created, of which a reviewer approved eight in the screen,
- WHEN the agent calls `publishPublication` with all twelve,
- THEN the eight approved ones are published through the publish button's checks (publish right, update right on the item, embargo, documents) and become publicly readable, sitemapped and harvestable,
- AND the four others are answered `not_approved` and nothing is written for them.

@e2e exclude the eight-and-four outcome is covered by tests/Unit/Service/Publication/AgentPublishingTest.php::testAChatBatchOfTwelvePublishesTheEightApprovedAndRefusesTheFour (phpunit), and the publish-then-public path for one approved and one draft publication by tests/e2e/spec-coverage/hermiq-ai-tooling.spec.ts ('an agent drafts, publishes only what a person approved'); no test asserts the sitemap or harvest feed after the agent's publish

#### Scenario: An agent cannot approve its own proposal

- GIVEN a draft publication and review switched off on the instance,
- WHEN an agent calls `publishPublication` for it,
- THEN it is refused with `not_approved`, although the publish button would publish it for a person,
- AND no `publicationDate` is written.

> @e2e exclude backend state check, covered by PHPUnit (`AgentPublishingTest::testOnlyAnApprovedPublicationIsPublished`).

#### Scenario: A withdrawal by an agent waits for a publisher

- GIVEN a published publication,
- WHEN an agent calls `depublishPublication` for it,
- THEN an OpenRegister approval task on the publication is created for the `opencatalogi-publishers` group, carrying the agent's reason, and the publication stays public,
- AND it is withdrawn only when a publisher completes the task, in that publisher's session and with their rights; `archivePublication` works the same way and archives through the lifecycle's `archive` transition.

> @e2e exclude backend task staging, covered by PHPUnit.

### Requirement: Every agent write is attributed to the agent principal in the audit trail (REQ-010)
Every call of a curated write tool MUST leave one audit row `mcp.<tool>` naming the acting agent (OpenRegister's acting-agent context), the signed-in user the agent acts for, the tool id and the outcome: the created or published object, or the refusal code. The human approval MUST be answerable from the trail as well: the reviewer's lifecycle transition for a publish, the publisher's completed task for a withdrawal or archive. A write through the screen carries no agent.

#### Scenario: A published record is traceable to agent, approver, and grant

- GIVEN a draft an agent created, a reviewer approved, and the agent then published with `publishPublication`,
- WHEN its audit trail is read,
- THEN it holds the agent's `mcp.createDraftPublication` and `mcp.publishPublication` rows with the agent id, the user the agent acted for and the tool id,
- AND the reviewer's approval transition, so the publication reads as agent-proposed and human-approved, never as a purely human act.

> @e2e exclude backend audit assertion — covered by PHPUnit reading the audit trail after a tool-path publish.

### Requirement: Hermiq governance is honoured but never relied upon (REQ-011)
The tools MUST declare metadata such that Hermiq classifies all four as writes, default-denied per agent until granted, with publish and depublish as external reach. No OpenCatalogi check MAY assume the caller is Hermiq: the allow-lists (REQ-007), the RBAC path (REQ-008) and the approval gate (REQ-009) each hold against an arbitrary MCP client.

#### Scenario: An ungoverned MCP client gains no extra power

- GIVEN an MCP client that is not Hermiq and performs no grant or approval bookkeeping,
- WHEN it invokes `opencatalogi.publishPublication` for a draft and `opencatalogi.depublishPublication` for a published publication,
- THEN the publish is refused `not_approved` and the withdrawal only stages a publisher task; no property of either publication is written,
- AND both calls are auditable.

> @e2e exclude backend client-independence check — covered by PHPUnit driving the tool methods directly, bypassing Hermiq entirely.
