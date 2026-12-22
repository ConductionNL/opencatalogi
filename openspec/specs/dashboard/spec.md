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
<!-- @e2e exclude needs a second, external OpenCatalogi instance to connect to (external system) -->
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
<!-- @e2e exclude Application.php bootstrap registration, not observable in a page -->
- GIVEN the app is bootstrapped via Application.php
- WHEN registration runs
- THEN CatalogWidget, UnpublishedPublicationsWidget, and UnpublishedAttachmentsWidget MUST be registered as dashboard widgets

### Requirement: Application.php bootstrap registers event listeners for OpenRegister events (DSH-006)
Application.php bootstrap MUST register event listeners for OpenRegister events.

**Priority:** Must **Status:** Implemented

#### Scenario: OR event listeners are wired at bootstrap
<!-- @e2e exclude Application.php bootstrap registration of event listeners, server plumbing -->
- GIVEN the app is bootstrapped via Application.php
- WHEN registration runs
- THEN the OpenRegister event listeners MUST be registered so OR events reach the app

### Requirement: Application.php bootstrap registers tool registration listener for AI agents (DSH-007)
Application.php bootstrap MUST register the tool registration listener for AI agents.

**Priority:** Must **Status:** Implemented

#### Scenario: tool registration listener is wired at bootstrap
<!-- @e2e exclude Application.php bootstrap registration of the AI tool listener, server plumbing -->
- GIVEN the app is bootstrapped via Application.php
- WHEN registration runs
- THEN the AI-agent tool registration listener MUST be registered so the app can expose its tools

### Requirement: Application.php bootstrap loads vendor autoload for Composer dependencies (DSH-008)
Application.php bootstrap MUST load vendor autoload for Composer dependencies.

**Priority:** Must **Status:** Implemented

#### Scenario: vendor autoload is loaded at bootstrap
<!-- @e2e exclude Composer autoload at boot, server plumbing -->
- GIVEN the app is bootstrapped via Application.php
- WHEN the app boots
- THEN the Composer vendor autoload MUST be loaded so third-party dependencies resolve

### Requirement: List all listings with pagination (LST-001)
The system MUST list all listings with pagination.

**Priority:** Must **Status:** Implemented

#### Scenario: list listings with pagination
<!-- @e2e exclude HTTP contract of GET /api/listings; no page -->
- GIVEN multiple listings exist
- WHEN a GET request is made to `/api/listings`
- THEN the response MUST return the listings as a paginated collection

### Requirement: Get a single listing by ID (public endpoint) (LST-002)
The system MUST get a single listing by ID (public endpoint).

**Priority:** Must **Status:** Implemented

#### Scenario: fetch a single listing by ID
<!-- @e2e exclude HTTP contract of the anonymous GET /api/listings/{id}; no page -->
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
<!-- @e2e exclude HTTP contract of POST /api/listings (admin guard, field allow-list, SSRF check); API only -->
- GIVEN an authenticated admin with allow-listed listing data
- WHEN a POST request is made to `/api/listings`
- THEN a new listing MUST be created and returned

#### Scenario: non-admin creation is rejected
<!-- @e2e exclude HTTP contract of POST /api/listings (admin guard, field allow-list, SSRF check); API only -->
- GIVEN an authenticated non-admin user
- WHEN a POST request is made to `/api/listings`
- THEN the request MUST be rejected by the admin guard
- AND no listing MUST be created

#### Scenario: off-list fields are dropped
<!-- @e2e exclude HTTP contract of POST /api/listings (admin guard, field allow-list, SSRF check); API only -->
- GIVEN an authenticated admin
- WHEN a POST request is made to `/api/listings` including `statusCode`, `lastSync` or `available`
- THEN those fields MUST NOT be persisted on the created listing

#### Scenario: unsafe directory URL is rejected
<!-- @e2e exclude HTTP contract of POST /api/listings (admin guard, field allow-list, SSRF check); API only -->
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
<!-- @e2e exclude HTTP contract of PUT /api/listings/{id} incl. 403; API only -->
- GIVEN an existing listing
- AND an authenticated admin session
- WHEN a PUT request is made to `/api/listings/{id}` with changed fields
- THEN the listing MUST be updated and the updated representation returned

#### Scenario: non-admin update is rejected
<!-- @e2e exclude HTTP contract of PUT /api/listings/{id} incl. 403; API only -->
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
<!-- @e2e exclude HTTP contract of DELETE /api/listings/{id} incl. 403; API only -->
- GIVEN an existing listing
- AND an authenticated admin session
- WHEN a DELETE request is made to `/api/listings/{id}`
- THEN the listing MUST be removed and no longer appear in the listings collection

#### Scenario: non-admin delete is rejected
<!-- @e2e exclude HTTP contract of DELETE /api/listings/{id} incl. 403; API only -->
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
<!-- @e2e exclude IAppConfig keys on the server, not observable in a page -->
- GIVEN listing configuration is set
- WHEN it is stored
- THEN it MUST be persisted in IAppConfig as `listing_schema` and `listing_register`

### Requirement: Get combined directory data from all listings (DIR-001)
The system MUST get combined directory data from all listings.

**Priority:** Must **Status:** Implemented

#### Scenario: combined directory data is returned
<!-- @e2e exclude HTTP contract of GET /api/directory; no page -->
- GIVEN several listings exist
- WHEN a GET request is made to `/api/directory`
- THEN the response MUST return the combined directory data aggregated from all listings

### Requirement: Synchronize with an external directory URL (DIR-002)
The system MUST synchronize with an external directory URL (POST with directory
parameter).

**Priority:** Must **Status:** Implemented

#### Scenario: synchronize with an external directory URL
<!-- @e2e exclude server-to-server sync with an external directory URL (external system) -->
- GIVEN an external directory URL
- WHEN a POST request is made to `/api/directory` with the directory parameter
- THEN the system MUST synchronize listings from that external directory

### Requirement: Synchronize a specific listing's directory (admin-only) (DIR-003)

The system MUST allow synchronising a specific listing's directory (or all
directories when no id is given) via `POST /api/listings/sync`. On-demand
synchronisation triggers outbound HTTP fetches and MUST be admin-gated via
`#[AuthorizedAdminSetting]`; scheduled synchronisation for all users is
provided by the hourly cron (DIR-004), which does not pass through this
endpoint.

#### Scenario: admin syncs a listing's directory
<!-- @e2e exclude HTTP contract of POST /api/listings/sync incl. admin guard; API only -->
- GIVEN an existing listing with a directory URL
- AND an authenticated admin session
- WHEN a POST request is made to `/api/listings/sync` with the listing id
- THEN that directory MUST be synchronised and the results returned

#### Scenario: non-admin sync is rejected
<!-- @e2e exclude HTTP contract of POST /api/listings/sync incl. admin guard; API only -->
- GIVEN an authenticated non-admin session
- WHEN a POST request is made to `/api/listings/sync`
- THEN the request MUST be rejected by the admin guard
- AND no outbound fetch MUST be made

### Requirement: Synchronize all directories via cron (every hour) (DIR-004)
The system MUST synchronize all directories via cron (every hour).

**Priority:** Must **Status:** Implemented

#### Scenario: hourly cron synchronizes all directories
<!-- @e2e exclude hourly background job -->
- GIVEN the directory sync cron job is registered
- WHEN the hourly schedule fires
- THEN all directories MUST be synchronized

### Requirement: Add a new listing from a URL (admin-only) (DIR-005)

The system MUST allow an authenticated admin to add a new listing from a URL.
The admin requirement MUST be enforced by the controller via
`#[AuthorizedAdminSetting]` — a session-only guard (any authenticated user) is
NOT sufficient. Anonymous requests MUST be rejected with `403`. The
cross-instance broadcast-receive path remains the separate public
`POST /api/directory` endpoint (DIR-008); do not merge the two.

#### Scenario: admin adds a listing from a URL
<!-- @e2e exclude HTTP contract of POST /api/listings/add incl. 403; API only -->
- GIVEN a directory or publications URL
- AND an authenticated admin session
- WHEN a POST request is made to `/api/listings/add` with that URL
- THEN a listing MUST be created from the URL

#### Scenario: non-admin caller is rejected
<!-- @e2e exclude HTTP contract of POST /api/listings/add incl. 403; API only -->
- GIVEN a directory or publications URL
- AND an authenticated non-admin session
- WHEN a POST request is made to `/api/listings/add` with that URL
- THEN the request MUST be rejected by the admin guard
- AND no listing MUST be created

#### Scenario: unauthenticated caller is rejected
<!-- @e2e exclude HTTP contract of POST /api/listings/add incl. 403; API only -->
- GIVEN a directory or publications URL
- AND no user session
- WHEN a POST request is made to `/api/listings/add` with that URL
- THEN the response MUST be `403 Forbidden`
- AND no listing MUST be created

### Requirement: Anti-loop protection during broadcast sync cycles (DIR-006)
The system MUST provide anti-loop protection during broadcast sync cycles.

**Priority:** Should **Status:** Implemented

#### Scenario: broadcast cycle does not loop
<!-- @e2e exclude anti-loop rule inside the background broadcast sync -->
- GIVEN two instances broadcasting to each other
- WHEN a broadcast sync cycle runs
- THEN anti-loop protection MUST prevent the sync from re-triggering itself indefinitely

### Requirement: Broadcast this directory to external instances (cron every 4 hours) (DIR-007)
The system MUST broadcast this directory to external instances on a cron every 4 hours.

**Priority:** Should **Status:** Implemented

#### Scenario: directory is broadcast to external instances
<!-- @e2e exclude background job broadcasting to external instances -->
- GIVEN the broadcast cron job is scheduled every 4 hours
- WHEN the schedule fires
- THEN this directory MUST be broadcast to the known external instances

### Requirement: CORS support on directory endpoints (DIR-008)
The system MUST support CORS on directory endpoints.

**Priority:** Must **Status:** Implemented

#### Scenario: directory endpoints answer cross-origin requests
<!-- @e2e exclude CORS response headers, not observable in a page -->
- GIVEN an external instance calls a directory endpoint cross-origin
- WHEN the request is made to `/api/directory`
- THEN the response MUST include CORS headers so the cross-origin call succeeds

### Requirement: Publication endpoint auto-detection from directory URLs (DIR-009)
The system MUST support publication endpoint auto-detection from directory URLs.

**Priority:** Should **Status:** Implemented

#### Scenario: publication endpoint is auto-detected
<!-- @e2e exclude endpoint detection inside the background directory sync -->
- GIVEN a directory URL that exposes a publications endpoint
- WHEN the directory is synchronized
- THEN the system MUST auto-detect and record the publications endpoint URL

### Requirement: Listing staleness checking during directory sync (DIR-010)
The system MUST perform listing staleness checking during directory sync.

**Priority:** Should **Status:** Implemented

#### Scenario: stale listings are detected during sync
<!-- @e2e exclude staleness check inside the background directory sync -->
- GIVEN listings that have not been refreshed within the staleness window
- WHEN a directory sync runs
- THEN the system MUST check and flag the stale listings

### Requirement: Catalog-to-listing conversion during sync (DIR-011)
The system MUST perform catalog-to-listing conversion during sync.

**Priority:** Should **Status:** Implemented

#### Scenario: catalogs are converted to listings on sync
<!-- @e2e exclude catalog-to-listing conversion inside the background directory sync -->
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
- @e2e exclude covered by tests/vitest/shellWiring.spec.js::App.vue renders through CnAppRoot (vitest)

### Requirement: Dashboard overview view (DSH-010)
The system SHALL provide a `Dashboard.vue` overview whose counts are uncapped. The total and the concept, published and depublished KPIs MUST come from OpenRegister's ad-hoc count (`GET /api/objects/aggregations/{register}/{schema}/value?metric=count`): total, live (`publicationDate` on or before now) and ended (live and `depublicationDate` on or before now), giving concept = total - live, published = live - ended, depublished = ended. The "Publications by Category" chart MUST count each catalogue's register and schema pair the same way. A count that cannot be read MUST fall back to the totals of the status lists (see "Dashboard status lists show the newest publications per status").

**Priority:** Should **Status:** Implemented

#### Scenario: dashboard overview shows the publication count
<!-- @e2e exclude Count source; proven by tests/vitest/publicationStatusCounts.spec.js "counts total, live and ended at the same moment and derives the statuses" and src/views/dashboard/DashboardStatusCounts.spec.js "reads every count from the aggregation totals". -->

- **GIVEN** `Dashboard.vue` renders the overview with the publication register and schema configured
- **WHEN** it displays the total and the per-status KPI tiles
- **THEN** each count is read from OpenRegister's ad-hoc `value?metric=count` endpoint
- **AND** a zero count stays zero rather than falling back to the page

#### Scenario: more than one page of publications is counted in full
<!-- @e2e exclude Needs more than 1,000 seeded publications; proven live on 25 Nov 2026 (1,178 publications, KPI 1,178; archive tasks.md, Spec + verification) and by DashboardStatusCounts.spec.js "counts each category from the uncapped pair counts, not the fetched page". -->

- **GIVEN** a catalogue with more than 1,000 publications
- **WHEN** `Dashboard.vue` renders its KPI tiles and category chart
- **THEN** the KPI and the chart totals match the true totals

#### Scenario: a count cannot be read
<!-- @e2e exclude Failure path; proven by DashboardStatusCounts.spec.js "falls back to the fetched page without aggregation totals" and "counts the fetched page when no pair count could be read". -->

- **GIVEN** no register and schema are configured, or OpenRegister refuses a count
- **WHEN** the dashboard loads
- **THEN** the KPI tiles show the status lists' totals and the chart counts the listed publications instead

### Requirement: Dashboard status lists show the newest publications per status
The concept, published and depublished lists of `Dashboard.vue` SHALL each read only the newest 10 publications of their status (newest change first) from `GET /api/publications`, with the status as an exact OpenRegister filter: concept = `publicationDate[gt]=now` with `publicationDate[orNull]=true`; published = `publicationDate[lte]=now` and `depublicationDate[gt]=now` with `depublicationDate[orNull]=true`; depublished = `publicationDate[lte]=now` and `depublicationDate[lte]=now`. The dashboard MUST NOT read a page of up to 1,000 publications to fill them. A list whose status holds more publications than it shows SHALL offer a "Show all (n)" link to the publication list. The dashboard does not show an attachment count: no OpenRegister count of the publications' files exists, and summing the files of a bounded page undercounted past it (coordinator decision 7 Dec 2026, option a).

**Priority:** Should **Status:** Implemented

#### Scenario: a catalogue with a thousand publications
<!-- @e2e exclude Needs 1,000 seeded publications; proven live on the sandbox reference stack (7 Dec 2026, 1,020 publications: three reads of 10 rows) and by src/services/newestPublications.spec.js. -->

- **GIVEN** 206 concept, 608 published and 206 depublished publications
- **WHEN** the dashboard loads
- **THEN** it sends one read of 10 publications per status, not one read of 1,000
- **AND** each list shows its newest 10 with "Show all" and its status total

#### Scenario: a status read fails
<!-- @e2e exclude Failure path; proven by src/services/newestPublications.spec.js "leaves a status empty with an unknown total when its read fails". -->

- **GIVEN** OpenRegister refuses the read of one status
- **WHEN** the dashboard loads
- **THEN** that list shows its empty text and the other lists still show

### Requirement: Unpublished-content dashboard widgets (DSH-011)

The system SHALL provide two Nextcloud dashboard widgets, `UnpublishedPublicationsWidget` and `UnpublishedAttachmentsWidget` (titled Unpublished documents), that list what the signed-in user can read and is not yet public. A publication is not yet published when it has no publication date or one in the future and has not been withdrawn. A document is not yet published when its file on the publication has no published time or one in the future. Both widgets SHALL read `GET /api/dashboard/unpublished`, which applies the user's read rights, lists the newest first with a total, and bounds the search. A row SHALL open the publication in the app.

#### Scenario: unpublished widgets render their counts

- **GIVEN** an editor who can read three publications with no publication date
- **WHEN** the Nextcloud dashboard renders the two opencatalogi widgets
- **THEN** the Unpublished publications widget shows a total of three, read from `GET /api/dashboard/unpublished`
- **AND** neither widget fetches a full object collection to count client-side

#### Scenario: A scheduled publication shows up

- **GIVEN** an editor who can read a publication with a publication date next week
- **WHEN** the editor opens the Nextcloud dashboard
- **THEN** the Unpublished publications widget lists it
- **AND** clicking the row opens the publication page

#### Scenario: A document not yet published

- **GIVEN** a public publication with one file whose published time is empty
- **WHEN** the editor opens the Nextcloud dashboard
- **THEN** the Unpublished documents widget lists that file with its publication's title

#### Scenario: A withdrawn publication is not listed

- **GIVEN** a publication whose depublication date has passed
- **WHEN** the editor opens the Nextcloud dashboard
- **THEN** it is not in the Unpublished publications widget

#### Scenario: Another catalogue's draft stays hidden

- **GIVEN** a draft publication in a catalogue the user cannot read
- **WHEN** the user opens the Nextcloud dashboard
- **THEN** neither widget lists it and neither total counts it
- @e2e exclude covered by tests/Unit/Service/UnpublishedOverviewServiceTest.php::testEveryReadHasRbacOnAndTheNewestFirst, both widget reads (list and total) go through OpenRegister with RBAC on, so an unreadable catalogue's draft is neither listed nor counted (phpunit)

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
- @e2e exclude covered by tests/vitest/shellWiring.spec.js::listing dialogs are mounted where they are opened, with src/modals/directory/EditListingModal.spec.js and src/dialogs/listing/DeleteListingDialog.spec.js (vitest, jest)

### Requirement: A Dashboard without OpenCatalogi widgets loads none of their code

OpenCatalogi's Nextcloud Dashboard widgets SHALL load their components, Vue,
the shared nextcloud-vue chunk and the library stylesheet only when the
Dashboard draws an OpenCatalogi widget. The script every Dashboard loads for
them SHALL only register the widget ids with `OCA.Dashboard`.

#### Scenario: No OpenCatalogi widget on the layout

- **GIVEN** a user whose Dashboard layout holds no OpenCatalogi widget
- **WHEN** the Dashboard loads
- **THEN** opencatalogi-shared-nc-vue.js, opencatalogi-shared-vendor.js and css/nextcloud-vue.css of opencatalogi are not requested

#### Scenario: An OpenCatalogi widget on the layout

- **GIVEN** a user whose Dashboard layout holds the catalogs widget
- **WHEN** the Dashboard draws it
- **THEN** the widgets module loads, the library stylesheet is linked once, and the widget renders as before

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
