# Tasks: hermiq-ai-tooling

> Depends on `opencatalogi-mcp-adoption` being merged first (continues its REQ numbering; reuses its `OpenCatalogiScannableServices` registration).

## Implementation Tasks

### Task 1: Four `#[McpTool]` write methods with property allow-lists (must / MVP)
- **spec_ref**: `openspec/specs/mcp-tool-surface/spec.md#requirement-write-actions-are-curated-tools-with-allow-listed-properties-req-007`
- **files**: `lib/Mcp/PublicationAgentTools.php` (new), `lib/Mcp/McpArgumentValidator.php` (new, decidesk pattern), `lib/Mcp/OpenCatalogiScannableServices.php` (add the new service to the returned list)
- **acceptance_criteria**:
  - GIVEN the tool catalogue WHEN enumerated THEN it contains exactly 16 opencatalogi tools (12 from the parent change + the 4 writes), all curated ids 2-segment
  - GIVEN each write tool WHEN its metadata is read THEN scope/reach match REQ-007 (`publishPublication`/`depublishPublication` = reach `external`) and both external-reach descriptions state distribution irreversibility
  - GIVEN `createDraftPublication` WHEN called with `publicationDate`, `depublicationDate`, `status`, or a retention property THEN it rejects with a structured invalid-arguments error and creates nothing
  - GIVEN the new PHP WHEN `composer check:strict` runs THEN it is clean
- [x] Implement
- [x] Test
  - 28 Nov 2026 (b-opencatalogi): all four write tools exist (`createDraftPublication` below, the other three with
    Task 3). `tests/Unit/Mcp/DerivedToolSurfaceTest.php::testTheCatalogueCarriesExactlyFourGovernedWrites` runs
    OpenRegister's own `AttributeToolScanner` over `OpenCatalogiScannableServices` and the merged shipped register:
    the catalogue holds 12 tools (the parent change ships 8, not 12, see its Task 4), every curated id is two
    segments, exactly the four writes are non-read with the scope and reach REQ-007 names, none declares `delete`,
    and the publish and depublish descriptions say the distribution cannot be recalled. The forbidden draft fields
    are refused in `PublicationAgentToolsTest::testADraftCannotArrivePublished`.
  - 25 Nov 2026: `createDraftPublication` built in `lib/Mcp/PublicationAgentTools.php` with its allow-list in
    `lib/Mcp/McpArgumentValidator.php` and registered in `OpenCatalogiScannableServices`; tests in
    `tests/Unit/Mcp/PublicationAgentToolsTest.php`. The tool takes one `publication` object, because
    OpenRegister drops undeclared arguments before the call: a forbidden field can only be refused when the
    tool can see it. The three publish-side tools wait for the approval decision under Task 3.

### Task 2: Delegation through the RBAC'd service path (must / MVP) — BLOCKS Task 3
- **spec_ref**: `openspec/specs/mcp-tool-surface/spec.md#requirement-every-write-runs-the-existing-rbacd-path-as-the-granting-user-req-008`
- **files**: `lib/Mcp/PublicationAgentTools.php`, `tests/Unit/Mcp/`
- **acceptance_criteria**:
  - GIVEN any write tool WHEN its implementation is reviewed THEN every object write goes through the existing `PublicationService`/ObjectService path with `_rbac: true` as the granting user; no direct un-RBAC'd write exists
  - GIVEN a fixture user without write access to a publication WHEN the tool path and the UI path both attempt the write THEN both fail with the same domain error (gate-parity test)
  - GIVEN the phase-2 publish write WHEN executed THEN it writes `publicationDate` and no other property (assert the object diff key set)
- [x] Implement
- [x] Test
  - 28 Nov 2026 (b-opencatalogi): `AgentPublishing::refusal()` now refuses in the publish button's order
    (`PublicationStateController::guardPublish()`): not readable `not_found`, no update right `forbidden`, then
    no publish right `not_a_publisher`, per item. Before, a non-publisher was refused as a whole call before the
    item was read, so a user lacking both rights got `not_a_publisher` from the agent and `forbidden` from the
    screen. The whole-call error is left for an unconfigured register only. Gate parity:
    `tests/Unit/Controller/PublicationStateControllerTest.php::testTheAgentAndThePublishButtonRefuseTheSameUserAlike`
    runs the agent path and the publish button over the same object double, rights and `PublishTransition` for
    four fixture users (unreadable, publisher without update right, neither right, editor outside the publishers
    group): the same domain error each, no transition and no save; when both may publish, both run the same
    `publish` transition whose data is `publicationDate` with `depublicationDate` cleared, and neither saves the
    publication itself. Per-item refusal: `AgentPublishingTest::testACallerWhoMayNotPublishIsRefusedPerItem`.
    The clearing of `depublicationDate` is the publish button's own write, kept so the two paths stay identical.
  - 25 Nov 2026: the draft write goes through OpenRegister's `saveObject` with `_rbac: true, _multitenancy: true`
    as the session user, and a refused save answers a fixed `not_saved` error (tested). The publish-side writes
    follow with Task 3.

### Task 3: Two-phase batch approval, server-enforced (must / MVP)
- **spec_ref**: `openspec/specs/mcp-tool-surface/spec.md#requirement-publish-depublish-and-archive-execute-only-after-a-server-verified-human-approval-req-009`
- **files**: `lib/Mcp/PublicationAgentTools.php`, `lib/Service/` (staged-batch handling), `tests/Unit/Mcp/`
- **acceptance_criteria**:
  - GIVEN phase 1 of publish/depublish/archive WHEN it completes THEN a staged batch exists with the full item list, and no property was written
  - GIVEN phase 2 WHEN invoked without a token, with an expired token, with a token minted for the acting agent, or with a token bound to a different batch THEN it is refused and nothing is written
  - GIVEN phase 2 WHEN invoked with a valid human-approver token bound to the batch THEN each item's allow-listed property is written via Task 2's path
  - GIVEN `createDraftPublication` WHEN invoked THEN it is single-phase (no token concept)
- [x] Implement
- [x] Test
  - 25 Nov 2026 (decision 25 Nov 13:50, Ruben): the approval is the publication lifecycle's own review, not a
    token; REQ-009 is amended to say so. Built: `publishPublication` (`lib/Mcp/PublicationAgentTools.php` over
    `lib/Service/Publication/AgentPublishing.php`) publishes only `approved` publications, through the publish
    button's checks and `PublishTransition` as the session user, each refusal named (`not_approved`, `forbidden`,
    `embargo_holds`, `no_documents`, `not_found`, `not_published`); an embargo is judged with nobody allowed to lift
    it, so an agent never releases one early. Tests:
    `tests/Unit/Service/Publication/AgentPublishingTest.php`, `tests/Unit/Mcp/PublicationAgentToolsTest.php`.
    25 Nov 2026 (b-opencatalogi, the staging half): `depublishPublication` and `archivePublication`
    (`lib/Mcp/PublicationAgentTools.php` over `lib/Service/Publication/AgentWithdrawal.php`) write nothing about
    the publication. Each item is read with RBAC as the session user and refused by name when it cannot take the
    action (`not_found`, `forbidden`, `not_public` for a withdrawal, `already_archived`, `not_staged`); every other
    one gets an OpenRegister task through `TaskManagerInterface::create()` as that user (`OpenRegisterTasks`):
    kind `approval`, on the publication (`objectUuid`), offered to `opencatalogi-publishers`, the reason as its
    description, and `metadata` {action, publication, reason, requestedBy, tool}. A reason is required (at most
    2000 characters). Tests: `tests/Unit/Service/Publication/AgentWithdrawalTest.php` (including OpenRegister's own
    `TaskBuilder` accepting the payload as an `available` task for the group), `tests/Unit/Mcp/PublicationAgentToolsTest.php`.
    25 Nov 2026 (b-opencatalogi, the completion half): the withdraw button's path moved out of
    `PublicationStateController` into `lib/Service/Publication/PublicationTakeDown.php` (the controller delegates
    and answers exactly as before; its tests and the withdraw golden recording are unchanged). `AgentTaskCompletionListener`
    on OpenRegister's `TaskTerminalEvent`, after commit, reads a task this app staged (`AgentTaskCompleted`: appId,
    kind `approval`, state `completed`, outcome empty/`done`/`approved`) and `AgentTaskCompletion` takes its action
    only in the session of the person who completed it, with that person's publish and update rights and RBAC:
    withdraw through `PublicationTakeDown` (reason from the task, the completer as `depublishedBy`), archive through
    the lifecycle's `archive` transition (`PublishTransition::archive()`). Every outcome is logged with the task and
    the publication. Tests: `AgentTaskCompletionTest` (5), `PublicationTakeDownTest` (3),
    `AgentTaskCompletionListenerTest` (3, on OpenRegister's real `Task` and `TaskTerminalEvent`).
    Live 25 Nov 2026 (sandbox Nextcloud 34.0.6 + PostgreSQL 16, OpenRegister main): `depublishPublication` staged
    task "Withdraw publication \"Legacy A\"" (available, opencatalogi-publishers, the publication stayed public);
    admin (a publisher) claimed and completed it through `/api/flow-tasks/{uuid}/complete`; the publication was
    withdrawn (visibility `withdrawn`, out of the public list, tombstone on the public route) and the depublication
    record holds the agent's reason with `depublishedBy` admin. `archivePublication` then completed the same way left
    Legacy B `archived`. A completion on a row the required-to-publish rule refuses ends `not-saved`, exactly as the
    withdraw button does on that row. Not built: Task 4's agent attribution on the audit trail.

### Task 4: Agent-principal attribution (must / MVP)
- **spec_ref**: `openspec/specs/mcp-tool-surface/spec.md#requirement-every-agent-write-is-attributed-to-the-agent-principal-in-the-audit-trail-req-010`
- **files**: `lib/Mcp/PublicationAgentTools.php`, `tests/Unit/Mcp/`
- **acceptance_criteria**:
  - GIVEN any tool-path write WHEN the object's audit trail is read THEN it carries agent identity, granting user, tool id, batch reference, and (for gated writes) approval token id
  - GIVEN an expired unapproved batch WHEN the trail is read THEN the proposal is visible as proposed-but-not-approved
  - GIVEN the same write performed through the UI WHEN audited THEN it carries no agent fields (control)
- [x] Implement
- [x] Test
  - 25 Nov 2026 (b-opencatalogi, partly): every call of the four tools is recorded through OpenRegister's
    `ToolInvocationRecorderInterface` (`PublicationAgentTools::recorded()`), refusals included: a hash-chained audit
    row `mcp.<tool>` with the signed-in user (the granting user), `toolId` `opencatalogi.<tool>`, a digest of the
    arguments and a summary of the answer, pointing at the created draft for `createDraftPublication`. The approval
    reference of a gated write is the staged task (its uuid is in the tool's answer and on the task's own trail), since
    the 13:50 decision replaced tokens with the lifecycle and the task. A write through the screen goes nowhere near the
    recorder (the control). Live 25 Nov on NC 34 + PG16: rows `mcp.createDraftPublication | admin |
    opencatalogi.createDraftPublication | <draft uuid>` and `mcp.publishPublication | admin | ...` read back from
    `oc_openregister_audit_trails`. Test: `PublicationAgentToolsTest::testEveryToolCallIsRecorded`.
    Left, needs a dependency: the acting agent's identity. OpenRegister's tool-invocation row has no agent field and
    the MCP call reaches the app without an agent principal; Hermiq (or OpenRegister's MCP layer) has to pass one, and
    OpenRegister's recorder has to store it. Until then the row names the person the agent acts for, not the agent.
  - 6 Dec 2026 (live-7): the dependency landed: OpenRegister's acting-agent frame (openregister#13523, `ActingAgentContextInterface`) stamps `resultSummary.agentId` on every audit row written inside it, and Hermiq's `FacadeToolInvoker` opens it with the run's agent around each governed call (hermiq#2238). opencatalogi needs no code: its tool path runs inside that call, the screen path never does (the control). Live 6 Dec 2026 (live-7, NC 34.0.6 + PostgreSQL 16, OpenRegister main 48f7973d, hermiq development f0202251, opencatalogi development 3d22a619): FacadeToolInvoker with agent a7e1c0de-0000-4000-8000-00000000live called opencatalogi.createDraftPublication as admin; read back from oc_openregister_audit_trails: the object's create row and both mcp.createDraftPublication rows carry resultSummary.agentId = that agent, user admin, tool_id opencatalogi.createDraftPublication, id = the draft uuid. Control, the same call without an agent: no agentId on any of its rows. The approval reference of a gated write stays the staged task (13:50 decision), a draft proposal stays visible as its own `create` row.

### Task 5: Hermiq classification check + chat-scenario e2e + docs (must / MVP)
- **spec_ref**: `openspec/specs/mcp-tool-surface/spec.md#requirement-hermiq-governance-is-honoured-but-never-relied-upon-req-011`
- **files**: `tests/e2e/spec-coverage/hermiq-ai-tooling.spec.ts` (new), `docs/`, `CHANGELOG.md`
- **acceptance_criteria**:
  - GIVEN Hermiq enumerates the opencatalogi tools WHEN the four writes are classified THEN all are default-denied writes and publish/depublish show reach `external` (verified once against a live Hermiq, recorded in the change)
  - GIVEN the e2e suite WHEN it runs THEN the batch-publish flow passes: drafts staged → approval → publicly readable + present in sitemap; and a rejected batch publishes nothing
  - GIVEN `docs/` WHEN read THEN it records the tool table (scope × reach × gate), the batch-approval model, the irreversibility warning, and the refusal of write tools on other schemas
  - GIVEN `CHANGELOG.md` WHEN read THEN it records the governed write surface
- [x] Implement
- [x] Test
  - 25 Nov 2026 (b-opencatalogi, partly): `tests/e2e/spec-coverage/hermiq-ai-tooling.spec.ts` calls the tools the
    way an agent does, JSON-RPC on OpenRegister's `/api/mcp` after `initialize`: the four write tools are served; a
    draft from `createDraftPublication` is refused `not_approved` and stays a draft; a publication a person approved
    (with a document) is published by `publishPublication`; `depublishPublication` stages a task for
    `opencatalogi-publishers`, the publication stays public until a publisher claims and completes it, then it is
    withdrawn; `archivePublication` on a draft is refused `not_published`. Live 25 Nov on NC 34 + PostgreSQL 16 with
    OpenRegister main and Redis (MCP sessions need a distributed cache): 4 passed. `docs/features/agent-tools.md`
    records the tool table (scope, reach, human step), the approval model, the irreversibility of external reach, the
    absence of write tools on other schemas and the audit; `CHANGELOG.md` records the governed write surface.
    Left: the classification check against a live Hermiq (not installed in this sandbox).
  - 29 Nov 2026 (b-opencatalogi, live: Nextcloud 34.0.6 + PostgreSQL 16 with APCu, OpenRegister main, Hermiq development 0.2.42-unstable, opencatalogi development 130f2157): the classification check against a live Hermiq. Hermiq's `GET /apps/hermiq/api/agents/tools` enumerates all 12 `opencatalogi_*` tools; the four writes come with `right` `create` (`createDraftPublication`) and `special` (`publishPublication`, `depublishPublication`, `archivePublication`), the eight reads with `read`. Over OpenRegister's MCP descriptors, Hermiq's `ToolClassificationService::isSideEffecting()` and the `ToolGrantResolver` it delegates to answer, for the four writes: `isWriteOrDestructive` true, `requiresGrant` true (default-denied: an agent gets them only by an explicit grant), side-effecting true; reach `external` for `publishPublication` and `depublishPublication`, `instance` for `createDraftPublication` and `archivePublication`. The eight reads: false on all three, reach `user` or none. Ticked with the e2e spec and docs above.

## Verification
- [x] All tasks checked off
  - 6 Dec 2026 (b-opencatalogi): Tasks 1 to 5 and every verification and test line are ticked; nothing in this change is left open.
- [x] `openspec validate hermiq-ai-tooling --type change --strict` passes
  - 6 Dec 2026 (b-opencatalogi): "Change 'hermiq-ai-tooling' is valid" after the delta was shortened (requirement text under 500 characters, details moved into scenarios) and the preamble dropped (the main spec's Purpose already names this change).
- [x] Manual testing against acceptance criteria (denied grant, rejected batch, approved batch, token replay)
  - 6 Dec 2026 (live-7, live: Nextcloud 34.0.6 + PostgreSQL 16, OpenRegister main with #13542, opencatalogi development fa52d6ad; tools invoked through OpenRegister's ToolRegistryFacade inside an acting-agent frame, as admin): three drafts created by the agent, a reviewer's approval (lifecycle submit + approve) and a document on two of them. Approved batch: `publishPublication` with all three published the two approved ones (status published, publicationDate set). Rejected batch: the third answered `not_approved`, stayed draft, no publicationDate. Token replay: the design has no tokens (lifecycle approval, decision 25 Nov 2026); replaying `publishPublication` on an already-published one answered `not_approved` and wrote nothing. Denied grant: OpenRegister's ToolGrantResolver gives an agent with no grants none of the write tools and an agent granted only `createDraftPublication` only that one. `depublishPublication` staged a publisher task and the publication stayed published. Each call left one `mcp.<tool>` audit row naming the agent.
- [x] Code review against spec requirements
  - 6 Dec 2026 (b-opencatalogi): `lib/Mcp/PublicationAgentTools.php`, `McpArgumentValidator`, `AgentPublishing`, `AgentWithdrawal` and `AgentTaskCompletion` read against REQ-007 to REQ-011. Code matches REQ-007 (four tools, scope and reach as stated, irreversibility in the publish and depublish descriptions, draft allow-list), REQ-008 (`_rbac`/`_multitenancy` on, the publish button's path) and REQ-009 (only `approved` is published; withdraw and archive stage a publisher task). REQ-010 and REQ-011 still described the approval-token design the 25 Nov decision replaced; their text and scenarios now state what is built (one `mcp.<tool>` row with the acting agent, the user and the outcome; the human approval on the lifecycle or task trail; an ungoverned client gets `not_approved` or a staged task). design.md Decisions 3 and 5 carry a superseded / as-built note.

## Tests (company-wide ADR-009)
- [x] PHPUnit: metadata, allow-lists, gate parity, two-phase state machine, token binding, attribution (Tasks 1–4); zero new failures vs a self-measured baseline
  - 6 Dec 2026 (live-7, opencatalogi development 3d22a619 inside NC 34.0.6, PHP 8.3): full `vendor/bin/phpunit` 7915 tests, 0 failures, 0 errors (1 skipped, 3 deprecations); the change's own suites (`PublicationAgentToolsTest`, `AgentPublishingTest`, `PublicationStateControllerTest`, `DerivedToolSurfaceTest`) 118 passed. Agent attribution itself is tested where it lives: OpenRegister `ActingAgentContextTest` + `AuditTrailToolInvocationInsertTest` (openregister#13523) and hermiq `FacadeToolInvokerActingAgentTest` (hermiq#2238).
- [x] Browser tests (Playwright MCP): `tests/e2e/spec-coverage/hermiq-ai-tooling.spec.ts` (Task 5)
  - 29 Nov 2026 (b-opencatalogi, live: Nextcloud 34.0.6 + PostgreSQL 16 with APCu, OpenRegister main, opencatalogi development 130f2157, Hermiq installed): `npx playwright test tests/e2e/spec-coverage/hermiq-ai-tooling.spec.ts`: 4 passed (13.1s).
- [x] All tests pass (CI-way, in the container)
  - 6 Dec 2026 (b-opencatalogi): development cb4192ea inside Nextcloud 34 with OpenRegister main (2.2.0-dev.72) installed next to it, PHP 8.3: `vendor/bin/phpunit -c phpunit.xml --testsuite "Unit Tests"` 7915 tests, 0 failures, 0 errors (3 skipped, 3 deprecations). Run without Nextcloud and OpenRegister beside it, `PublicationStateControllerTest` fails 2 freeze tests because no OpenRegister freeze service exists there; that is the sandbox, not the code.
- Newman/Postman: N/A — no HTTP endpoint is added; the MCP surface is served by OpenRegister's `/api/mcp`.

## Documentation (company-wide ADR-010)
- [x] `docs/` records the governed write surface and the approval model (Task 5)
  - `docs/features/agent-tools.md`: the tool table (scope, reach, human step), publishing only what was approved, withdraw and archive through a publisher task, the irreversibility of reach `external`, no write tool on other schemas, the audit.
- Screenshots: N/A for OpenCatalogi UI — the approval flow lives in Hermiq; published results use existing UI.

## i18n (company-wide ADR-005)
- N/A — tool descriptions and staged-batch fields are agent-facing/backend prose, not UI copy. Approval-flow copy is Hermiq's.
