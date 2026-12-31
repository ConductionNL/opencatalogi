## REMOVED Requirements

### Requirement: The app offers two read-only assistant tools (AIT-001)

**Reason**: `OpenCatalogiToolProvider` and the tools `opencatalogi.searchCatalog` and `opencatalogi.getPublication` were deleted by `opencatalogi-mcp-adoption` (archived 2026-11-29). The tool surface is now derived by OpenRegister from the register declaration and two `#[McpTool]` methods.

**Migration**: `openspec/specs/mcp-tool-surface/spec.md`, requirements REQ-001, REQ-002 and REQ-004, covered by `DerivedToolSurfaceTest` and `PublicationAgentToolsTest`.

### Requirement: Search returns only publications the caller may read (AIT-002)

**Reason**: The search tool of the removed provider no longer exists. Catalogue-scoped search is `PublicationService::searchCatalogPublications`, and unscoped search is the derived `opencatalogi.publication.search`; both read through OpenRegister with RBAC on.

**Migration**: `openspec/specs/mcp-tool-surface/spec.md`, requirement REQ-004.

### Requirement: Looking up a publication honours the read check (AIT-003)

**Reason**: The lookup tool of the removed provider no longer exists. A publication is read through the derived `opencatalogi.publication.get`, and its files through `PublicationService::listPublicationFiles`.

**Migration**: `openspec/specs/mcp-tool-surface/spec.md`, requirements REQ-001 and REQ-005.

### Requirement: The provider never throws to the host (AIT-004)

**Reason**: There is no provider class left to hold this contract. Argument validation and the fixed error answers of the curated tools are specified with them.

**Migration**: `openspec/specs/mcp-tool-surface/spec.md`, requirements REQ-004 and REQ-008, covered by `PublicationAgentToolsTest` and `McpArgumentValidatorTest`.
