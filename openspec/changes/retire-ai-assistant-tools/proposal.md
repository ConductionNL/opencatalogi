# Proposal: retire-ai-assistant-tools

## Summary

Remove the `ai-assistant-tools` spec. It describes `OpenCatalogiToolProvider`, the two hand-written tools `opencatalogi.searchCatalog` and `opencatalogi.getPublication`, and their error envelope. The change `opencatalogi-mcp-adoption` (archived 2026-11-29) deleted that class, its tests and its container alias in favour of OpenRegister's declarative MCP surface (ADR-063). The spec has said "kept for history only" since then, and its four requirements name code that no longer exists, so none of its scenarios can have a passing test.

## What replaces it

The living spec `openspec/specs/mcp-tool-surface/spec.md` already describes what ships: the three curated schemas that declare `x-openregister-mcp`, the read-only rule, the catalogue-scoped search and file-list `#[McpTool]` methods on `PublicationService`, and the governed write tools of `PublicationAgentTools`. Its scenarios name `DerivedToolSurfaceTest`, `PublicationAgentToolsTest` and `McpToolSurfaceDeclarationTest`. The parity row `int-mcp` already points at it. Nothing is restored.

## Scope

- Remove the four requirements AIT-001 to AIT-004 and delete `openspec/specs/ai-assistant-tools/`.
- No code, register or test changes.
