# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- **Governed agent writes** (hermiq-ai-tooling): four MCP write tools on `PublicationAgentTools`. `opencatalogi.createDraftPublication` creates a draft from its descriptive fields only. `opencatalogi.publishPublication` publishes only what a person approved. `opencatalogi.depublishPublication` and `opencatalogi.archivePublication` write nothing themselves: each creates an OpenRegister task for `opencatalogi-publishers`, and the publisher completing it withdraws or archives the publication. Every call is recorded on OpenRegister's audit trail. See `docs/features/agent-tools.md`.
- **Mail intake for publications** — with the Nextcloud Mail app, an email becomes a draft publication from the Mail sidebar (title from the subject, summary and a provenance description from the message). The template never sets the publication date, status, organization, themes or retention, so an emailed request is never public until an editor publishes it (change `leaf-integrations`).
- **Publication planning panel** — "Planning (does not publish)" on the publication page links calendar events to a publication; it never changes whether the publication is public.

### Changed

- **Agent tools come from the register** (opencatalogi-mcp-adoption, ADR-063). The hand-written MCP tool provider is removed. The publication, catalog and theme schemas declare `x-openregister-mcp` (`search` and `get` only), and two `#[McpTool]` methods on `PublicationService` add `opencatalogi.searchCatalogPublications` and `opencatalogi.listPublicationFiles`. Every tool is read-only; no schema declares a write verb. **Breaking tool ids:** `opencatalogi.getPublication` is now `opencatalogi.publication.get` (files: `opencatalogi.listPublicationFiles`), and `opencatalogi.searchCatalog` is now `opencatalogi.searchCatalogPublications`, which requires a `catalog` argument; an unscoped search uses `opencatalogi.publication.search`. See `docs/features/agent-tools.md`.
- **Woo requests are handled by dossiq** (woo-request-intake-hands-over-to-dossiq). With dossiq installed, nothing changes for the requester: a new request from the portal form or the API goes to dossiq, which gives it its reference and its term, and the requests stored in OpenCatalogi move to dossiq with their remaining time on upgrade; their old reference still finds them. OpenCatalogi stops its own term reminders for every moved request. The Woo section of the admin settings and the readiness report show how many requests are not moved yet and how many dossiq could not move. Once none is left, the stored requests are read-only: a change answers 410 naming dossiq. **Behaviour change:** without dossiq, OpenCatalogi no longer takes Woo requests; the request routes answer 404 and the portal form answers that the intake is unavailable. Install dossiq to keep taking them. Publishing decisions and documents works as before. See `docs/features/woo-request-handover.md`.
- **Separate publish right** (operations-publish-rights). Only members of the Nextcloud group `opencatalogi-publishers` and administrators may change a publication's `publicationDate` or `depublicationDate`. OpenRegister enforces this through a property-level update rule in the publication schema. The publish and withdraw endpoints answer 403 naming the group, `GET /api/publications/{id}/visibility` returns `canPublish`, and the Publish now, Withdraw and Publish again buttons only show to publishers. The group is created on install and upgrade, without members. **Behaviour change:** an editor outside the group can no longer publish or withdraw; until the group has a member, only administrators can. The Woo section of the admin settings shows the group and its member count. See `docs/features/publish-rights.md`.

### Removed

- **Breaking: OpenCatalogi's own Woo request routes** (woo-request-intake-hands-over-to-dossiq, REQ-WHD-006). The release after the hand-over removes `/api/woo/requests` and its routes (receive, show, extend, pause, resume, attach a batch, the terms report), with OpenCatalogi's own intake and statutory term; every route answers 404. Dossiq holds the requests: the portal form still forwards new ones to dossiq, and without dossiq it answers that the intake is unavailable. The stored `wooRequest` records stay, read-only. Removed only once `woo_requests_unmigrated` read 0. See `docs/features/woo-request-handover.md`.
- **Broadcast retry settings** (opencatalogi-delegate-broadcast-to-or-webhooks, FED-OR-001). The app config keys `broadcast_max_retries` and `broadcast_request_timeout` are no longer read, and OpenCatalogi no longer retries a directory broadcast itself. A broadcast is queued on OpenRegister's webhook delivery, which retries it under the retry policy of the `opencatalogi.federation.broadcast` webhook (3 attempts with exponential backoff, 30 s timeout by default); tune that policy in OpenRegister instead. Without OpenRegister's per-target delivery, or for a host on `local_federation_hosts`, OpenCatalogi delivers directly in one attempt. Remove the old keys with `occ config:app:delete opencatalogi broadcast_max_retries` and `occ config:app:delete opencatalogi broadcast_request_timeout`. See `docs/Administrator/directory.md`.
- **Breaking: pages and menus are Portaliq's now.** OpenCatalogi no longer seeds `page` or `menu` objects, no longer configures their tables, and serves no `/pages` or `/menus` screen. The `/api/pages` and `/api/menus` endpoints were already gone. Before you upgrade, move your content with `occ opencatalogi:cms:migrate-to-portaliq --portal=<portal-slug>` (a dry run), then again with `--apply`. Websites read the same content from Portaliq's `/api/content/pages` and `/api/content/menus` (cms-moves-to-portaliq, decision 138).

## [0.7.54] - 2026-07-16

### Added

- **Public full-text search endpoint** (`GET /apps/opencatalogi/api/search`) — anonymous-reachable, RBAC-filtered, returns publications **and** documents in a flat mixed envelope discriminated by `@self.schema`. Document rows carry an embedded `publication: { id, slug, title }` summary; documents with no linked publication are suppressed. Post-scoring `isObjectPublic()` visibility gate + transitive publication-visibility gate applied uniformly to all callers (WOO-506, spec `SCH-PFTS-001..007`, change archived at `openspec/changes/archive/2026-07-16-add-public-fulltext-search/`).
- Bundled `document` schema in `lib/Settings/publication_register.json` — schema-discoverable dedicated type for public-endpoint document rows.
- `SettingsService` now provisions `document_source` / `document_schema` / `document_register` app-config keys on fresh install so the search assembly resolves the document schema without manual setup (WOO-519).

### Fixed

- `PublicationQueryService::resolveDocumentPublicationSummary()` now addresses the linked publication via the nested `@self` metadata block instead of a bare `slug` schema-property filter. The bug silently dropped every document row from the mixed envelope; the endpoint returned only publications on a correctly-seeded env (WOO-530, PR #134).
- `MagicMapper::buildUnionSelectPart()` metadata-column CAST is now dialect-aware (`CAST(col AS CHAR)` on MariaDB, `col::text` on PostgreSQL). Previous PostgreSQL-only `::text` cast crashed the multi-schema search on MariaDB backends with `SQLSTATE[42000]` (WOO-520, openregister-side).

# Version: 0.0.1-featuredimoc279workflowforrele.1134.97c61c3


#### Other Changes

* [#1](https://github.com/ConductionNL/opencatalogi/pull/1): Fix Migrations for PSQL
* [#2](https://github.com/ConductionNL/opencatalogi/pull/2): finished metadata properties being null
* [#3](https://github.com/ConductionNL/opencatalogi/pull/3): Fix elastic string filter
* [#4](https://github.com/ConductionNL/opencatalogi/pull/4): Publicatie dialogs en documentatie
* [#5](https://github.com/ConductionNL/opencatalogi/pull/5): feature/DIMOC-236/Attachments-page-refactor
* [#6](https://github.com/ConductionNL/opencatalogi/pull/6): feature/DIMOC-216/drag-and-drop
* [#7](https://github.com/ConductionNL/opencatalogi/pull/7): Some fixes for broken stuff
* [#8](https://github.com/ConductionNL/opencatalogi/pull/8): dashboard statistics
* [#9](https://github.com/ConductionNL/opencatalogi/pull/9): Added publication download, for pdf or zip
* [#10](https://github.com/ConductionNL/opencatalogi/pull/10): Fix filters
* [#11](https://github.com/ConductionNL/opencatalogi/pull/11): feature/DIMOC-216/drag-and-drop
* [#12](https://github.com/ConductionNL/opencatalogi/pull/12): build hotfix
* [#13](https://github.com/ConductionNL/opencatalogi/pull/13): renamed listing to directory
* [#14](https://github.com/ConductionNL/opencatalogi/pull/14): Fix search because of joins
* [#15](https://github.com/ConductionNL/opencatalogi/pull/15): feature/DIMOC-260/download-buttons
* [#16](https://github.com/ConductionNL/opencatalogi/pull/16): added dropdown based on metadata properties
* [#17](https://github.com/ConductionNL/opencatalogi/pull/17): search on metadata
* [#18](https://github.com/ConductionNL/opencatalogi/pull/18): added catalogi filter to search
* [#23](https://github.com/ConductionNL/opencatalogi/pull/23): feature/sync-button
* [#24](https://github.com/ConductionNL/opencatalogi/pull/24): Metadata copy fixes
* [#25](https://github.com/ConductionNL/opencatalogi/pull/25): Fix statuscode field nullability
* [#26](https://github.com/ConductionNL/opencatalogi/pull/26): finished filtered metadata
* [#27](https://github.com/ConductionNL/opencatalogi/pull/27): feature/medata-external-source
* [#28](https://github.com/ConductionNL/opencatalogi/pull/28): feature/DIMOC-281/cleanup
* [#29](https://github.com/ConductionNL/opencatalogi/pull/29): Copy metadata from listing
* [#30](https://github.com/ConductionNL/opencatalogi/pull/30): fix migration
* [#31](https://github.com/ConductionNL/opencatalogi/pull/31): Cast id's

