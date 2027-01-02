---
or_dep: zoeken-filteren
audit_ref: .claude/audit-2026-05-03/02-spec-rewrite.md
---

**Status**: done
**Scope**: opencatalogi
**OpenSpec changes**:

- [add-public-fulltext-search](../../changes/archive/2026-07-16-add-public-fulltext-search/) — done _(archived 2026-07-16)_
- [scanned-attachments-become-searchable](../../changes/archive/2026-11-29-scanned-attachments-become-searchable/) — done _(archived 2026-11-29; REQ-SOCR-001 to REQ-SOCR-004)_
- [search](../../changes/archive/2026-11-24-search/) — done _(archived 2026-11-24; its requirements are the SCH-001 to SCH-015 rows of the Change history below)_

# Search

> **NEEDS-REWRITE notice:** This spec was rewritten as part of
> `opencatalogi-adopt-or-abstractions` (Phase 7). The bespoke query
> parsing, faceting, ranking, and filter-generation logic described in
> the previous version of this spec is replaced by a citation of OR's
> `zoeken-filteren` capability. opencatalogi's search surface is now a
> thin orchestrator on top of `zoeken-filteren`. See the REMOVED section.
>
> Upstream dependency: OR `zoeken-filteren` capability.

## Purpose

opencatalogi's search capability aggregates publications from local
catalogs and federated remote OpenCatalogi instances into a single
search interface. After Phase 7, the query parsing, faceting, and
ranking are owned by OR's `zoeken-filteren` capability; opencatalogi
is responsible only for:

1. Fanning out parallel `zoeken-filteren` calls across all configured
   catalog contexts (local + federated).
2. Merging the ranked result sets in a documented, stable order.
3. Merging facet buckets across sources by `_id`.

opencatalogi MUST NOT re-implement query string parsing, bracket-notation
parsing, facet generation, score computation, or pagination arithmetic.
Those are owned upstream by OR `zoeken-filteren`.

## Requirements

### Requirement: single-catalog search delegates to OR `zoeken-filteren` (SCH-OR-001)

When a user issues a search query within a single catalog, opencatalogi MUST delegate the full query — including `_search`, `_order`, `_limit`,
`_page`, `_offset`, `_filters`, and any `_facetable` / `_aggregate` flags
— to OR's `zoeken-filteren` API unmodified. opencatalogi MUST NOT alter
the query, re-parse bracket notation, or inject custom filter parameters.

> @e2e exclude Backend query-passthrough contract (full query delegated to OR `zoeken-filteren` unmodified; no local filter transformation or score adjustment) — a server-side delegation with no UI surface; verified by PHPUnit/Newman asserting the constructed call and unchanged response. The search UI itself is already real-UI covered under search::run-a-publication-search.

#### Scenario: single-catalog search passes through

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **WHEN** a user issues a search query within a single catalog,
- **THEN** opencatalogi constructs a single `zoeken-filteren` call for
  that catalog context,
- **AND** returns the OR response to the caller unchanged,
- **AND** does NOT apply local filter transformation or score adjustment.

### Requirement: federated search is a thin orchestrator (SCH-OR-002)

When a user issues a federated search across N catalogs or remote directories, opencatalogi MUST act as a thin orchestrator that:

1. Makes N parallel `zoeken-filteren` calls (one per catalog context
   / remote endpoint) using async HTTP.
2. Merges the result arrays in a stable, documented order (descending
   `_score`; ties broken by source order declared in the active listings).
3. Merges facet buckets by `_id`; counts are summed across sources.
4. Returns a single paginated response whose `total` is the sum of all
   source totals.

opencatalogi MUST NOT alter individual ranking scores, re-rank within
a source's result set, or apply cross-source deduplication beyond
merging on `_id` equality.

> @e2e exclude Backend federation-orchestration contract (N parallel `zoeken-filteren` calls; stable descending-_score merge; facet buckets summed by _id; total = sum of source totals; no re-ranking) — server-side merge math with no UI surface; verified by PHPUnit/Newman over the orchestrator with seeded multi-source responses. The federated search UI is already real-UI covered under search::run-a-publication-search and ::toggle-a-facet-from-the-ui.

#### Scenario: cross-catalog search merges OR results

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **WHEN** a user issues a federated search across N catalogs,
- **THEN** opencatalogi makes N parallel `zoeken-filteren` calls,
- **AND** merges the results in stable descending `_score` order,
- **AND** does NOT alter individual ranking scores.

#### Scenario: facet merging

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** catalog A returns `{theme: [{_id: "milieu", count: 5}]}`
  and catalog B returns `{theme: [{_id: "milieu", count: 3}, {_id: "energie", count: 2}]}`,
- **WHEN** the federated results are merged,
- **THEN** the response contains `{theme: [{_id: "milieu", count: 8}, {_id: "energie", count: 2}]}`.

### Requirement: internal search endpoint delegates to `zoeken-filteren` (SCH-OR-003)

The `SearchController::index` (`GET /apps/opencatalogi/api/search`) MUST delegate to OR's `zoeken-filteren`. Two facets of the prior wording are superseded by this change and are hereby MODIFIED:

1. **Auth posture:** the endpoint is no longer authenticated-only — anonymous callers reach it (per `SCH-PFTS-001`). The controller carries `#[PublicPage]` + `#[NoCSRFRequired]`. `SCH-PFTS-004`'s post-scoring `isObjectPublic()` filter provides the anonymous visibility guarantee that the old authenticated-only posture used to provide implicitly.
2. **Delegation scope:** the controller MUST delegate to `zoeken-filteren` across **both** the `publication` **and** `document` schemas, not the `publications` context alone (per `SCH-PFTS-002` / `SCH-PFTS-006`). It MUST NOT call a bespoke `buildSearchQuery()` or `searchObjectsPaginated()` method in opencatalogi itself.

Everything else about SCH-OR-003 (the "no bespoke query layer" prohibition, the passthrough contract) is preserved.

#### Scenario: internal endpoint delegates (updated for public + multi-schema)

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** any request (authenticated or anonymous) to `GET /apps/opencatalogi/api/search`,
- **WHEN** `SearchController::index` runs,
- **THEN** it calls `zoeken-filteren` across both the `publication` and `document` schemas with the caller's query parameters,
- **AND** returns the merged + visibility-filtered response.

### Requirement: search frontend store calls the federation endpoint (SCH-OR-004)

The frontend search store MUST query publications via the federation
endpoint `GET /api/federation/publications`, building query parameters
from the current search term, pagination, active filters, ordering, and
the federation flags `_facetable=true`, `_aggregate=true`. The federation
endpoint in turn calls `zoeken-filteren` per catalog context. The frontend
store MUST NOT call OR's `zoeken-filteren` endpoint directly.

> @e2e exclude Frontend network-target contract (search store queries `/api/federation/publications` with the term/pagination/filters/order + `_facetable`/`_aggregate` flags, never calling `zoeken-filteren` directly) — the assertion is the request target/params, not a distinct browsable surface; verified by vitest mocking the federation endpoint and asserting the URL + params. The search UI is already real-UI covered under search::run-a-publication-search.

#### Scenario: frontend search runs through the federation endpoint

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** a search term and optional filters,
- **WHEN** the search store runs a search,
- **THEN** it sends the request to `/api/federation/publications`,
- **AND** does NOT call `zoeken-filteren` directly from the frontend.

### Requirement: facet discovery and active-facet query building (SCH-OR-005)

The search frontend MUST provide facet discovery (`discoverFacetableFields()`)
and active-facet encoding (`buildFacetQuery()`). These translate the user's
enabled facets into the `_facetable` / `_aggregate` parameters on the
`zoeken-filteren` call — they do NOT compute facet buckets locally.

#### Scenario: discover facetable fields

- **GIVEN** the search view loads,
- **WHEN** `discoverFacetableFields()` runs,
- **THEN** the facetable-fields map is populated from the OR response's
  `facetable` metadata.

#### Scenario: opening the search view reads the first page once

- **GIVEN** the search view opens (`loadInitialResults()`),
- **WHEN** the first page is requested with `_facetable=true`,
- **THEN** the facetable-fields map is populated from that page's `facetable`
  metadata, the same block a `_limit=0` discovery answers,
- **AND** no separate `_limit=0` discovery request is sent on open (ADR-124:
  one request fewer on every search view open); `discoverFacetableFields()`
  stays for an explicit refresh.

> @e2e exclude A request-count contract; vitest (searchStoreTsState, search.federation.spec) asserts one request and the filled map, the perf spec times the page.

### Requirement: search UI components (SCH-OR-006)

opencatalogi MUST provide a `SearchSideBar` (facet filter controls),
a `SearchResults` component (result list), and a `FacetComponent`
(individual facet toggle). These components render the OR `zoeken-filteren`
response; they do NOT contain local filter computation.

#### Scenario: search UI renders OR results without local computation

- **GIVEN** a `zoeken-filteren` response is returned to the search view,
- **WHEN** `SearchSideBar`, `SearchResults`, and `FacetComponent` render,
- **THEN** they MUST display the OR-provided results and facets,
- **AND** they MUST NOT compute filters, facet buckets, or scores locally.

@e2e exclude render-only contract with no behaviour of its own to drive in a browser; proven by the Jest specs src/components/SearchResults.spec.js (renders the search collection's results in the order OpenRegister returned them, fails when the list sorts them) and src/components/FacetComponent.spec.js (the facet picker reads the facets from the search store)

### Requirement: Public full-text search endpoint absorbs the admin-only search (SCH-PFTS-001)

The existing internal endpoint `GET /apps/opencatalogi/api/search` (currently served by `SearchController::index` and admin-only — returns 401 for anonymous callers) MUST become the canonical public full-text search endpoint. The route MUST be reachable without authentication (annotated `#[PublicPage]` + `#[NoCSRFRequired]`), and MUST NOT require a session user. A new endpoint path MUST NOT be introduced for this purpose.

The companion `GET /publications` endpoint MUST remain unchanged: its behaviour, response shape, and admission rules are out of scope for this change.

#### Scenario: anonymous caller reaches the public search endpoint

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** no authenticated session,
- **WHEN** a `GET /apps/opencatalogi/api/search?q=jaarverslag` request is issued,
- **THEN** the endpoint MUST respond with HTTP 200 and a search-result envelope,
- **AND** MUST NOT respond with HTTP 401.

#### Scenario: the publications endpoint is untouched

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** this change has been implemented,
- **WHEN** the existing `GET /publications` behaviour is exercised against the previous contract,
- **THEN** every previously-passing assertion against `/publications` MUST still pass,
- **AND** no request shape, response shape, or admission rule of `/publications` MUST have changed.

### Requirement: Search results are a flat envelope with `@self.schema` as the row discriminator (SCH-PFTS-002)

`GET /apps/opencatalogi/api/search` MUST return a single flat result array whose rows MAY mix object types. Each row MUST carry an `@self.schema` field whose value identifies the row's schema slug (`publication`, `document`, …); callers use this field as the discriminator to render row-specific UI. Rows MUST NOT be grouped into per-type sub-arrays in the response envelope.

This shape is consistent with the existing `/publications` envelope's use of `@self` metadata; clients MUST be able to switch rendering on `@self.schema` without inspecting any other field.

**Content vs metadata matches** — When the `_content=true` opt-in is set (see SCH-PFTS-CONTENT-001), a document row MAY have been surfaced because its extracted body text matched the query instead of a metadata field. Such a row MUST be indistinguishable in envelope shape from a document row surfaced by a metadata match. Clients MUST NOT rely on any field to tell the two apart. A document that matches on BOTH surfaces MUST appear exactly once in the response, deduplicated on `@self.id`.

#### Scenario: mixed-type rows are returned in a single flat array

- GIVEN a search query matching both publications and documents,
- WHEN the response is inspected,
- THEN the result rows MUST live in a single flat array,
- AND each row MUST carry `@self.schema` set to the row's schema slug,
- AND the response MUST NOT contain separate `publications` / `documents` sub-arrays.

> @e2e exclude Unchanged carried-over scenario from the merged WOO-506 baseline (`add-public-fulltext-search`) — this delta only adds prose about content-vs-metadata matches above it, the scenario itself is not modified. Already real-UI covered under `tests/e2e/spec-coverage/search-page.spec.ts`.

#### Scenario: content-matched and metadata-matched document rows share the same shape

- GIVEN two documents seeded with `_content=true` enabled: `doc-A` whose title contains the query and `doc-B` whose body text contains the query but title does not,
- WHEN the response is inspected,
- THEN both rows MUST have `@self.schema = "document"`,
- AND both rows MUST carry the same `publication: { id, slug, title }` envelope,
- AND no field on either row MUST reveal which surface matched.

> @e2e exclude Backend row-shape contract (content-matched vs metadata-matched document rows are byte-shape-identical) — server-side assembly detail with no distinct UI surface (same search page/card rendering either way); verified by PHPUnit `PublicationQueryServiceTest::testAssemblePublicSearchResultsContentMatchedDocumentRowShapeMatchesMetadataMatch`.

#### Scenario: document matching both surfaces appears once

- GIVEN a document whose title AND body text both contain the query, and `_content=true`,
- WHEN the response is inspected,
- THEN the document row MUST appear exactly once in the results array.

> @e2e exclude Backend dedup contract (`@self.id` dedup across the metadata/content union) — server-side assembly detail with no distinct UI surface; verified by PHPUnit `PublicationQueryServiceTest::testAssemblePublicSearchResultsDedupesDocumentMatchingBothSurfaces`.

### Requirement: Document rows include an embedded publication summary (SCH-PFTS-003)

Every document row in the result envelope MUST include an embedded `publication` object with at least the fields `{ id, slug, title }` of the publication the document is linked to. Field name is English (`title`, not Dutch `titel`) to match the publication schema's canonical property names in the bundled publication register and to satisfy ADR-001's "do not hardcode Dutch field names as primary" rule. This enables the frontend to render a document card with a "from publication X" backlink without a second API roundtrip. A document with no linked publication MUST NOT appear in the public result set.

#### Scenario: document row carries publication summary

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** a document linked to a publication titled "Jaarverslag 2024" (slug `jaarverslag-2024`, id `pub-001`),
- **WHEN** that document matches the search query,
- **THEN** its result row MUST include `publication: { id: "pub-001", slug: "jaarverslag-2024", title: "Jaarverslag 2024" }`.

#### Scenario: document with no publication link is suppressed

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** a document object that has no linked publication,
- **WHEN** the public search assembly runs,
- **THEN** the document MUST NOT appear in the result rows returned to anonymous callers.

### Requirement: Uniform-visibility enforcement via SQL RBAC (SCH-PFTS-004)

**AMENDED by WOO-536 (2026-08-27).** The prior mechanism — a PHP post-filter (`isObjectPublic()`) run AFTER scoring/merge — is REMOVED. Visibility on the public search endpoint MUST now be enforced in SQL by OR's RBAC engine using only the `public` group's matching rules from each schema's `authorization.read` configuration. This is achieved by passing `_rbac_as_public: true` alongside `_rbac: true` to `ObjectService::searchObjectsPaginated()`, consuming the `rbac-as-public-toggle` primitive from OpenRegister (ADR-022). Under this mode, the RBAC engine ignores the caller's session (admin bypass suppressed, owner-bypass suppressed) and evaluates only the `public` group rules — so authenticated and anonymous callers see identical result sets on this endpoint (Q1 Option B).

The SQL-side enforcement means visibility is a WHERE-clause predicate on the underlying query, not a post-filter, so `total`, `facets`, and `facetable` reflect the true visible count without undercount workarounds. For documents, transitive visibility is realised by looking up the linked publication via `_relations_contains` with the same `_rbac_as_public: true` flag — a document surfaces only when its linked publication itself passes the `public` group's read rules.

**Legacy installations (WOO-573).** A 1.x installation keeps the Dutch property names `publicatiedatum` / `depublicatiedatum` in its schema `authorization` rules after `RenameDutchPublicationColumns` renamed the object columns to English. The repair step `OCA\OpenCatalogi\Repair\WOO536RepairReadRules` MUST therefore, on every schema, translate those two keys to `publicationDate` / `depublicationDate` in every action's match-clauses (only those two keys; an already-present English key wins and the dropped Dutch duplicate is reported to the operator), and MUST then apply the single-rule → two-rule read upgrade on the bundled `publication` and `document` schemas. The step MUST be idempotent and MUST leave admin-customised rule structures intact.

#### Scenario: Dutch read-rule keys are translated on upgrade

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** a schema whose `authorization.read` still uses `publicatiedatum` after the column rename,
- **WHEN** `occ upgrade` (or `occ maintenance:repair`) runs `WOO536RepairReadRules`,
- **THEN** the rule keys MUST read `publicationDate` / `depublicationDate`,
- **AND** anonymous `GET /apps/opencatalogi/api/search` MUST return HTTP 200 for a scope that includes that schema,
- **AND** a second run MUST change nothing.

#### Scenario: admin caller sees identical result set to anonymous caller

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** an authenticated Nextcloud admin,
- **WHEN** the admin issues `GET /apps/opencatalogi/api/search?_search=jaarverslag`,
- **THEN** the result set MUST be identical to that returned for an anonymous caller with the same query,
- **AND** the admin's own draft publications MUST be absent from the results.

#### Scenario: depublished publications are absent for all callers

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** a publication whose `depublicationDate` is in the past,
- **WHEN** any caller (anonymous or authenticated) issues the public search,
- **THEN** the publication MUST NOT appear in the response.

#### Scenario: document visibility is transitively gated

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** a document D linked to a publication P whose `depublicationDate` is in the past,
- **WHEN** an anonymous caller searches for content matching D,
- **THEN** D MUST NOT appear in the response.

#### Scenario: `total` reflects the true visible count

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **WHEN** any caller sends `GET /apps/opencatalogi/api/search`,
- **THEN** the `total` field MUST equal the actual count of objects visible under public RBAC,
- **AND** `total` MUST NOT be an undercount caused by PHP post-filtering.

#### Scenario: `facets` and `facetable` are populated for anonymous callers

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **WHEN** an anonymous caller sends `GET /apps/opencatalogi/api/search`,
- **THEN** the `facets` and `facetable` fields MUST be present and populated,
- **AND** facet counts MUST reflect only publicly visible objects.

### Requirement: OpenCatalogi consumes OR for search and (Path A) content extraction (SCH-PFTS-006)

OpenCatalogi MUST NOT re-implement search query parsing, faceting, ranking, or document content extraction. The public search endpoint orchestrates: it calls OR's `zoeken-filteren` (per ADR-022 and consistent with `SCH-OR-001` / `SCH-OR-002`) across the publication and document schemas, applies the anonymous visibility filter post-merge (per `SCH-PFTS-004`), shapes the flat envelope (per `SCH-PFTS-002` / `SCH-PFTS-003`), and returns it.

When document content indexing is enabled (Path A — pending Ruben's confirmation per the proposal's "Pending decisions"), OpenCatalogi MUST consume OR's `TextExtractionService` + `FileHandler` + Solr-pipeline; OpenCatalogi MUST NOT add its own extraction or indexing pipeline. When Path A is not yet enabled (Path B), document rows MUST surface metadata-only matches (filename, MIME, linked-publication fields) and content-search MUST be the subject of a separate follow-up change.

#### Scenario: search query parsing is delegated to OR

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** a search request to `/apps/opencatalogi/api/search`,
- **WHEN** the controller runs,
- **THEN** it MUST forward the query to OR's `zoeken-filteren`,
- **AND** MUST NOT re-parse bracket notation, recompute scores, or build a bespoke search filter set.

#### Scenario: document content extraction (Path A) is delegated to OR

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** Path A is enabled,
- **WHEN** a document is indexed for content search,
- **THEN** the extraction pipeline MUST be OR's `TextExtractionService` + `FileHandler` + Solr-pipeline,
- **AND** OpenCatalogi MUST NOT add a parallel extraction pipeline.

### Requirement: Search matches across all schema properties, not only pre-configured ones (SCH-PFTS-007)

Matches on the public search endpoint MUST cover **every searchable property** of the target schemas (`publication`, `document`), plus the standard `@self` metadata fields OR's `zoeken-filteren` already surfaces (`_name`, `_description`, `_summary`, timestamps). Callers MUST NOT need to enumerate which properties are searched, and OpenCatalogi MUST NOT filter the OR-side search surface down to a subset of properties. This makes the behaviour explicit rather than leaving it implicit-in-`zoeken-filteren`-delegation, so a reviewer inspecting only this spec can confirm the WOO-506 requirement that the endpoint zoekt "over alle properties en metadata — niet alleen de schema-properties die wij hebben ingesteld".

New properties added to a schema in future changes (e.g. a `kenmerk` field added to `document` in a later B3) MUST be automatically covered by search without any modification to `SearchController::index` or the assembly helper — they inherit `searchable: true` from the schema-level flag.

#### Scenario: a new schema property is searchable without controller changes

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** the `document` schema gains a new string property `kenmerk` in a future change,
- **AND** the schema keeps `searchable: true`,
- **WHEN** a search query matches the value of `kenmerk` on a document object,
- **THEN** that document MUST appear in the result set,
- **AND** neither `SearchController::index` nor the assembly helper MUST have been modified to expose the new property to search.

#### Scenario: search covers metadata fields OR already surfaces

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **GIVEN** a document whose `@self` metadata contains a match for the search query but whose declared schema properties do not,
- **WHEN** the public search runs,
- **THEN** the document MUST appear in the result set (matched via OR's `zoeken-filteren` on the metadata fields it already covers).

### Requirement: Accept `_catalog` and `_catalogi[]` scope-narrowing params (SCH-PFTS-CAT-001)

**Added by WOO-536 (2026-08-27).** The `/apps/opencatalogi/api/search` endpoint MUST accept an optional `_catalog` query parameter (single catalog UUID or slug) and an optional `_catalogi[]` array parameter (multiple catalog UUIDs or slugs). When either parameter is provided, the search scope MUST be limited to the union of registers and schemas declared by the matching catalog(s). When both are absent, the default scope applies (see SCH-PFTS-CAT-002). Clients MUST NOT be able to widen scope via `_schema`, `_registers`, or `fq` on this endpoint (those parameters remain stripped per Q7 Interpretation A). Links to CAT-010, PUB-003, PUB-004.

#### Scenario: single catalog scope via `_catalog`

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **WHEN** a caller sends `GET /apps/opencatalogi/api/search?_search=term&_catalog=my-catalog`,
- **THEN** the search scope MUST be limited to the registers and schemas declared by the catalog with slug `my-catalog`,
- **AND** objects from schemas not in that catalog MUST be absent from the results.

#### Scenario: multi-catalog scope via `_catalogi[]`

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **WHEN** a caller sends `GET /apps/opencatalogi/api/search?_search=term&_catalogi[]=cat-a&_catalogi[]=cat-b`,
- **THEN** the search scope MUST be the union of all registers and schemas declared by catalogs `cat-a` and `cat-b`,
- **AND** objects from either catalog MUST be present in the results.

#### Scenario: disallowed scope widening via `_schema`

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **WHEN** a caller sends `GET /apps/opencatalogi/api/search?_search=term&_schema=42`,
- **THEN** the `_schema` parameter MUST be silently stripped,
- **AND** the scope MUST be resolved from the catalog model as normal.

### Requirement: Default scope is union of listed and published catalogs (SCH-PFTS-CAT-002)

**Added by WOO-536 (2026-08-27).** When neither `_catalog` nor `_catalogi[]` is provided, the `/apps/opencatalogi/api/search` endpoint MUST compute its scope as the union of all catalogs where `listed: true` AND the catalog object itself is published (passes its own `read` authorization rules under public context). Schemas without any explicit `read` authorization configuration MUST be excluded from the anonymous search scope and the system MUST log a warning for each such schema encountered. Links to CAT-010, PUB-003.

#### Scenario: default scope includes all listed published catalogs

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **WHEN** a caller sends `GET /apps/opencatalogi/api/search?_search=term` with no `_catalog` or `_catalogi[]` params,
- **THEN** the search scope MUST be the union of registers and schemas from all catalogs with `listed: true` that are themselves published,
- **AND** objects from schemas in non-listed or unpublished catalogs MUST be absent from the results.

#### Scenario: schema without explicit read rules is excluded

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **WHEN** a schema in a listed published catalog has no `authorization.read` configuration,
- **THEN** that schema MUST be excluded from the anonymous search scope,
- **AND** the system MUST log a warning identifying the schema by ID and slug.

### Requirement: Catalog-derived scope replaces app-config scope (SCH-PFTS-CAT-003)

**Added by WOO-536 (2026-08-27).** The `/apps/opencatalogi/api/search` endpoint MUST NOT use `publication_register`, `publication_schema`, or `document_schema` app-config values to determine search scope. Scope MUST be derived entirely from the catalog model via `buildCatalogSearchQuery()` + `resolveSchemaAndRegisterObjects()`. A misconfigured or missing app-config value MUST NOT cause the endpoint to return an empty result set. Links to CAT-010, PUB-003, PUB-004.

#### Scenario: scope independent of app-config

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **WHEN** the `publication_register` / `publication_schema` / `document_schema` app-config values are absent or incorrect,
- **THEN** the search MUST still return results from the catalog-model-derived scope,
- **AND** the endpoint MUST NOT return HTTP 200 with an empty result set due to a missing config value.

#### Scenario: multi-schema catalog returns results from all schemas

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- **WHEN** a catalog declares three schemas (e.g. `publication`, `document`, `besluit`),
- **AND** the caller sends `GET /apps/opencatalogi/api/search?_search=term`,
- **THEN** results from all three schemas MUST be present in the response,
- **AND** each result MUST carry `@self.schema` set to the correct schema slug.

### Requirement: The public search filters and counts council documents by type and body (REQ-SCF-001)

`GET /api/search` SHALL accept `documentType` and `bodyName` as exact filters on publications that carry them, and SHALL return facet counts for both in the response.

#### Scenario: A citizen filters by document type

- **GIVEN** three council publications, two with `documentType` minutes and one with agenda
- **WHEN** a client requests `GET /api/search?documentType=minutes`
- **THEN** the response lists the two minutes
- **AND** the facet counts show minutes 2 for the unfiltered request

> @e2e exclude Public API contract with no screen of its own (the citizen page is portaliq's); PHPUnit runs decidiq's real schema through the search (PublicationQuerySearchContractTest::testACitizenFiltersByDocumentType).

### Requirement: The public search filters council documents by meeting date range (REQ-SCF-002)

`GET /api/search` SHALL accept `meetingDate[gte]` and `meetingDate[lte]` and return only publications whose `meetingDate` falls in the range, endpoints included. A value that is not a date SHALL be answered with 400 and a message that names the parameter.

#### Scenario: A citizen searches one quarter

- **GIVEN** publications with meeting dates in January, April and May
- **WHEN** a client requests `GET /api/search?meetingDate[gte]=2026-04-01&meetingDate[lte]=2026-06-30`
- **THEN** the response lists only the April and May publications

> @e2e exclude Public API contract with no screen of its own; PHPUnit (PublicationQuerySearchContractTest::testACitizenSearchesOneQuarter).

#### Scenario: A bad date

- **GIVEN** a request with `meetingDate[gte]=tomorrow-ish`
- **WHEN** the request reaches the endpoint
- **THEN** the response is 400 and names `meetingDate[gte]`

> @e2e exclude Public API contract with no screen of its own; PHPUnit (SearchControllerTest::testIndexReturns400NamingAMalformedRangeBound, PublicationQuerySearchContractTest::testABadDateNamesTheParameter).

### Requirement: The contract is tested against the real council fragment (REQ-SCF-003)

A test SHALL run the real `PublicationPayload` fragment from decidiq through the public search and assert filters, range and facets, so a change to either app that breaks the contract fails a test.

#### Scenario: The fragment changes shape

- **GIVEN** the copied fragment no longer marks `bodyName` as facetable
- **WHEN** the contract test runs
- **THEN** it fails and names `bodyName`

> @e2e exclude A test about a test fixture; PHPUnit (PublicationQuerySearchContractTest::testTheFragmentMarksTheThreeFiltersFacetable).

### Requirement: Every list response says what the server filtered on its own (REQ-ASF-001)

Every JSON list and search response of the public API SHALL carry `appliedFilters`, a list of `{name, value, reason}`. It SHALL hold one entry for each of these that applied to the request, and no entry for one that did not:

| name | when | value |
|---|---|---|
| `catalogScope` | the catalogue's configured schemas and registers narrowed the query | `{schemas: [...], registers: [...]}` as slugs |
| `publicOnly` | the query ran as the anonymous public reader | `true` |
| `archivedExcluded` | rows with `status: archived` were dropped (RET-006) | the number dropped on this page |
| `callerScopeIgnored` | `CallerScope::strip()` removed caller-supplied scope keys | the removed key names |

The routes SHALL be: `GET /api/search`, `POST /api/publications/search`, `GET /api/{catalogSlug}`, `GET /api/themes`, `GET /api/federation/publications` and every other route of `PublicationsController`, `SearchController`, `ThemesController` and `FederationController` that answers a list. `reason` SHALL be a short English sentence; the entry names are stable API.

#### Scenario: The response says the catalogue was narrowed
<!-- @e2e exclude Public API contract; proven by AppliedFiltersResponseTest::testTheCatalogueListReportsItsScope, which fails on today's code because no response carries appliedFilters. -->

- **GIVEN** a catalogue `woo` scoped to the schemas `publication` and `besluit`
- **WHEN** an anonymous caller asks `GET /api/woo`
- **THEN** `appliedFilters` holds `catalogScope` with those two schemas and `publicOnly` true

#### Scenario: Archived rows are counted
<!-- @e2e exclude Public API contract; proven by AppliedFiltersResponseTest::testArchivedRowsDroppedAreReported. -->

- **GIVEN** a search whose page from OpenRegister holds two archived publications
- **WHEN** the response is assembled
- **THEN** `appliedFilters` holds `archivedExcluded` with value 2

#### Scenario: Nothing extra is claimed
<!-- @e2e exclude Public API contract; proven by AppliedFiltersResponseTest::testAFilterThatDidNotApplyIsNotListed. -->

- **GIVEN** a search with no archived rows and no caller scope keys
- **WHEN** the response is assembled
- **THEN** `appliedFilters` holds neither `archivedExcluded` nor `callerScopeIgnored`

### Requirement: A filter is reported where it is applied (REQ-ASF-002)

A request-scoped collector `OCA\OpenCatalogi\Service\AppliedFilters` with `record(string $name, mixed $value, string $reason): void` and `all(): array` SHALL be called at the site of each filter: where the catalogue scope is set, inside `evaluateAsAnonymous()`, at the RET-006 drop, and inside `CallerScope::strip()` (which SHALL report the keys it removed). The controllers SHALL read `all()` into the response. When building the list fails after filters ran, the error response SHALL NOT carry `appliedFilters`. When the collector throws, the response SHALL carry `[{name: "unknown", value: null, reason: "not recorded"}]`.

#### Scenario: A caller's scope is ignored and said so
<!-- @e2e exclude Public API contract; proven by AppliedFiltersResponseTest::testAStrippedCallerScopeIsReported. -->

- **GIVEN** a catalogue `woo`
- **WHEN** a caller asks `GET /api/woo?_schemas[]=secret`
- **THEN** the results are the catalogue's own
- **AND** `appliedFilters` holds `callerScopeIgnored` with the value `["_schemas"]`

#### Scenario: A failing collector is not read as nothing filtered
<!-- @e2e exclude Fail-closed path; proven by AppliedFiltersResponseTest::testAFailingCollectorReportsUnknown. -->

- **GIVEN** a collector that throws
- **WHEN** a list is requested
- **THEN** `appliedFilters` is the single `unknown` entry

### Requirement: A published scan is read by OCR so search finds its words (REQ-SOCR-001)

Publishing an attachment SHALL queue `AttachmentReadingJob`. The job MUST record `typed` when OpenRegister's `getExtractedText()` returns text. For a PDF or image without text it SHALL call filinq's `OcrExtractionFallback::afterExtraction()` when filinq is enabled, so the recognised text reaches OpenRegister's chunk index through `extractFromProvidedText()` with method `ocr`. The publish request MUST NOT wait on the job.

#### Scenario: A street name in a scanned letter is found
<!-- @e2e exclude Needs filinq with Tesseract on the instance; proven by AttachmentReadingJobTest::testAScanWithoutTextIsSentToTheOcrFallback and by the live check of task 4.2. -->

- **GIVEN** a public publication with a scanned PDF that has no text layer and shows the words "Kerkplein 4"
- **WHEN** the attachment is published and the reading job has run
- **THEN** `GET /api/search?_search=Kerkplein&_content=true` returns that attachment

#### Scenario: A typed PDF is not sent to OCR
<!-- @e2e exclude Service rule; proven by AttachmentReadingJobTest::testATypedPdfIsRecordedAsTypedWithoutOcr. -->

- **GIVEN** a published PDF from which OpenRegister extracted text
- **WHEN** the reading job runs
- **THEN** the state is `typed` and the OCR fallback is not called

### Requirement: Without filinq the state says so and nothing breaks (REQ-SOCR-002)

When filinq is not enabled or its `OcrExtractionFallback` class does not exist, the job MUST record `unavailable` with the reason "OCR is not installed" and MUST NOT throw. A failure answer from the fallback MUST be recorded as `failed` with its reason.

#### Scenario: An instance without filinq
<!-- @e2e exclude Service rule; proven by AttachmentReadingJobTest::testWithoutFilinqTheStateIsUnavailable. -->

- **GIVEN** an instance without filinq
- **WHEN** a scanned PDF is published
- **THEN** the attachment's state is `unavailable` with the reason "OCR is not installed"
- **AND** the publish succeeded

### Requirement: Only the published copy of a document is read (REQ-SOCR-003)

The job MUST read only the file that is published. It MUST NOT send the original of a redacted document to OCR, and SHALL record `none` with the reason "Original of a redacted document is not indexed" for such a file, so withheld words never reach the chunk index.

#### Scenario: The original of a redacted scan stays out of the index
<!-- @e2e exclude Fail-closed path; proven by AttachmentReadingJobTest::testTheOriginalOfARedactedDocumentIsNeverRead. -->

- **GIVEN** a scan with a redacted copy that is published and an original that is not
- **WHEN** the reading job is queued for the original
- **THEN** the OCR fallback is not called and the state is `none` with that reason

### Requirement: The file list shows whether search can read each attachment (REQ-SOCR-004)

The file list of a publication SHALL show a Text column after Status with "Typed text", "Read by OCR", "Reading", "No text found", "No text: OCR is not installed" or "Failed", and SHALL offer "Read again" as a row action.

#### Scenario: An editor sees which scan search cannot read

- **GIVEN** a publication with one typed PDF and one scan on an instance without filinq
- **WHEN** an editor opens its file list
- **THEN** the PDF reads "Typed text" and the scan reads "No text: OCR is not installed"

### Requirement: Content-matched results are documents, not chunks (SCH-PFTS-CONTENT-002)

When a body-text match surfaces a document, the endpoint MUST return the **document object** (matching the `document` schema shape defined by `SCH-PFTS-005`), not the raw chunk that produced the match. The assembler MUST map each chunk hit to its owning document via `openregister_chunks.source_type = 'file'` + `source_id`, resolve the document object, and include it in the flat envelope with `@self.schema = "document"` and the embedded `publication` summary defined by `SCH-PFTS-003`. Raw chunk payloads (chunk id, snippet, score) MUST NOT appear in the public response.

Documents whose linked publication is invalid (per SCH-PFTS-003 — no linked publication, or a non-public one) MUST be dropped from the content-search result set as well.

#### Scenario: chunk hit is returned as a document row

- GIVEN a chunk in `openregister_chunks` with `source_type = 'file'` and `source_id = 42`, where the file is attached to document object `doc-X` linked to publication `pub-Y`,
- WHEN `GET /apps/opencatalogi/api/search?_search=<phrase>&_content=true` matches that chunk,
- THEN the response row MUST be document `doc-X` with `@self.schema = "document"`,
- AND MUST include `publication: { id: pub-Y.id, slug: pub-Y.slug, title: pub-Y.title }`,
- AND MUST NOT include the chunk's raw text snippet, chunk id, or score field.

> @e2e exclude Chunk-to-object resolution (source_type/source_id join, no chunk-field leakage) is owned and already covered by OpenRegister's own merged test suite (`ContentSearchHandlerTest`, `expose-content-search-in-object-service`); on the OC side the "returns a document, never a chunk" shape is verified by PHPUnit `PublicationQueryServiceTest::testAssemblePublicSearchResultsContentMatchedDocumentRowShapeMatchesMetadataMatch` (asserts no `chunk`/`_snippet` fields).

#### Scenario: chunk-matched document with no linked publication is suppressed

- GIVEN a chunk whose owning document has no linked publication,
- WHEN the content-search assembler runs,
- THEN the document MUST NOT appear in the anonymous response.

> @e2e exclude Same code path as the pre-existing SCH-PFTS-003 "document with no linked publication" gate (unconditional, not content-search-specific) — covered by PHPUnit `PublicationQueryServiceTest::testAssemblePublicSearchResultsDropsDocumentWithoutLinkedPublication`.

### Requirement: Content matches inherit the anonymous visibility filter (SCH-PFTS-CONTENT-003)

Content-matched document rows MUST pass through the identical `isObjectPublic()` post-filter and transitive publication-visibility gate defined by `SCH-PFTS-004`. The gate applies AFTER the content-search fan-out and result mapping, never as a pre-filter on the chunk query. This guarantees the anonymous content-search surface has the same visibility semantics as the anonymous metadata-search surface — no draft or depublished content leaks through either path.

#### Scenario: content-matched depublished document is dropped

- GIVEN a document with `depublicatiedatum` in the past,
- AND a chunk from that document whose body text matches the query,
- WHEN an anonymous `GET /apps/opencatalogi/api/search?_search=<query>&_content=true` runs,
- THEN the depublished document MUST NOT appear in the response envelope,
- AND the chunk MUST NOT be represented in any other row shape either.

> @e2e exclude Backend visibility-gate contract (content-matched rows pass through the same `isObjectPublic()` gate as metadata-matched rows, no separate code path to bypass) — verified by PHPUnit `PublicationQueryServiceTest::testAssemblePublicSearchResultsDropsContentMatchedDepublishedDocument`.

#### Scenario: content match with depublished parent publication is dropped

- GIVEN a document whose own `publicatiedatum <= now` but whose linked publication has `depublicatiedatum` in the past,
- AND a chunk from that document whose body text matches the query,
- WHEN an anonymous `GET /apps/opencatalogi/api/search?_search=<query>&_content=true` runs,
- THEN the document MUST NOT appear in the response envelope (transitive visibility per SCH-PFTS-004).

> @e2e exclude Backend transitive-visibility contract, same code path as SCH-PFTS-004 (unconditional, not content-search-specific) — verified by PHPUnit `PublicationQueryServiceTest::testAssemblePublicSearchResultsDropsContentMatchedDocumentWithDepublishedParent`.

### Requirement: `_content` opt-in flag adds matches in attachment text (SCH-PFTS-CONTENT-001)

`GET /apps/opencatalogi/api/search` MUST accept an optional boolean `_content`, default false. When absent or false the response MUST match the WOO-506 baseline (no content search). When `_content=true`, the assembler MUST turn on OpenRegister's `_content_search`, so a publication whose attached file's extracted text matches the query is returned. The scope MUST stay the resolved catalog's; no `document` schema is added.

#### Scenario: default omits content search

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- GIVEN `GET /apps/opencatalogi/api/search?_search=<query>` without `_content`,
- WHEN the response is compared to the WOO-506 baseline,
- THEN the response envelope MUST be byte-identical to the pre-WOO-517 baseline for that query.

@e2e tests/e2e/spec-coverage/content-search-endpoint.spec.ts

#### Scenario: opt-in finds the publication by its attachment's text

@e2e exclude search API contract delegated to OpenRegister (query parsing, facets, scope, visibility, row shape) with no page of its own; verified by PHPUnit and Newman

- GIVEN a published publication with an attached file whose text contains `"lorem-ipsum-woo517-marker"` and no metadata field containing that phrase,
- AND OR's text extraction has completed for that file,
- WHEN the caller issues `GET /apps/opencatalogi/api/search?_search=lorem-ipsum-woo517-marker&_content=true`,
- THEN the response MUST include that publication.

@e2e tests/e2e/spec-coverage/content-search-endpoint.spec.ts

#### Scenario: opt-in keeps the catalog scope

- GIVEN a catalog whose register still carries a schema slugged `document`
- WHEN the caller searches with `_content=true`
- THEN the query forwarded to OpenRegister MUST carry `_content_search` and the catalog's own schemas only

> @e2e exclude Backend query contract; PHPUnit `PublicationQueryServiceTest::testContentSearchKeepsTheCatalogScope`.

#### Scenario: opt-in cost is opt-in

- GIVEN two identical requests differing only in `_content` (one omitted, one true),
- WHEN OR-side query logs are compared,
- THEN the `_content=true` request MUST fan out to a chunk-search query,
- AND the omitted-flag request MUST NOT fan out to a chunk-search query.

> @e2e exclude Backend query-fan-out contract asserted against OR-side query logs, not an HTTP-observable UI surface; verified by PHPUnit `PublicationQueryServiceTest::testAssemblePublicSearchResultsForwardsContentSearchFlagWhenTrue` / `...OmitsContentSearchFlagByDefault` asserting the forwarded query array directly.

## Change history

The following requirements described bespoke implementations that OR's
`zoeken-filteren` capability now owns. They are retained for traceability;
implementation MUST NOT re-introduce them.

| ID | Title | Reason removed |
|----|-------|----------------|
| SCH-010 | Create MySQL/MongoDB-compatible search filters and sort parameters | REMOVED — re-implements OR's `zoeken-filteren` query layer; consume OR per ADR-022. OpenRegister's `ObjectService::buildSearchQuery()` is the authoritative implementation. |
| SCH-013 | Generate dual MySQL and MongoDB filter/sort parameters | REMOVED — same rationale as SCH-010. |
| SCH-014 | Parse complex nested query strings with bracket notation | REMOVED — bracket notation parsing (`_order[title]=asc`, `themes[or]=1,2,3`) is owned by OR `zoeken-filteren`; opencatalogi MUST NOT re-implement or duplicate it. |
| SCH-015 | Unset underscore-prefixed special parameters before passing to database layer | REMOVED — owned by OR `zoeken-filteren`; opencatalogi passes the raw query to OR unmodified. |

SCH-001 through SCH-009, SCH-011, SCH-012, SCH-016 through SCH-020 are superseded
by SCH-OR-001 through SCH-OR-006. The observable behaviours they describe are
preserved; the implementation path now routes through `zoeken-filteren`.

## Breaking Changes

| Breaking change | Old behaviour | New behaviour |
|---|---|---|
| Local `buildSearchQuery()` removed | opencatalogi applied bracket-notation parsing before calling OR | Raw query parameters forwarded to OR `zoeken-filteren`; OR parses them. Operators or clients relying on opencatalogi-side parsing must verify compatibility with the OR implementation. |
| `ElasticSearch` integration removed | SCH-006 noted "not implemented"; any future bespoke ElasticSearch integration is forbidden | Search goes through OR `zoeken-filteren`; OR owns the storage backend choice. |

## API Endpoints

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/apps/opencatalogi/api/search` | Public full-text search — delegates to OR `zoeken-filteren` across the `publication` + `document` schemas; anonymous-reachable with post-scoring `isObjectPublic()` filter (per `add-public-fulltext-search`). Prior posture: authenticated + publications-only. |

## References

- OR `zoeken-filteren` capability (upstream dependency)
- `.claude/audit-2026-05-03/02-spec-rewrite.md` (Stream 2 MISSING-OR-DEP rationale)
- `openspec/changes/opencatalogi-adopt-or-abstractions/` (Phase 7 implementation change)
- `openspec/specs/federation/spec.md` (federated search orchestration)
- ADR-022 — Apps consume OR abstractions
