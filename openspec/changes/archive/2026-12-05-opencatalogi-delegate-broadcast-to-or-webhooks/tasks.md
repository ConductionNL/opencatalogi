# Tasks: opencatalogi-delegate-broadcast-to-or-webhooks

## Implementation Tasks

### Task 1: Introduce BroadcastResult value object + enqueueBroadcast adapter
- **spec_ref**: `openspec/changes/opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-broadcast-delegates-to-or-webhooks-fed-or-001`
- **files**: `lib/Service/BroadcastService.php`, `lib/Service/Broadcast/BroadcastResult.php`, `tests/Unit/Service/BroadcastServiceTest.php`
- **acceptance_criteria**:
  - GIVEN a call to `enqueueBroadcast($url, $directoryUrl)` WHEN OR is installed THEN `BroadcastResult` with status `enqueued` is returned
  - GIVEN a call to `enqueueBroadcast($url, $directoryUrl)` WHEN OR is absent THEN a deprecation warning is logged and the legacy sync path is used (transition only)
  - GIVEN the new adapter THEN the existing `broadcast()` public method's `array<string,bool>` return remains usable for legacy callers
- [x] Implement (29 Nov 2026, b-opencatalogi: `enqueueBroadcast()` answers `enqueued` when OpenRegister queued the delivery; when OpenRegister offers no per-target delivery the broadcast is delivered directly and a warning says that path is deprecated; `broadcast()` still answers `array<string,bool>`)
- [x] Test (`tests/Unit/Service/Broadcast/BroadcastDelegationTest.php`: queued once and nothing posted, a refused queue falls back to direct delivery, the deprecation warning without per-target delivery, no adapter; `BroadcastServiceTest` unchanged and green)

### Task 2: Wire enqueueBroadcast to OR's WebhookService::triggerWebhookForEvent
> 27 Nov 2026 (b-opencatalogi), needed a decision; 29 Nov 2026: option (b) built, see the ticks below. OpenRegister `development` has no `WebhookService::triggerWebhookForEvent($event, $payload, $url)`. Its `dispatchEvent()` fans an event out to every stored `Webhook` row subscribed to it, each with its own fixed URL. A broadcast goes to one peer URL at a time. Options: (a) one `Webhook` row per peer directory URL, created and pruned as listings change, then `dispatchEvent()` with a filter on the peer; (b) ask OpenRegister for a per-target enqueue (`WebhookDeliveryJob` with an ad-hoc URL and the event's retry policy); (c) keep the app's own delivery, and move only the retry onto a Nextcloud queued job. Recommendation: (b), because (a) turns every federation peer into a stored webhook an administrator sees and can edit. Tasks 2, 3, 5 and 6 wait for that choice.
- **spec_ref**: `openspec/changes/opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-broadcast-delegates-to-or-webhooks-fed-or-001`
- **files**: `lib/Service/BroadcastService.php`, `lib/AppInfo/Application.php`
- **acceptance_criteria**:
  - GIVEN `enqueueBroadcast($url, $directoryUrl)` is called WHEN OR is installed THEN `WebhookService::triggerWebhookForEvent('opencatalogi.federation.broadcast', payload, $url)` is called exactly once
  - GIVEN the call THEN payload contains `{directory, timestamp, source}` matching today's POST body
  - GIVEN the call THEN the `User-Agent` is forwarded as `OpenCatalogi-Broadcast/<version>` (preserved from legacy path)
- [x] Implement (29 Nov 2026, b-opencatalogi: option (b) taken, it was the lane's recommendation and a technical choice. OpenRegister gains per-target delivery in openregister#11418 (`WebhookService::dispatchTo(Webhook, WebhookEvent, string $url)`, change `webhook-delivers-to-a-named-target`), the name used here instead of `triggerWebhookForEvent`. `lib/Service/Broadcast/BroadcastWebhook.php` calls it once per peer with event `opencatalogi.federation.broadcast`; the payload is today's `{directory, timestamp, source}`, sent unwrapped (`payloadAsIs`) so peers keep reading `directory`; the row carries `User-Agent: OpenCatalogi-Broadcast/<version>`. A dev-allowlisted host stays on direct delivery, because OpenRegister's outbound guard refuses its private address. Until #11418 is on OpenRegister main, `available()` is false and nothing changes on a live instance.)
- [x] Test (`tests/Unit/Service/Broadcast/BroadcastWebhookTest.php::testEnqueueDispatchesOnceToThePeer`, `::testARefusalAnswersFalse`; `BroadcastDelegationTest::testABroadcastIsQueuedOnOpenRegisterWhenItDeliversPerTarget` asserts the body and the User-Agent)

### Task 3: Lazy-create the shared "opencatalogi.federation.broadcast" Webhook row
- **spec_ref**: `openspec/changes/opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-broadcast-delegates-to-or-webhooks-fed-or-001`
- **files**: `lib/Service/BroadcastService.php`
- **acceptance_criteria**:
  - GIVEN no Webhook row exists for event `opencatalogi.federation.broadcast` WHEN `enqueueBroadcast` is first called THEN one is created with the configured retry policy and persisted
  - GIVEN the row already exists THEN no duplicate is created
  - GIVEN concurrent first-calls THEN row creation is idempotent (catch unique constraint, re-query)
- [x] Implement (`BroadcastWebhook::template()`: the row is found by the broadcast event and `perTargetDelivery`, created on first use with exponential retries, 3 attempts and a 30 s timeout, its User-Agent kept current; a failed create reads again, so concurrent first calls end on one row)
- [x] Test (`BroadcastWebhookTest::testTheFirstBroadcastCreatesTheSharedRow`, `::testAnExistingRowIsReusedAndNoDuplicateIsCreated`, `::testAConcurrentFirstCreateReadsTheWinnersRow`, `::testAFailedCreateWithNoRowThrows`, `::testAnOlderUserAgentIsUpdated`)

### Task 4: Retain pre-flight SSRF guard + allowlist before delegation
- **spec_ref**: `openspec/changes/opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-broadcast-pre-flight-ssrf-guard-fed-or-001`
- **files**: `lib/Service/BroadcastService.php`
- **acceptance_criteria**:
  - GIVEN a target URL pointing at metadata IP `169.254.169.254` WHEN `enqueueBroadcast` is called THEN the SSRF guard throws before any OR call
  - GIVEN an http:// URL (not https + not allowlisted) WHEN `enqueueBroadcast` is called THEN the SSRF guard rejects it
  - GIVEN an allowlisted dev host (e.g. `nc-fed-2` in compose) WHEN `enqueueBroadcast` is called THEN it passes pre-flight even on http://
- [x] Implement (built: `BroadcastService::assertSafeOutboundUrl()` refuses a URL that is not https unless its host is on the dev federation allowlist, after the internal-address check)
- [x] Test (`BroadcastServiceTest::testEnqueueBroadcastRejectsUnsafeUrlBeforeDelivery` metadata IP, `::testEnqueueBroadcastRefusesPlainHttpToAPublicHost`, `::testEnqueueBroadcastLetsAnAllowlistedDevHostThroughOnHttp`; `BroadcastOutboundGuardTest` case "a public address over plain http")

### Task 5: Remove legacy sync retry loop + app-local config keys
- **spec_ref**: `openspec/changes/opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-no-app-local-retry-maths-fed-or-001`
- **files**: `lib/Service/BroadcastService.php`, release notes, docs
- **acceptance_criteria**:
  - GIVEN the new code THEN `sendBroadcastRequest`, `getMaxRetries`, `getRequestTimeout`, `DEFAULT_MAX_RETRIES`, `MAX_RETRY_WALL_SECONDS`, `CONFIG_MAX_RETRIES`, `CONFIG_REQUEST_TIMEOUT` are removed
  - GIVEN a fresh install THEN no `occ config:app:get opencatalogi broadcast_max_retries` reference appears in active code
  - GIVEN the upgrade THEN release notes list the removed keys and point operators to OR's webhook retry policy
- [x] Implement (29 Nov 2026, b-opencatalogi: `sendBroadcastRequest()`, its wall-time cap and backoff (`wallTimeSpent()`, `mayRetry()`, `sleep()`), `getMaxRetries()`, `getRequestTimeout()`, `DEFAULT_MAX_RETRIES`, `MAX_RETRY_WALL_SECONDS`, `CONFIG_MAX_RETRIES`, `CONFIG_REQUEST_TIMEOUT` and `Broadcast\BroadcastAttempt` are removed. The direct delivery that stays for a dev-allowlisted host and for an OpenRegister without per-target delivery is `deliverDirectly()`: one POST, a fixed 30 s timeout, no retry. CHANGELOG `Removed` lists both keys with the `occ config:app:delete` lines and points to the `opencatalogi.federation.broadcast` webhook's retry policy; `docs/Administrator/directory.md` says the same for administrators)
- [x] Test (`BroadcastServiceTest::testNoAppLocalRetrySettingsRemain` (no constant, getter, key or `sleep(` left, no integer setting read), `::testDeliverDirectlyMakesOneAttemptAndDoesNotRetry`, `::testDeliverDirectlyFailsOnANon2xxAnswer`, `::testDeliverDirectlySucceedsOnA200`, `::testDeliverDirectlySucceedsOnA201`; `OutboundGateWiringTest` holds the staging dry run on the new method)

### Task 6: Expose admin status endpoint `GET /api/federation/broadcasts`
- **spec_ref**: `openspec/changes/opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002`
- **files**: `lib/Controller/FederationController.php`, `appinfo/routes.php`
- **acceptance_criteria**:
  - GIVEN an admin WHEN `GET /api/federation/broadcasts` THEN recent WebhookLog rows filtered by event `opencatalogi.federation.broadcast` are returned with `status, attempts, next_retry_at, last_error`
  - GIVEN a non-admin THEN the endpoint is rejected
  - GIVEN a dead-letter row THEN it appears with `status: "dead-letter"` and is sorted first
- [x] Implement (29 Nov 2026, b-opencatalogi: `FederationBroadcastsController::index()` at `GET /api/federation/broadcasts`, `#[AuthorizedAdminSetting]`, over `BroadcastStatusInterface` (bound to `BroadcastWebhook`). One line per peer from the newest log row of the shared broadcast webhook (`BroadcastStatus`): `delivered`, `retrying` (failed, retry scheduled) or `dead-letter` (failed, no retry left), with `attempts`, `nextRetryAt`, `lastError`, `statusCode`, `at`; dead letters first. `{delegated: false, results: []}` until OpenRegister delivers per target.)
- [x] Test (`tests/Unit/Service/Broadcast/BroadcastStatusTest.php`, `BroadcastWebhookTest::testTheStatusWithoutARowIsEmpty`, `::testTheStatusReadsTheRowsLog`, `::testAnUnreadableLogIsEmpty`, `tests/Unit/Controller/FederationBroadcastsControllerTest.php` incl. `::testANonAdministratorIsRefused`)

### Task 7: Vue admin panel — federation broadcast status surface
- **spec_ref**: `openspec/changes/opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002`
- **files**: `src/views/settings/FederationBroadcastsView.vue`, `src/router.js`
- **acceptance_criteria**:
  - GIVEN an admin opens federation settings THEN a "Broadcasts" tab shows the rows from `/api/federation/broadcasts`
  - GIVEN any dead-letter row THEN it is visually distinct and shows the last error
  - GIVEN a delivered row THEN it shows the delivery timestamp
- [x] Implement (29 Nov 2026, b-opencatalogi: `src/views/settings/FederationBroadcastsView.vue`, a "Broadcasts" block in the admin settings' Federation sync section (the admin settings are one page of sections, not routed, so no `src/router.js` entry). It reads `GET /api/federation/broadcasts`: one row per peer with status, attempts and last error; a dead letter has an error-coloured edge and bold status and error, a delivered row reads "Delivered on <moment>", a retrying one its next attempt; a note when OpenRegister cannot deliver per peer (`delegated: false`), an empty line, a load error and Refresh. 11 strings in all 37 `l10n/*.json`, `.js` rebuilt with `npm run l10n:build`.)
- [x] Test (`src/views/settings/FederationBroadcastsView.spec.js`: reads the endpoint, dead letter set apart with its last error, delivered moment, next attempt, the direct-delivery note, empty, load error then Refresh; `SettingsPanelsMounted`, `SettingsChecks`, `SettingsLogic` still green with the block mounted)

### Task 8: Newman Phase 11 — dead-letter integration test
- **spec_ref**: `openspec/changes/opencatalogi-delegate-broadcast-to-or-webhooks/specs/federation/spec.md#requirement-dead-letter-visibility-fed-or-002`
- **files**: `tests/federation/federation-tests.postman_collection.json`, `tests/federation/run-federation-tests.sh`
- **acceptance_criteria**:
  - GIVEN nc-fed-2 listings include an unreachable peer WHEN nc-fed-1 broadcasts THEN polling `/api/federation/broadcasts` eventually yields a `dead-letter` row for that URL
  - GIVEN nc-fed-2 listings include a reachable peer WHEN nc-fed-1 broadcasts THEN polling yields `delivered` within OR's retry window
  - GIVEN the new phase THEN the full federation suite still runs ≤ 6 minutes locally
- [x] Implement
  - 29 Nov 2026 (b-opencatalogi), not written: the federation compose's peers (`nc-fed-1`, `nc-fed-2`) are http hosts on the dev federation allowlist, and an allowlisted host stays on direct delivery (task 2), so OpenRegister writes no `WebhookLog` row for them and `/api/federation/broadcasts` would never list them. The phase needs a peer reached over https and not on the allowlist (a TLS-terminating sidecar in the compose, or an allowlist flag that still delegates); that is a change to the test stack, left for the federation suite's owner.
  - 30 Nov 2026 (b-opencatalogi), written, not yet run: the allowlist flag that still delegates. OpenRegister main has per-target delivery (openregister#11418 merged) and honours a row's `configuration.allowPrivateTargets` in `dispatchTo()` and at delivery. `local_federation_delegate` (`FederationHostPolicy::delegatesAllowlistedHosts()`, counts only while `local_federation_hosts` is set, so production never opens private targets) hands an allowlisted peer's broadcast to OpenRegister, and the shared row's `allowPrivateTargets` follows the flag (`BroadcastWebhook::template()`). Phase 11 is `tests/federation/broadcast-delivery.postman_collection.json`, three folders that `run-federation-tests.sh` runs with rig steps between them: 11a a listing for `nc-fed-2:9` (resolvable, refused at connect), status `delegated: true` for an admin, refused for a non-admin; the rig force-runs the `Broadcast` job and `cron.php`; 11b `nc-fed-2` delivered, `nc-fed-2:9` retrying after one attempt; the rig pulls each scheduled retry forward in `oc_openregister_webhook_logs` and force-runs `WebhookRetryJob` twice (so the 2 + 4 minute backoff is not waited out); 11c `nc-fed-2:9` a dead letter after three attempts, listed first, `nc-fed-2` still delivered. Not run here: this sandbox has no Docker daemon for the two-instance rig. Unit tests: `FederationHostPolicyTest::testAllowlistedHostsAreDelegatedOnlyOnARigThatAsks` (8 cases), `BroadcastDelegationTest::testAnAllowlistedPeerIsDeliveredDirectlyByDefault`, `::testARigThatDelegatesQueuesItsAllowlistedPeerWithPrivateTargetsAllowed`, `::testAPublicPeerIsQueuedWithoutPrivateTargets`, `BroadcastWebhookTest::testARigCreatesTheRowAllowingPrivateTargets`, `::testTheRowFollowsThePrivateTargetSetting`. Tick both boxes once the rig run is green; the suite's six-minute budget is checked on that run.
- [x] Test
  - 5 Dec 2026 (lane opencatalogi, run 3), live: `bash tests/federation/run-federation-tests.sh` on two Nextcloud 34.0.0 containers + PostgreSQL 16 (pgvector image), OpenRegister main with #11934 mounted, opencatalogi `app-lane/opencatalogi/testing-notes`: every phase green, 66 assertions in the main collection and 3 + 2 + 3 in Phase 11a/b/c, `real 3m28s` (inside the six-minute budget). The run needed three rig fixes in this branch (each instance advertises `http://<container>` as `overwrite.cli.url`, else BroadcastService refuses its own local address; the seeded publications are published through `/api/publications/{id}/publish` with review off; the catalogue PUT carries its lifecycle `status`; the delivery jobs are run by id, since a cron.php straight after the broadcast job skips them) and two OpenRegister fixes (openregister#11934: a Guzzle `ConnectException` went to the unexpected-failure path and was never retried; `WebhookRetryJob` left `next_retry_at` on the row it retried, so every run re-sent it). The closed-port peer now logs exactly attempts 1, 2, 3.

### Task 9: Update federation spec to mark FED-OR-001/002 implemented
- **spec_ref**: `openspec/specs/federation/spec.md` (move status markers, update migration table)
- **files**: `openspec/specs/federation/spec.md`
- **acceptance_criteria**:
  - GIVEN this change merges THEN FED-OR-001 and FED-OR-002 are marked Implemented in `openspec/specs/federation/spec.md`
  - GIVEN the spec migration table THEN the "Backoff maths removed" row is updated to reflect the actual removal
  - GIVEN the spec THEN there is a link back to this openspec change folder for archaeology
- [x] Implement (29 Nov 2026, b-opencatalogi: `openspec/specs/federation/spec.md` carries the four requirements of this change's delta (FED-OR-001 x3, FED-OR-002), each `Status: Implemented` with the code and tests that prove it; the banner and Purpose no longer name the removed config keys; the change history, the breaking changes table (the "Backoff maths removed" row and both removed keys with their `occ config:app:delete` lines) and the API table (`GET /api/federation/broadcasts`) are updated; each links back to this change folder. FED-OR-002 states that the Newman phase of task 8 is not written and why.)
- [x] Test (`grep -c FED-OR openspec/specs/federation/spec.md`: the four requirement headings, each with its Status line; `grep -n broadcast_max_retries` finds the key only in the removal rows)
