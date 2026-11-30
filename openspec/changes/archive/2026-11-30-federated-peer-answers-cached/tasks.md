# Tasks: federated-peer-answers-cached

Decision 30 Nov 2026 02:45Z (federated listings freshness, option (a)). PERF-HANDOFF lever (h).

## 1. Build

- [x] 1.1 `DirectoryService::getPublications()` asks each peer through `cachedPeerAnswer()`: a usable answer is kept in the distributed cache `opencatalogi_peer_answers` for `PEER_ANSWER_TTL` (60 s), keyed on the request URL and headers; a failed answer is not kept; no cache means every request asks the peer (REQ-FPC-001). Verify: `tests/Unit/Service/DirectoryPeerAnswerCacheTest.php` (same query once, other query/page/header asks again, failure not cached, no cache, the cache read from the container once, a container without a cache factory).
- [x] 1.2 The local OpenRegister search in `PublicationService::buildFederatedListing()` is not cached (unchanged code path; REQ-FPC-001 scenario "Local rows stay fresh"). Verify: the cache sits in `DirectoryService::fetchFromPeers()` only, which the local search does not reach.

## 2. Live

- [x] 2.1 Live before/after on the reference stack: `GET /api/federation/publications` `_performance.execution_time_ms` for the second identical request within a minute, and Search's first useful content warm (speed rule: API <= 100 ms, first content <= 300 ms). Record the numbers in PERF-HANDOFF lever (h).
  Done 30 Nov 2026 (live-opencatalogi-1), sandbox reference stack (nginx, php-fpm 8.3 + opcache, MariaDB, APCu local + Redis distributed/locking; NC 34.0.6, OR main 6212f6a6, opencatalogi development 86e348d, CI seed, two listings synced from directory.opencatalogi.nl). `GET /api/federation/publications?_page=1&_limit=20&_facetable=true&_aggregate=true`, `_performance.execution_time_ms`: first request (asks the peers) 546 / 622 / 622 / 634 ms; the second and later identical requests within the minute 35-64 ms (n=21, federation true), under the 100 ms API rule. `_facetable=true&_aggregate=true` shares the peer answer (page and limit are not passed to peers): 43-47 ms. Before #3423: 525-600 ms every request (lever (g) measurement, 30 Nov 01:40Z). Search (ADR-124 spec, 3 warm loads): first useful content 512 ms (median of 864, 484, 512), was ~1150 ms; its two federation calls 152-186 ms in the browser, were ~700 ms each; page load inside the floor + 150 ms rule. Search's first content is still over the 300 ms target: the slowest calls are now `GET /api/settings?schemas=summary` (141-209 ms, one read per load, counted on a single load) and the app request floor, which every opencatalogi page shares (PERF-HANDOFF lever (a)-(f) item), not the peer fan-out.
