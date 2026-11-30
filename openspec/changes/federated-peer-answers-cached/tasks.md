# Tasks: federated-peer-answers-cached

Decision 30 Nov 2026 02:45Z (federated listings freshness, option (a)). PERF-HANDOFF lever (h).

## 1. Build

- [x] 1.1 `DirectoryService::getPublications()` asks each peer through `cachedPeerAnswer()`: a usable answer is kept in the distributed cache `opencatalogi_peer_answers` for `PEER_ANSWER_TTL` (60 s), keyed on the request URL and headers; a failed answer is not kept; no cache means every request asks the peer (REQ-FPC-001). Verify: `tests/Unit/Service/DirectoryPeerAnswerCacheTest.php` (same query once, other query/page/header asks again, failure not cached, no cache, the cache read from the container once, a container without a cache factory).
- [x] 1.2 The local OpenRegister search in `PublicationService::buildFederatedListing()` is not cached (unchanged code path; REQ-FPC-001 scenario "Local rows stay fresh"). Verify: the cache sits in `DirectoryService::fetchFromPeers()` only, which the local search does not reach.

## 2. Live

- [ ] 2.1 Live before/after on the reference stack: `GET /api/federation/publications` `_performance.execution_time_ms` for the second identical request within a minute, and Search's first useful content warm (speed rule: API <= 100 ms, first content <= 300 ms). Record the numbers in PERF-HANDOFF lever (h).
