---
kind: code
depends_on: []
---

# Proposal: federated-peer-answers-cached

## Why

The federated Search page is over the speed rule (API <= 100 ms, first useful content <= 300 ms). Measured by live-opencatalogi-1 on the sandbox reference stack after opencatalogi#3412: `GET /api/federation/publications` takes 525-600 ms, of which 450-790 ms is the synchronous call to each peer directory (directory.opencatalogi.nl answers in about 500 ms). Search makes two such calls at boot, so its first content is about 1.5 s. PERF-HANDOFF lever (h).

Decision (coordinator, delegated by Ruben, 30 Nov 2026 02:45Z, federated listings freshness): option (a). A peer's answer is cached per query in the distributed cache for 60 seconds; local rows are always fresh. Option (b), local rows first with peer rows merged in a second call, follows only if a minute proves too stale.

## What changes

- `DirectoryService::getPublications()` keeps each peer's usable answer in the distributed cache `opencatalogi_peer_answers` for 60 seconds, keyed on the full request URL (endpoint and query) and the request headers (so `Accept-Language` is part of the key).
- The same query within that minute is answered from the cache without calling the peer. Another query, page or language asks the peer.
- A failed peer (non-2xx, invalid JSON, timeout) is not cached: the next request asks it again.
- The local OpenRegister search is never cached.
- Single-publication and usage lookups to peers are unchanged.

## Impact

- `lib/Service/DirectoryService.php`: `cachedPeerAnswer()` and `peerAnswerCache()`, which reads `ICacheFactory` from the container once (no constructor change).
- Remote rows on Search may be up to a minute old.
