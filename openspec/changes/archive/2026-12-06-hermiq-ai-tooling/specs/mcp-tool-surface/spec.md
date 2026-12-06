## ADDED Requirements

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

@e2e tests/e2e/spec-coverage/hermiq-ai-tooling.spec.ts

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
