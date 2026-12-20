---
status: done
or_dep: outbound-webhook-policy
audit_ref: .claude/audit-2026-05-03/04-hardcoded.md
---

# Federation

> **Broadcast delivery (29 Nov 2026):** federation broadcasts are delivered
> through OpenRegister's webhooks (`WebhookService::dispatchTo()`, one shared
> `opencatalogi.federation.broadcast` row) and retried by that row's retry
> policy. The app-local retry loop and its config keys
> (`broadcast_max_retries`, `broadcast_request_timeout`) are removed. Built by
> [opencatalogi-delegate-broadcast-to-or-webhooks](../../changes/opencatalogi-delegate-broadcast-to-or-webhooks/); FED-OR-001 and FED-OR-002 below are that change's requirements.
>
> Upstream dependency: OR per-target webhook delivery (openregister#11418).

## Purpose

aggregation logic (async Guzzle HTTP, facet merging, result sorting) with no
browser-observable UI surface; covered by Newman API tests instead.

Federation enables opencatalogi to aggregate publications from both local
catalogs and external (federated) OpenCatalogi instances into a unified search
interface. After Phase 8:

- Retry attempts, timeout, and dead-letter behaviour for outbound federation
  broadcasts follow the retry policy of OpenRegister's
  `opencatalogi.federation.broadcast` webhook. opencatalogi does not hard-code
  or configure retry counts, jitter or backoff intervals; administrators read
  each peer's last delivery in the admin settings (FED-OR-002).
- The search aggregation (fanning out `zoeken-filteren` calls per catalog
  context, merging results and facets) remains a legitimate in-app
  orchestration with no OR leaf equivalent.

## Requirements

### Requirement: broadcast delegates to OR webhooks (FED-OR-001)

OpenCatalogi MUST deliver federation broadcasts via OpenRegister's
`WebhookService` and MUST NOT implement an app-local retry schedule. Outbound
delivery, retry timing, jitter and the dead-letter threshold come from the
retry policy of the shared `opencatalogi.federation.broadcast` `Webhook` row,
as enforced by OpenRegister. Where OpenRegister offers no per-target delivery,
and for a host on the dev federation allowlist, the broadcast is delivered
directly: one POST with a fixed 30 s timeout and no retry, with a warning that
this path is deprecated.

**Priority:** Must **Status:** Implemented (`BroadcastService::enqueueBroadcast()`,
`Broadcast\BroadcastWebhook`; tests `BroadcastDelegationTest`,
`BroadcastWebhookTest`)

#### Scenario: enqueue replaces synchronous dispatch
<!-- @e2e exclude BroadcastService delegation to OpenRegister webhooks, server plumbing -->
- **GIVEN** an OC instance whose OpenRegister delivers per target
- **AND** a target URL that passes the pre-flight SSRF guard
- **WHEN** `BroadcastService::enqueueBroadcast($url, $directoryUrl)` is called
- **THEN** `WebhookService::dispatchTo()` is called exactly once for that URL
  with event `opencatalogi.federation.broadcast` and today's
  `{directory, timestamp, source}` body
- **AND** nothing is posted by the app itself

#### Scenario: pre-flight SSRF guard short-circuits before delegation
<!-- @e2e exclude BroadcastService delegation to OpenRegister webhooks, server plumbing -->
- **GIVEN** a target URL pointing at a metadata IP or an unallowlisted private
  IP
- **WHEN** `enqueueBroadcast` is called
- **THEN** `assertSafeOutboundUrl()` throws **before** any OR call
- **AND** no `WebhookLog` row is created for the rejected URL

### Requirement: broadcast pre-flight SSRF guard (FED-OR-001)

`BroadcastService` MUST validate every outbound URL through
`assertSafeOutboundUrl()` **before** delegating to OR. OR's own SSRF validation
at dispatch time is defence-in-depth, not the primary check. The OC-local
allowlist (`local_federation_hosts` app-config key) MUST continue to govern
dev/test exceptions.

**Priority:** Must **Status:** Implemented (tests
`BroadcastServiceTest::testEnqueueBroadcastRejectsUnsafeUrlBeforeDelivery`,
`::testEnqueueBroadcastRefusesPlainHttpToAPublicHost`,
`::testEnqueueBroadcastLetsAnAllowlistedDevHostThroughOnHttp`)

#### Scenario: allowlist permits dev http hosts
<!-- @e2e exclude outbound-URL guard inside the broadcast service, a security property with no page -->
- **GIVEN** `local_federation_hosts` includes `nc-fed-1,nc-fed-2`
- **WHEN** `enqueueBroadcast("http://nc-fed-2/...", ...)` is called
- **THEN** pre-flight succeeds even though the scheme is http

#### Scenario: scheme/host rejection happens locally
<!-- @e2e exclude outbound-URL guard inside the broadcast service, a security property with no page -->
- **GIVEN** no allowlist override matches the URL
- **WHEN** `enqueueBroadcast("http://example.org/...", ...)` is called
- **THEN** pre-flight rejects with the existing SSRF error
- **AND** no OR call is made

### Requirement: no app-local retry maths (FED-OR-001)

`lib/Service/BroadcastService.php` MUST NOT contain code that computes a retry
delay, jitter window, max-attempt count, or wall-clock retry cap. All such
values MUST be governed by the retry policy of the `Webhook` row used for
`opencatalogi.federation.broadcast` events.

**Priority:** Must **Status:** Implemented (test
`BroadcastServiceTest::testNoAppLocalRetrySettingsRemain`)

#### Scenario: legacy constants are removed
<!-- @e2e exclude source-code property of BroadcastService.php, not observable in a page -->
- **GIVEN** the source after this change
- **WHEN** `lib/Service/BroadcastService.php` is read
- **THEN** none of `DEFAULT_MAX_RETRIES`, `MAX_RETRY_WALL_SECONDS`,
  `CONFIG_MAX_RETRIES`, `CONFIG_REQUEST_TIMEOUT`, `getMaxRetries`,
  `getRequestTimeout` are present
- **AND** no `sleep(...)` call exists in any retry path

### Requirement: dead-letter visibility (FED-OR-002)

OpenCatalogi MUST NOT define its own dead-letter store. Dead-letter state for
federation broadcasts MUST be the `WebhookLog` rows OR produces when the
configured retry policy is exhausted. OpenCatalogi MUST expose those rows to
admins via `GET /api/federation/broadcasts` and a settings UI surface: the
"Broadcasts" block in the admin settings' Federation sync section.

**Priority:** Must **Status:** Implemented (`FederationBroadcastsController`,
`Broadcast\BroadcastStatus`, `src/views/settings/FederationBroadcastsView.vue`;
tests `FederationBroadcastsControllerTest`, `BroadcastStatusTest`,
`FederationBroadcastsView.spec.js`. The Newman dead-letter phase is
`tests/federation/broadcast-delivery.postman_collection.json`, run by
`run-federation-tests.sh` as Phase 11: the rig sets `local_federation_delegate`,
which counts only while the dev allowlist is set and hands the allowlisted
peers to OpenRegister on a broadcast row that allows private targets
(`FederationHostPolicy::delegatesAllowlistedHosts()`, `FederationHostPolicyTest`,
`BroadcastDelegationTest`, `BroadcastWebhookTest`). Green on the docker rig
since 5 Dec 2026, with OpenRegister #11934 (a refused connection is retried,
a retried row is not sent again): the closed-port peer logs attempts 1, 2 and
3 and then reads as a dead letter.)

#### Scenario: dead-letter row is admin-visible
<!-- @e2e exclude HTTP contract of GET /api/federation/broadcasts incl. 403; API only -->
- **GIVEN** an unreachable peer URL has been broadcast to and OR's retry
  policy has been exhausted
- **WHEN** an admin requests `GET /api/federation/broadcasts`
- **THEN** the response includes a row with `status: "dead-letter"`,
  `attempts`, `lastError`, and the target URL
- **AND** the row originated from `WebhookLog` in OR, not from a separate
  OC-local table

#### Scenario: non-admin is rejected
<!-- @e2e exclude HTTP contract of GET /api/federation/broadcasts incl. 403; API only -->
- **GIVEN** a non-admin authenticated user
- **WHEN** they request `GET /api/federation/broadcasts`
- **THEN** the response is `403` and no broadcast data leaks

### Requirement: List all publications from local and federated sources (FED-001)

The system MUST list all publications from local and federated sources with
merged pagination. Federated results are obtained by calling OR's
`zoeken-filteren` per catalog context (see [search/spec.md](../search/spec.md)).

**Priority:** Must **Status:** Implemented

#### Scenario: list publications across sources
<!-- @e2e exclude federated public API aggregation across remote instances (external systems); no page -->

- **GIVEN** local catalogs and one or more federated instances are configured,
- **WHEN** a client requests the publication list,
- **THEN** the response MUST include publications from local and federated sources with merged pagination.

### Requirement: Retrieve a single publication by ID from local or federated sources (FED-002)

The system MUST retrieve a single publication by ID from either a local catalog or a federated source.

**Priority:** Must **Status:** Implemented

#### Scenario: retrieve a single publication
<!-- @e2e exclude federated public API lookup across remote instances (external systems); no page -->

- **GIVEN** a publication ID that exists locally or on a federated instance,
- **WHEN** a client requests that publication,
- **THEN** the system MUST return the publication regardless of which source holds it.

### Requirement: Retrieve outgoing relations (uses) with federation support (FED-003)

The system MUST retrieve a publication's outgoing relations (uses), resolving related publications across local and federated sources.

**Priority:** Must **Status:** Implemented

#### Scenario: retrieve outgoing relations
<!-- @e2e exclude federated public API relations across remote instances (external systems); no page -->

- **GIVEN** a publication that references other publications,
- **WHEN** a client requests its outgoing relations,
- **THEN** the system MUST return the used publications, including those on federated instances.

### Requirement: Retrieve incoming relations (used-by) with federation support (FED-004)

The system MUST retrieve a publication's incoming relations (used-by), resolving referencing publications across local and federated sources.

**Priority:** Must **Status:** Implemented

#### Scenario: retrieve incoming relations
<!-- @e2e exclude federated public API relations across remote instances (external systems); no page -->

- **GIVEN** a publication referenced by other publications,
- **WHEN** a client requests its incoming relations,
- **THEN** the system MUST return the referencing publications, including those on federated instances.

### Requirement: Retrieve publication attachments from local or federated sources (FED-005)

The system MUST retrieve a publication's attachments from either a local catalog or a federated source.

**Priority:** Must **Status:** Implemented

#### Scenario: retrieve attachments
<!-- @e2e exclude federated public API attachments from remote instances (external systems); no page -->

- **GIVEN** a publication with attachments held locally or on a federated instance,
- **WHEN** a client requests its attachments,
- **THEN** the system MUST return the attachment list from the holding source.

### Requirement: Download publication files from local or federated sources (FED-006)

The system MUST allow downloading a publication's files from either a local catalog or a federated source.

**Priority:** Must **Status:** Implemented

#### Scenario: download a federated file
<!-- @e2e exclude federated file streaming from remote instances (external systems); no page -->

- **GIVEN** a publication file held on a local or federated source,
- **WHEN** a client requests the download,
- **THEN** the system MUST stream the file from the holding source.

### Requirement: All federation endpoints must be public (FED-007)

All federation endpoints MUST be public (`@PublicPage`, `@NoCSRFRequired`,
`@NoAdminRequired`).

**Priority:** Must **Status:** Implemented

#### Scenario: anonymous access to federation endpoints
<!-- @e2e exclude anonymous HTTP access to federation endpoints, an API authorization contract -->

- **GIVEN** an unauthenticated client,
- **WHEN** it calls any federation endpoint,
- **THEN** the request MUST be served (endpoints declare `@PublicPage`, `@NoCSRFRequired`, `@NoAdminRequired`).

### Requirement: Federation aggregation uses async HTTP requests to remote directories (FED-008)

Federation aggregation SHOULD use async HTTP requests (GuzzleHttp promises) to remote directories, and MUST aggregate the responses into a single result set.

**Priority:** Should **Status:** Implemented

#### Scenario: parallel aggregation across directories
<!-- @e2e exclude parallel async HTTP fan-out on the server, a timing property not observable in a page -->

- **GIVEN** multiple remote directories are configured,
- **WHEN** a federated query runs,
- **THEN** the aggregation MUST issue the remote calls in parallel (async GuzzleHttp promises) and merge their responses.

### Requirement: Directory listings provide the directory URLs for remote instances (FED-009)

Directory listings MUST provide the directory URLs used to reach remote OpenCatalogi instances.

**Priority:** Must **Status:** Implemented

#### Scenario: directory listing exposes remote URLs
<!-- @e2e exclude HTTP contract of the directory listing read by remote instances; no page -->

- **GIVEN** remote instances are registered in the directory,
- **WHEN** a client reads a directory listing,
- **THEN** each entry MUST expose the directory URL for the remote instance.

### Requirement: Listings with `integrationLevel: "search"` included in federated search (FED-010)

Listings whose `integrationLevel` is `"search"` MUST be included in the federated search fan-out.

**Priority:** Should **Status:** Implemented

#### Scenario: search-level listing participates in federated search
<!-- @e2e exclude server-side federated search fan-out to remote instances (external systems) -->

- **GIVEN** a listing with `integrationLevel: "search"`,
- **WHEN** a federated search runs,
- **THEN** that listing MUST be queried as part of the search fan-out.

### Requirement: Sort merged results by relevance score (`_score`) (FED-011)

Merged federated results MUST be sorted by relevance score (`_score`) in descending order.

**Priority:** Should **Status:** Implemented

#### Scenario: merged results ordered by score
<!-- @e2e exclude server-side merge order of federated results from remote instances (external systems) -->

- **GIVEN** results returned from multiple sources with `_score` values,
- **WHEN** the results are merged,
- **THEN** they MUST be ordered by descending `_score`.

### Requirement: All federation publication endpoints have corresponding routes (FED-012)

All federation publication endpoints MUST have corresponding routes in
`appinfo/routes.php`.

**Priority:** Must **Status:** Implemented

#### Scenario: federation endpoints are routed
<!-- @e2e exclude route table in appinfo/routes.php, not observable in a page -->

- **GIVEN** the documented federation publication endpoints,
- **WHEN** the app's routes are loaded,
- **THEN** each endpoint MUST have a corresponding entry in `appinfo/routes.php`.

### Requirement: The installation announces itself to the directories it knows (FED-013)

A background job MUST post this installation's directory address to every
directory it knows, every four hours. The broadcast MUST skip an address that
points at the installation itself. A receiving installation MUST accept the
announcement on `POST /api/directory` and synchronise the sender's directory,
so its catalogues appear as listings.

**Priority:** Should **Status:** Implemented

#### Scenario: a known directory learns about this installation
<!-- @e2e exclude background broadcast job posting to a remote directory (external system) -->

- **GIVEN** an installation with one known remote directory
- **WHEN** the broadcast job runs
- **THEN** the remote directory MUST receive a POST on `/api/directory` naming this installation's directory address

#### Scenario: no broadcast to itself
<!-- @e2e exclude background broadcast job posting to a remote directory (external system) -->

- **GIVEN** the list of known directories contains this installation's own address
- **WHEN** the broadcast job runs
- **THEN** no request MUST be sent to that address

### Requirement: Federation refuses addresses that are not allowed (FED-014)

Before it adds or synchronises a directory, the app MUST resolve the address
and MUST refuse it when it points at a loopback, link-local (including the
169.254.169.254 metadata address), private or reserved network. Internal
directories MUST only be allowed when an administrator switches on
`allow_internal_directories`, or names the host in `local_federation_hosts`.

**Priority:** Must **Status:** Implemented

#### Scenario: an internal address is refused

- **GIVEN** `allow_internal_directories` is off and `local_federation_hosts` is empty
- **WHEN** an administrator adds a directory whose host resolves to 10.0.0.5
- **THEN** the request MUST be refused and no listing MUST be created
- @e2e exclude covered by tests/Unit/Service/DirectoryServiceTest.php::testPrivateAddressIsRefusedByDefault (phpunit)

#### Scenario: an allowlisted development host is accepted
<!-- @e2e exclude needs a reachable second instance on the allowlisted host (external system) -->

- **GIVEN** `local_federation_hosts` names the host `fed2.local`
- **WHEN** an administrator adds the directory `http://fed2.local/apps/opencatalogi/api/directory`
- **THEN** the directory MUST be synchronised

### Requirement: The installation publishes a directory of its own catalogues (REQ-CVS-005)

`GET /api/directory` MUST answer without sign-in with one entry per catalogue of
this installation that a reader may see, each carrying the catalogue's title,
summary, organisation and the address of its publications, next to the
listings it learned from other directories. Another installation that adds this
address MUST get these catalogues as listings.

#### Scenario: A neighbour reads our catalogues
<!-- @e2e exclude Server-side directory assembly; covered by PHPUnit DirectoryGetDirectoryTest::testTheDirectoryCarriesEveryOwnCatalogueWithItsPublicationsAddress, and the anonymous access by DirectoryController's public-page posture. -->

- **GIVEN** an installation with public catalogues "Woo-verzoeken" and "Raadsstukken"
- **WHEN** an anonymous client requests `GET /index.php/apps/opencatalogi/api/directory`
- **THEN** the answer holds an entry for each, with its title and the address of its publications

#### Scenario: Another installation adds our directory
<!-- @e2e exclude Needs two live installations; the reading side is covered by PHPUnit DirectorySyncDirectoryTest. -->

- **GIVEN** the same installation
- **WHEN** a second installation adds its directory address
- **THEN** "Woo-verzoeken" and "Raadsstukken" appear as listings on the second installation

### Requirement: A federated result opens inside the app (REQ-FOR-001)

Selecting a publication of another organisation in the federated search SHALL open a page inside this app with the publication's title, summary, description, organisation, publication date and source instance. It SHALL NOT open a new browser tab.

#### Scenario: A reader opens a neighbouring municipality's decision
<!-- @e2e exclude needs a second, federated OpenCatalogi instance as the source (external system) -->

- **GIVEN** a federated search result from another instance
- **WHEN** a signed-in user selects it on the Search page
- **THEN** the remote publication's page opens in the app with its metadata and the name of the source organisation
- **AND** no new tab opens

### Requirement: The attachments of a remote publication are listed from the source (REQ-FOR-002)

`GET /api/federation/publications/{id}/attachments` SHALL return the local attachments for a local publication and the source instance's attachments for a remote one, read from the source at the time of the request. Each remote attachment SHALL keep the source's download URL. The call to the source SHALL pass the outbound URL guard and SHALL ask the source not to aggregate further.

#### Scenario: Attachments of a remote publication
<!-- @e2e exclude HTTP contract of GET /api/federation/publications/{id}/attachments incl. the SSRF refusal; API only -->

- **GIVEN** a publication held by another instance with two attachments
- **WHEN** a reader calls `GET /api/federation/publications/{id}/attachments` on this instance
- **THEN** the answer lists both attachments with the other instance's download URLs

#### Scenario: A directory entry that points at a private address
<!-- @e2e exclude HTTP contract of GET /api/federation/publications/{id}/attachments incl. the SSRF refusal; API only -->

- **GIVEN** a listing whose directory URL resolves to a private address
- **WHEN** the attachments of a publication from that listing are requested
- **THEN** no request is sent to that address and the answer says the source could not be read

### Requirement: The page links correctly to the source (REQ-FOR-003)

The remote publication's page SHALL offer an "Open at the source" link that uses the source app's page route for the publication when its catalogue is known, and the source app's root otherwise. The link SHALL NOT use a hash route.

#### Scenario: A reader wants the original page
<!-- @e2e exclude THEN is a page on another, federated instance (external system) -->

- **GIVEN** a remote publication whose catalogue slug is `besluiten` on the source
- **WHEN** the reader follows Open at the source
- **THEN** the browser opens `/index.php/apps/opencatalogi/publications/besluiten/{id}` on the source instance

### Requirement: A listing records its last successful sync apart from its last attempt (REQ-FLS-001)

Each directory listing SHALL record when it last synchronised successfully and, when the last attempt failed, the error. A failed attempt SHALL update the last attempt time and the error but SHALL NOT change the last success. A stored error SHALL NOT contain credentials or URL query strings.

#### Scenario: A peer goes down after working
<!-- @e2e exclude stored fields written by the hourly background sync -->

- **GIVEN** a listing that synchronised successfully on Monday
- **WHEN** the hourly sync on Tuesday gets a timeout from the peer
- **THEN** the listing's last success is still Monday
- **AND** its last attempt is Tuesday with the timeout as its error

#### Scenario: A token in an error message
<!-- @e2e exclude stored fields written by the hourly background sync -->

- **GIVEN** a peer URL that carries `?token=abc` and a failing sync
- **WHEN** the error is stored on the listing
- **THEN** the stored error contains no query string

### Requirement: The directory page shows when each connection last worked (REQ-FLS-002)

The directory page SHALL show for each listing the last successful sync, the last attempt when it differs, and the error of a failed last attempt. A listing that never succeeded SHALL say so. The status text for screen readers SHALL include the last success.

#### Scenario: An administrator checks a failing peer

- **GIVEN** a listing whose last attempt failed and whose last success was two days ago
- **WHEN** the administrator opens the Directory page
- **THEN** the listing's row shows the last successful sync two days ago, the failed last attempt and its error

#### Scenario: A new peer that never answered

- **GIVEN** a listing added today whose first sync failed
- **WHEN** the administrator opens the Directory page
- **THEN** the row says it never synchronised successfully

### Requirement: An administrator re-syncs one listing from its row (REQ-FLS-003)

For administrators, each listing row SHALL offer Sync now, which runs the single-listing sync and refreshes the row with the result. Users who are not administrators SHALL NOT see it.

#### Scenario: An administrator retries after the peer is back
<!-- @e2e exclude needs a remote peer that answers the sync (external system) -->

- **GIVEN** a failing listing whose peer is reachable again
- **WHEN** the administrator presses Sync now on its row
- **THEN** the row shows a last successful sync of just now and no error

#### Scenario: A user who is not an administrator

- **GIVEN** a signed-in user without admin rights on the Directory page
- **WHEN** the page renders
- **THEN** no Sync now button is shown


### Requirement: A peer's answer is reused for the same query for a minute (REQ-FPC-001)

The federated publications listing SHALL keep each peer directory's usable answer in the distributed cache for 60 seconds, keyed on the full request (endpoint, query and request headers). A request with the same key within that time SHALL be answered from the cache without calling the peer. A failed peer answer SHALL NOT be cached. Local publications SHALL NOT be cached. Without a distributed cache every request SHALL call the peers.

#### Scenario: The same query twice within a minute calls the peer once
<!-- @e2e exclude server-side 60-second cache of peer answers, a timing property not observable in a page -->

- GIVEN a peer directory that answers a federated publications query
- WHEN the same query is made twice within 60 seconds
- THEN the peer is called once
- AND both answers hold the same remote publications

#### Scenario: Another query, page or language calls the peer
<!-- @e2e exclude server-side 60-second cache of peer answers, a timing property not observable in a page -->

- GIVEN a peer answer is cached for one query
- WHEN a query with other parameters, another page or another `Accept-Language` is made
- THEN the peer is called for it

#### Scenario: A failed peer is asked again
<!-- @e2e exclude server-side 60-second cache of peer answers, a timing property not observable in a page -->

- GIVEN a peer that answered the previous request with an error
- WHEN the same query is made again
- THEN the peer is called again and a usable answer is cached

#### Scenario: Local rows stay fresh
<!-- @e2e exclude server-side 60-second cache of peer answers, a timing property not observable in a page -->

- GIVEN a publication was published locally a moment ago
- WHEN the federated listing is requested within the minute of a cached peer answer
- THEN the new local publication is in the answer


## Change history

| ID | Title | Reason removed |
|----|-------|----------------|
| (BroadcastService class constants) | `BroadcastService::MAX_RETRIES = 3` and `REQUEST_TIMEOUT = 30` as hardcoded PHP constants | REMOVED. They became the admin-config keys `broadcast_max_retries` / `broadcast_request_timeout` (ADR-022), which [opencatalogi-delegate-broadcast-to-or-webhooks](../../changes/opencatalogi-delegate-broadcast-to-or-webhooks/) removed in turn: the retry count and timeout are the OpenRegister webhook's retry policy. |
| (app-local backoff maths) | Any PHP code in BroadcastService computing delay, jitter, or backoff interval | REMOVED by [opencatalogi-delegate-broadcast-to-or-webhooks](../../changes/opencatalogi-delegate-broadcast-to-or-webhooks/) (`sendBroadcastRequest()`, its wall-time cap and backoff, `Broadcast\BroadcastAttempt`); consume OR per ADR-022. |

## Breaking Changes

| Breaking change | Old behaviour | New behaviour |
|---|---|---|
| `BroadcastService::MAX_RETRIES` constant and `broadcast_max_retries` key removed | PHP class constant `3`, later the app-config key | The `opencatalogi.federation.broadcast` webhook's retry policy (3 attempts, exponential); `occ config:app:delete opencatalogi broadcast_max_retries` clears a stored value |
| `BroadcastService::REQUEST_TIMEOUT` constant and `broadcast_request_timeout` key removed | PHP class constant `30`, later the app-config key | The webhook row's 30 s timeout; direct delivery uses a fixed 30 s; `occ config:app:delete opencatalogi broadcast_request_timeout` clears a stored value |
| Backoff maths removed | App-local retry delay computation in a synchronous loop | Removed by [opencatalogi-delegate-broadcast-to-or-webhooks](../../changes/opencatalogi-delegate-broadcast-to-or-webhooks/); delay, jitter and dead letter are OpenRegister's webhook retry policy, visible per peer in the admin settings |

## API Endpoints

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/federation/publications` | List publications from all sources (local + federated) — delegates to `zoeken-filteren` |
| GET | `/api/federation/publications/{id}` | Get single publication from any source |
| GET | `/api/federation/publications/{id}/uses` | Get outgoing relations with federation |
| GET | `/api/federation/publications/{id}/used` | Get incoming relations with federation |
| GET | `/api/federation/publications/{id}/attachments` | Get attachments from any source |
| GET | `/api/federation/publications/{id}/download` | Download files from any source |

All six endpoints use `@PublicPage`, `@NoCSRFRequired`, `@NoAdminRequired` annotations.

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/federation/broadcasts` | Administrators only (`#[AuthorizedAdminSetting]`): `{delegated, results}`, one line per peer from OpenRegister's delivery log (`url`, `status` delivered, retrying or dead-letter, `attempts`, `nextRetryAt`, `lastError`, `statusCode`, `at`), dead letters first (FED-OR-002) |

## References

- OR outbound webhook retry policy (upstream dependency)
- `.claude/audit-2026-05-03/04-hardcoded.md` (Stream 4 — hardcoded constants rationale)
- `openspec/changes/opencatalogi-adopt-or-abstractions/` (Phase 8 implementation change)
- `openspec/specs/admin-settings/spec.md` (the removed broadcast keys)
- `openspec/specs/search/spec.md` (zoeken-filteren delegation for federated search)
- ADR-022 — Apps consume OR abstractions
