---
status: done
or_dep: x-openregister-aggregations
audit_ref: .claude/audit-2026-05-03/02-spec-rewrite.md
retrofit_extensions:
  - DSH-009
  - DSH-010
  - DSH-011
  - DIR-012
  - LST-007
---

# Dashboard and Directory

> **OR aggregations citation (Phase 7):** This spec is updated as part of
> `opencatalogi-adopt-or-abstractions` (Phase 7) to cite OR's aggregations
> annotation (`x-openregister-aggregations`) as the source of dashboard
> metrics. opencatalogi MUST NOT compute histogram/count aggregations in PHP;
> the computation is declared on the schema and executed by OR.
>
> Upstream dependency: OR `x-openregister-aggregations` schema extension.

## Purpose

@e2e exclude retrofit spec — listing/directory CRUD *data-shape* behaviours, SPA-serving, CSP, bootstrap registration, and aggregation data-sourcing are backend/HTTP-contract behaviours covered by Newman API tests and PHPUnit, not browser-UI observable; the frontend shell/views named here are already real-UI covered by the dedicated dashboard SPA e2e scenarios. The admin-vs-non-admin authorization boundary on listing writes is NOT implied by this exclusion — it is covered separately by the non-admin-rejection Newman requests added in `e2e-verify-listings-admin-gates` (Phase 4: Listing CRUD, requests 4.7/4.8).

The dashboard provides the main entry point for the OpenCatalogi Nextcloud app,
serving the Vue SPA for all internal views. The directory system manages the
network of interconnected OpenCatalogi instances, enabling federation through
listings, directory synchronization, and broadcast notifications.

After Phase 7, dashboard widgets that display aggregate counts (publications
by status, attachment counts, etc.) MUST source those counts from OR schema
aggregations (`x-openregister-aggregations`) rather than from hand-rolled PHP
count queries.

## Requirements

### Requirement: dashboard widgets consume OR aggregations (DSH-OR-001)

Every dashboard widget that displays a count or histogram (e.g. publications
by status, unpublished attachments count) MUST consume the corresponding OR
schema aggregation declared on the relevant schema via
`x-openregister-aggregations`. opencatalogi MUST NOT compute aggregation
results in PHP.

> @e2e exclude Backend data-source contract (widgets read OR `x-openregister-aggregations` rather than computing histograms in opencatalogi PHP, and degrade gracefully when the aggregation is absent) — the assertion is about the data-source mechanism and the absence of a bespoke PHP count query, not a UI surface; verified by PHPUnit (no aggregation query in PHP) and vitest (graceful N/A fallback). The widgets' visual rendering is already real-UI covered under dashboard::load-dashboard-data and ::load-unpublished-widgets.

#### Scenario: a dashboard widget is backed by an OR aggregation

- **GIVEN** a widget shows "publications by status",
- **WHEN** the widget loads,
- **THEN** it consumes the corresponding `x-openregister-aggregations`
  declaration on the publications schema,
- **AND** does NOT compute the histogram in opencatalogi PHP.

#### Scenario: OR aggregation is absent

- **GIVEN** OR does not yet expose the requested aggregation,
- **WHEN** the widget loads,
- **THEN** the widget degrades gracefully (e.g. shows "N/A") rather than
  falling back to a bespoke PHP count query.

### Requirement: Serve the Vue SPA template for the main app page (DSH-001)
The system MUST serve the Vue SPA template for the main app page.

**Priority:** Must **Status:** Implemented

#### Scenario: main app page returns the SPA template
- GIVEN an authenticated user opens the opencatalogi app root
- WHEN a GET request is made to `/`
- THEN the response MUST be the Vue SPA template that bootstraps the app

### Requirement: Support deep-link routing for all SPA pages (DSH-002)
The system MUST support deep-link routing for all SPA pages (catalogi,
publications, search, themes, glossary, pages, menus, directory, organizations).

**Priority:** Must **Status:** Implemented

#### Scenario: a deep link resolves to its SPA page
- GIVEN the SPA is served
- WHEN a user opens a deep link such as `/publications` or `/directory` directly
- THEN the SPA router MUST resolve the URL to the corresponding page without a server-side 404

### Requirement: Content Security Policy allows connect to all domains (DSH-003)
The Content Security Policy MUST allow connect to all domains (for federation
HTTP requests).

**Priority:** Must **Status:** Implemented

#### Scenario: CSP permits federation connect targets
- GIVEN the app emits its Content Security Policy
- WHEN the SPA makes a federation HTTP request to an external instance
- THEN the CSP MUST allow the connect so the cross-instance request is not blocked

### Requirement: Application.php bootstrap registers dashboard widgets (DSH-005)
Application.php bootstrap MUST register dashboard widgets (CatalogWidget,
UnpublishedPublicationsWidget, UnpublishedAttachmentsWidget). Each widget
SHOULD source its aggregate counts from OR schema aggregations (DSH-OR-001)
once attachments are modeled as a first-class OR-backed schema (see DSH-011).

**Priority:** Must **Status:** Widgets registered (Implemented); aggregation-sourcing for the two Unpublished* widgets NOT yet implemented — see DSH-011

#### Scenario: dashboard widgets are registered at bootstrap
- GIVEN the app is bootstrapped via Application.php
- WHEN registration runs
- THEN CatalogWidget, UnpublishedPublicationsWidget, and UnpublishedAttachmentsWidget MUST be registered as dashboard widgets

### Requirement: Application.php bootstrap registers event listeners for OpenRegister events (DSH-006)
Application.php bootstrap MUST register event listeners for OpenRegister events.

**Priority:** Must **Status:** Implemented

#### Scenario: OR event listeners are wired at bootstrap
- GIVEN the app is bootstrapped via Application.php
- WHEN registration runs
- THEN the OpenRegister event listeners MUST be registered so OR events reach the app

### Requirement: Application.php bootstrap registers tool registration listener for AI agents (DSH-007)
Application.php bootstrap MUST register the tool registration listener for AI agents.

**Priority:** Must **Status:** Implemented

#### Scenario: tool registration listener is wired at bootstrap
- GIVEN the app is bootstrapped via Application.php
- WHEN registration runs
- THEN the AI-agent tool registration listener MUST be registered so the app can expose its tools

### Requirement: Application.php bootstrap loads vendor autoload for Composer dependencies (DSH-008)
Application.php bootstrap MUST load vendor autoload for Composer dependencies.

**Priority:** Must **Status:** Implemented

#### Scenario: vendor autoload is loaded at bootstrap
- GIVEN the app is bootstrapped via Application.php
- WHEN the app boots
- THEN the Composer vendor autoload MUST be loaded so third-party dependencies resolve

### Requirement: List all listings with pagination (LST-001)
The system MUST list all listings with pagination.

**Priority:** Must **Status:** Implemented

#### Scenario: list listings with pagination
- GIVEN multiple listings exist
- WHEN a GET request is made to `/api/listings`
- THEN the response MUST return the listings as a paginated collection

### Requirement: Get a single listing by ID (public endpoint) (LST-002)
The system MUST get a single listing by ID (public endpoint).

**Priority:** Must **Status:** Implemented

#### Scenario: fetch a single listing by ID
- GIVEN a listing with a known ID exists
- WHEN an unauthenticated GET request is made to `/api/listings/{id}`
- THEN the response MUST return that listing without requiring authentication

### Requirement: Create a new listing (admin-only, allow-listed) (LST-003)

The system MUST allow creating a new listing. Creating a listing is a
federation-topology change: the endpoint MUST be admin-gated via
`#[AuthorizedAdminSetting]` (delegated-admin auditable), and the payload MUST
be filtered through a `CREATABLE_LISTING_FIELDS` allow-list so server-managed
sync state (`statusCode`, `lastSync`, `available`) can never be set by the
caller. When the payload contains a `directory` URL, the URL MUST pass the
same outbound-safety validation (`FILTER_VALIDATE_URL` +
`assertSafeOutboundUrl`) that `syncDirectory()` applies, and the request MUST
be rejected with `400` when it does not.

#### Scenario: admin creates a listing
- GIVEN an authenticated admin with allow-listed listing data
- WHEN a POST request is made to `/api/listings`
- THEN a new listing MUST be created and returned

#### Scenario: non-admin creation is rejected
- GIVEN an authenticated non-admin user
- WHEN a POST request is made to `/api/listings`
- THEN the request MUST be rejected by the admin guard
- AND no listing MUST be created

#### Scenario: off-list fields are dropped
- GIVEN an authenticated admin
- WHEN a POST request is made to `/api/listings` including `statusCode`, `lastSync` or `available`
- THEN those fields MUST NOT be persisted on the created listing

#### Scenario: unsafe directory URL is rejected
- GIVEN an authenticated admin
- WHEN a POST request is made to `/api/listings` with a `directory` URL that resolves to a private, loopback, link-local or metadata address
- THEN the response MUST be `400`
- AND no listing MUST be created

### Requirement: Update an existing listing (LST-004)
The system MUST allow updating an existing listing. Updating a listing is
admin-gated via `#[AuthorizedAdminSetting]` (SB1/WF1 SSRF hardening,
wave-12); this is enforced by Nextcloud's AppFramework middleware before the
controller body runs, and is verified end-to-end (not just via PHPUnit
direct-call tests, which bypass that middleware) by the non-admin-rejection
Newman requests added in `e2e-verify-listings-admin-gates`.

**Priority:** Must **Status:** Implemented

#### Scenario: update a listing
- GIVEN an existing listing
- AND an authenticated admin session
- WHEN a PUT request is made to `/api/listings/{id}` with changed fields
- THEN the listing MUST be updated and the updated representation returned

#### Scenario: non-admin update is rejected
- GIVEN an existing listing
- AND an authenticated non-admin session
- WHEN a PUT request is made to `/api/listings/{id}` with changed fields
- THEN the response MUST be `403`
- AND the listing's stored fields MUST remain unchanged

### Requirement: Delete a listing (LST-005)
The system MUST allow deleting a listing. Deleting a listing is admin-gated
via `#[AuthorizedAdminSetting]` (SB1/WF1 SSRF hardening, wave-12); this is
enforced by Nextcloud's AppFramework middleware before the controller body
runs, and is verified end-to-end (not just via PHPUnit direct-call tests,
which bypass that middleware) by the non-admin-rejection Newman requests
added in `e2e-verify-listings-admin-gates`.

**Priority:** Must **Status:** Implemented

#### Scenario: delete a listing
- GIVEN an existing listing
- AND an authenticated admin session
- WHEN a DELETE request is made to `/api/listings/{id}`
- THEN the listing MUST be removed and no longer appear in the listings collection

#### Scenario: non-admin delete is rejected
- GIVEN an existing listing
- AND an authenticated non-admin session
- WHEN a DELETE request is made to `/api/listings/{id}`
- THEN the response MUST be `403`
- AND the listing MUST still exist afterward

### Requirement: Listing configuration stored in IAppConfig (LST-006)
Listing configuration MUST be stored in IAppConfig as `listing_schema` and
`listing_register`, following the OR `IAppConfig` naming convention per the
[admin-settings spec](../admin-settings/spec.md).

**Priority:** Must **Status:** Implemented

#### Scenario: listing config persisted under IAppConfig keys
- GIVEN listing configuration is set
- WHEN it is stored
- THEN it MUST be persisted in IAppConfig as `listing_schema` and `listing_register`

### Requirement: Get combined directory data from all listings (DIR-001)
The system MUST get combined directory data from all listings.

**Priority:** Must **Status:** Implemented

#### Scenario: combined directory data is returned
- GIVEN several listings exist
- WHEN a GET request is made to `/api/directory`
- THEN the response MUST return the combined directory data aggregated from all listings

### Requirement: Synchronize with an external directory URL (DIR-002)
The system MUST synchronize with an external directory URL (POST with directory
parameter).

**Priority:** Must **Status:** Implemented

#### Scenario: synchronize with an external directory URL
- GIVEN an external directory URL
- WHEN a POST request is made to `/api/directory` with the directory parameter
- THEN the system MUST synchronize listings from that external directory

### Requirement: Synchronize a specific listing's directory (admin-only) (DIR-003)

The system MUST allow synchronising a specific listing's directory (or the
trusted directories plus the default directory when no id is given, as in
DIR-004) via `POST /api/listings/sync`. As in DIR-004, a trusted directory
that relays listings of a directory this instance does not crawl can still
update those listings (known limitation, tracked separately). On-demand
synchronisation triggers outbound HTTP fetches and MUST be admin-gated via
`#[AuthorizedAdminSetting]`; scheduled synchronisation for all users is
provided by the hourly cron (DIR-004), which does not pass through this
endpoint.

#### Scenario: admin syncs a listing's directory
- GIVEN an existing listing with a directory URL
- AND an authenticated admin session
- WHEN a POST request is made to `/api/listings/sync` with the listing id
- THEN that directory MUST be synchronised and the results returned

#### Scenario: non-admin sync is rejected
- GIVEN an authenticated non-admin session
- WHEN a POST request is made to `/api/listings/sync`
- THEN the request MUST be rejected by the admin guard
- AND no outbound fetch MUST be made

### Requirement: Synchronize all directories via cron (every hour) (DIR-004)
The system MUST synchronize, via cron (every hour), the trusted directories
plus the default directory. A directory is trusted when an administrator added
it (`POST /api/listings/add`, or a listing created with a directory URL); it
stops being trusted only through an explicit administrator action on the
trusted list (the `trusted_directory_urls` app setting), never as a side effect
of deleting one of its listings. A directory URL
learned only from peer data (the `directory` field of a synced listing) MUST be
stored but MUST NOT be crawled by the cron; its listings are accepted from the
trusted directory that relays them. Only the listing register reads and writes
of the cron sync run with system rights. On the first upgrade to this
behaviour, a one-time repair step MUST trust every directory the cron crawled
before (each passing the syncable-URL and SSRF checks), so the crawl set is
unchanged on day one; a fresh install trusts nothing. The seed reads every
organisation's listings; when that read fails it MUST NOT mark itself done, so
the next repair run retries it. A directory that fails its checks during the
seed MUST be retried once by the next cron sync; when no listing register is
configured there is nothing to grandfather and the seed is done. A peer
timestamp more than five minutes in the future MUST NOT count as newer.

Known limitation (tracked separately): any trusted directory that relays a
listing of a directory this instance does not crawl can update that listing;
relay ownership is not recorded.

**Priority:** Must **Status:** Implemented

#### Scenario: hourly cron synchronizes the trusted directories
- GIVEN the directory sync cron job is registered
- WHEN the hourly schedule fires
- THEN every trusted directory and the default directory MUST be synchronized

#### Scenario: a peer-learned directory is not crawled
- GIVEN a synced listing names a directory that no administrator added
- WHEN the hourly schedule fires
- THEN that directory MUST NOT be fetched
- AND a listing for it relayed by a trusted directory MUST still be updated

#### Scenario: upgrade keeps the previous crawl set
- GIVEN an instance that crawled directories before trusted directories existed
- WHEN the app is upgraded
- THEN every directory it crawled before MUST be trusted, once
- AND directories learned from peer data after the upgrade MUST NOT become trusted

### Requirement: Add a new listing from a URL (admin-only) (DIR-005)

The system MUST allow an authenticated admin to add a new listing from a URL.
The admin requirement MUST be enforced by the controller via
`#[AuthorizedAdminSetting]` — a session-only guard (any authenticated user) is
NOT sufficient. Anonymous requests MUST be rejected with `403`. The
cross-instance broadcast-receive path remains the separate public
`POST /api/directory` endpoint (DIR-008); do not merge the two.

#### Scenario: admin adds a listing from a URL
- GIVEN a directory or publications URL
- AND an authenticated admin session
- WHEN a POST request is made to `/api/listings/add` with that URL
- THEN a listing MUST be created from the URL

#### Scenario: non-admin caller is rejected
- GIVEN a directory or publications URL
- AND an authenticated non-admin session
- WHEN a POST request is made to `/api/listings/add` with that URL
- THEN the request MUST be rejected by the admin guard
- AND no listing MUST be created

#### Scenario: unauthenticated caller is rejected
- GIVEN a directory or publications URL
- AND no user session
- WHEN a POST request is made to `/api/listings/add` with that URL
- THEN the response MUST be `403 Forbidden`
- AND no listing MUST be created

### Requirement: Anti-loop protection during broadcast sync cycles (DIR-006)
The system MUST provide anti-loop protection during broadcast sync cycles.

**Priority:** Should **Status:** Implemented

#### Scenario: broadcast cycle does not loop
- GIVEN two instances broadcasting to each other
- WHEN a broadcast sync cycle runs
- THEN anti-loop protection MUST prevent the sync from re-triggering itself indefinitely

### Requirement: Broadcast this directory to external instances (cron every 4 hours) (DIR-007)
The system MUST broadcast this directory to external instances on a cron every 4 hours.

**Priority:** Should **Status:** Implemented

#### Scenario: directory is broadcast to external instances
- GIVEN the broadcast cron job is scheduled every 4 hours
- WHEN the schedule fires
- THEN this directory MUST be broadcast to the known external instances

### Requirement: CORS support on directory endpoints (DIR-008)
The system MUST support CORS on directory endpoints.

**Priority:** Must **Status:** Implemented

#### Scenario: directory endpoints answer cross-origin requests
- GIVEN an external instance calls a directory endpoint cross-origin
- WHEN the request is made to `/api/directory`
- THEN the response MUST include CORS headers so the cross-origin call succeeds

### Requirement: Publication endpoint auto-detection from directory URLs (DIR-009)
The system MUST support publication endpoint auto-detection from directory URLs.

**Priority:** Should **Status:** Implemented

#### Scenario: publication endpoint is auto-detected
- GIVEN a directory URL that exposes a publications endpoint
- WHEN the directory is synchronized
- THEN the system MUST auto-detect and record the publications endpoint URL

### Requirement: Listing staleness checking during directory sync (DIR-010)
The system MUST perform listing staleness checking during directory sync.

**Priority:** Should **Status:** Implemented

#### Scenario: stale listings are detected during sync
- GIVEN listings that have not been refreshed within the staleness window
- WHEN a directory sync runs
- THEN the system MUST check and flag the stale listings

### Requirement: Catalog-to-listing conversion during sync (DIR-011)
The system MUST perform catalog-to-listing conversion during sync.

**Priority:** Should **Status:** Implemented

#### Scenario: catalogs are converted to listings on sync
- GIVEN a synced directory exposes catalogs
- WHEN the sync runs
- THEN each catalog MUST be converted into a corresponding listing

### Requirement: Manifest-driven SPA shell and main navigation (DSH-009)
The frontend SPA SHALL render through a manifest-driven `CnAppRoot` shell
(`App.vue`) for app id `opencatalogi`, passing the app manifest, custom
components, page types, a per-app translate closure, and a computed
`permissions` array.

**Priority:** Must **Status:** Implemented

#### Scenario: SPA renders through the manifest-driven shell
- GIVEN the opencatalogi SPA loads
- WHEN `App.vue` mounts
- THEN it MUST render through `CnAppRoot` passing the manifest, custom components, page types, translate closure, and computed permissions

### Requirement: Dashboard overview view (DSH-010)
The system SHALL provide a `Dashboard.vue` overview whose counts do not stop at the page it loads. The total and the status KPIs MUST come from OpenRegister's ad-hoc count (`GET /api/objects/aggregations/{register}/{schema}/value?metric=count`), not from a page-capped query. They cover the publications the dashboard shows: every register/schema pair of the `publications` catalog (each of its registers with each of its schemas, as its search crosses them), counted per pair and added up. A pair OpenRegister answers with 404, a schema the register does not carry, holds none of them. Each pair is filtered on the date properties its schema declares, `publicationDate` / `depublicationDate`, else the Woo names `publicatiedatum` / `depublicatiedatum`, as the page reads them. A pair whose schema declares no publication date has no status, as in the list's Status filter: it counts toward the total only. A schema that cannot be read leaves only its own pairs out, named in the console; the counts fall back to the loaded page only when no schema can be read. The dashboard MUST have at most five count requests open at once, and ask a count the server refuses (5xx, such as a count shed under load) once more before it falls back. The total tile SHALL name the publications without a status, those of a schema without a publication date, as it names the ones that never go live. The counts MUST be measured at the server's moment, read from the `Date` header of the catalog request, at the start of its minute, so a tile counts what the Status filter of its list finds; the browser's clock is used only when the server gives none.

The status KPIs count each publication under one status. The status is COMPUTED from `publicationDate` (P) and `depublicationDate` (D) against "now" (`services/publicationStatus.js`), not stored:

- **Concept**: P not set, and D not set or after now
- **Scheduled**: P after now, and D not set or after P
- **Published**: P on or before now, and D not set or after now
- **Depublished**: D on or before now, whatever P is
- **Invalid window**: P after now and D on or before P, while D is after now. It never goes live. The dashboard counts it in no status KPI and names how many there are on the total tile ("Never go live"); the publication's Visibility card shows it as an error, and the Publications list marks its row as an error.

The stored `status` field plays no part in these statuses.

The KPIs are differences of ad-hoc counts with `lte` / `gt` / `isnull` date filters, all taken at the start of the current minute, so the counts share one moment and OpenRegister's 60-second count cache can answer a reload within that minute. Publish now and Withdraw write the exact current time, so a publication published or withdrawn in the current minute moves to its new tile from the next minute. On PostgreSQL OpenRegister counts in SQL, without a row cap; on MySQL and SQLite it counts in PHP over at most 10,000 rows per count. An invalid window compares two fields, which no filter can, so the publications with both dates ahead are read and checked in the browser; that read stops after 20 pages of 500. When a count fails, or the statuses do not add up to the total (a date the filters cannot place, such as an empty one), the KPIs fall back to the bounded publication fetch. When only the invalid-window read fails, only Scheduled and the invalid windows fall back to it.

**Priority:** Should **Status:** Implemented

#### Scenario: dashboard overview shows the publication count
<!-- @e2e exclude Count source; proven by src/views/dashboard/DashboardStatusCounts.spec.js "counts every status with OpenRegister, the invalid window in none". -->

- **GIVEN** `Dashboard.vue` renders the overview, and the `publications` catalog names its registers and schemas
- **WHEN** it displays the total and the per-status KPI tiles (Concept, Scheduled, Published, Depublished)
- **THEN** each count is read from OpenRegister's ad-hoc `value?metric=count` endpoint, per register/schema pair of the catalog, and added up
- **AND** a zero count stays zero rather than falling back to the page

#### Scenario: a publication whose window never opens
<!-- @e2e exclude Status rule; proven by tests/vitest/services.spec.js "row 6" and src/views/dashboard/DashboardStatusCounts.spec.js "names the publications that never go live on the total tile". -->

- **GIVEN** a publication whose publication date lies ahead and whose depublication date lies ahead but on or before it
- **WHEN** the dashboard loads
- **THEN** it is in no status KPI and the total tile shows "Never go live: 1"

#### Scenario: a count cannot be read
<!-- @e2e exclude Failure path; proven by DashboardStatusCounts.spec.js "drops the status counts when a count is refused" and "counts the fetched page without status counts". -->

- **GIVEN** the `publications` catalog names no register or schema OpenRegister can count, or OpenRegister refuses a count
- **WHEN** the dashboard loads
- **THEN** the KPI tiles count the bounded page instead

### Requirement: Unpublished-content dashboard widgets (DSH-011)
The system SHALL provide two Nextcloud dashboard widgets —
`UnpublishedAttachmentsWidget` and `UnpublishedPublicationsWidget`. Counts
SHOULD come from OR schema aggregations (DSH-OR-001) once attachments are
modeled as a first-class OR-backed schema.

**Priority:** Should **Status:** Not implemented — blocked; `objectStore.fetchCollection('attachment')`
has no corresponding OR register/schema anywhere in `lib/Settings/`.
Attachments are Nextcloud Files metadata reached per-publication via
`PublicationsController::attachments()`, not an OR object collection, so
there is no schema to declare `x-openregister-aggregations` on. Needs a
design decision (promote attachments to a real OR schema, or redesign these
widgets around the Files-metadata model) before this requirement can be
implemented; tracked in `dashboard-consume-or-aggregations`.

#### Scenario: unpublished widgets render their counts
- GIVEN the Nextcloud dashboard shows the opencatalogi widgets
- WHEN `UnpublishedAttachmentsWidget` and `UnpublishedPublicationsWidget` render
- THEN their counts MUST be sourced from OR schema aggregations, once attachments are modeled as an OR-backed schema

### Requirement: Directory management UI (DIR-012)
The system SHALL provide a directory management frontend: a `DirectorySideBar`,
an `AddDirectoryModal`, and a `ViewDirectoryModal`.

**Priority:** Should **Status:** Implemented

#### Scenario: directory management frontend is available
- GIVEN a user opens the directory view
- WHEN the directory UI loads
- THEN the `DirectorySideBar`, `AddDirectoryModal`, and `ViewDirectoryModal` MUST be available for managing directories

### Requirement: Listing management UI (LST-007)
The system SHALL provide listing management dialogs: an `EditListingModal` and
a `DeleteListingDialog`.

**Priority:** Should **Status:** Implemented

#### Scenario: listing management dialogs are available
- GIVEN a user manages a listing
- WHEN they edit or delete it
- THEN the `EditListingModal` and `DeleteListingDialog` MUST be available to perform those actions

## Change history

| ID | Title | Reason removed |
|----|-------|----------------|
| DSH-004 | Dashboard data endpoint returns basic status info | REMOVED — dead code (route exists but controller method was removed before this spec rewrite). Not restored. |

## Breaking Changes

| Breaking change | Old behaviour | New behaviour |
|---|---|---|
| Dashboard aggregate counts sourced from bespoke PHP | Widget loaded a publication count via `GET /api/publications?_limit=1000` | Widget sources counts from OR `x-openregister-aggregations` on the publications schema. The `_limit=1000` trick for counting is no longer permitted. |

## Data Model

### Listing Schema

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| catalogusId | string | Yes | ID of the catalog this listing belongs to (facetable) |
| title | string | Yes | Title of the listing (facetable) |
| summary | string | Yes | Brief description |
| description | string | No | Detailed description |
| search | string (URL) | No | Search API endpoint URL |
| publications | string (URL) | No | Publications API endpoint URL |
| directory | string (URL) | No | Directory URL for synchronization |
| status | enum | No | development, beta, stable, obsolete |
| lastSync | datetime | No | Timestamp of last synchronization (facetable) |
| integrationLevel | enum | No | none, connection, search (facetable) |
| default | boolean | No | Whether this is the default listing (facetable) |

## API Endpoints

### Dashboard

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/` | Serve SPA template (dashboard page) |

### Listings

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/listings` | List all listings (authenticated) |
| POST | `/api/listings` | Create new listing (authenticated) |
| POST | `/api/listings/sync` | Synchronize directories (authenticated) |
| POST | `/api/listings/add` | Add listing from URL (admin-only) |
| GET | `/api/listings/{id}` | Get listing by ID (public) |
| PUT | `/api/listings/{id}` | Update listing (admin-only, allow-listed fields) |
| DELETE | `/api/listings/{id}` | Delete listing (admin-only) |

### Directory

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/directory` | Get combined directory data (public) |
| POST | `/api/directory` | Sync with external directory URL (public) |

## References

- OR `x-openregister-aggregations` schema extension (upstream dependency)
- `.claude/audit-2026-05-03/02-spec-rewrite.md` (Stream 2 rationale)
- `openspec/changes/opencatalogi-adopt-or-abstractions/` (Phase 7 implementation change)
- ADR-022 — Apps consume OR abstractions
- ADR-031 — Schema-declarative business logic
