## ADDED Requirements

### Requirement: A peer's answer is reused for the same query for a minute (REQ-FPC-001)

The federated publications listing SHALL keep each peer directory's usable answer in the distributed cache for 60 seconds, keyed on the full request (endpoint, query and request headers). A request with the same key within that time SHALL be answered from the cache without calling the peer. A failed peer answer SHALL NOT be cached. Local publications SHALL NOT be cached. Without a distributed cache every request SHALL call the peers.

#### Scenario: The same query twice within a minute calls the peer once

- GIVEN a peer directory that answers a federated publications query
- WHEN the same query is made twice within 60 seconds
- THEN the peer is called once
- AND both answers hold the same remote publications

#### Scenario: Another query, page or language calls the peer

- GIVEN a peer answer is cached for one query
- WHEN a query with other parameters, another page or another `Accept-Language` is made
- THEN the peer is called for it

#### Scenario: A failed peer is asked again

- GIVEN a peer that answered the previous request with an error
- WHEN the same query is made again
- THEN the peer is called again and a usable answer is cached

#### Scenario: Local rows stay fresh

- GIVEN a publication was published locally a moment ago
- WHEN the federated listing is requested within the minute of a cached peer answer
- THEN the new local publication is in the answer
