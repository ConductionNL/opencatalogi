# public-api-caching Specification

## Purpose
Anonymous answers of the public API carry cache headers and an ETag so a CDN or browser can cache them, answers to signed-in users stay private, and the administrator sets the cache time.

## Requirements

### Requirement: Anonymous answers of the public API may be cached (REQ-PAC-001)

A successful anonymous answer of the publication list, a publication, its attachments list and the public search SHALL carry `Cache-Control: public` with the configured max-age and `must-revalidate`, an `ETag` over the answer as sent, and `Vary: Origin, Accept, Accept-Language`. A request whose `If-None-Match` matches SHALL get 304 Not Modified without a body. Error answers SHALL carry no public cache header. An anonymous request that carries a body SHALL get `Cache-Control: no-store` and no `ETag`.

#### Scenario: A CDN caches a catalogue page

- **GIVEN** a cache time of 60 seconds
- **WHEN** an anonymous reader calls `GET /index.php/apps/opencatalogi/api/woo-publicaties`
- **THEN** the answer carries `Cache-Control: public, max-age=60, must-revalidate`, an `ETag` and `Vary: Origin, Accept, Accept-Language`
- @e2e exclude covered by tests/Unit/Controller/AnswersCacheablyTest.php::testAnAnonymousAnswerIsPublicWithAnEtagAndVary (phpunit)

#### Scenario: Nothing changed

- **GIVEN** a reader who received an `ETag` for a publication
- **WHEN** they request it again with that value in `If-None-Match` and the publication did not change
- **THEN** the answer is 304 without a body
- @e2e exclude covered by tests/Unit/Controller/AnswersCacheablyTest.php::testAMatchingIfNoneMatchAnswers304 (phpunit)

#### Scenario: An unknown catalogue

- **GIVEN** no catalogue with the slug `nope`
- **WHEN** an anonymous reader calls `GET /api/nope`
- **THEN** the 404 answer carries no public cache header
- @e2e exclude covered by tests/Unit/Controller/AnswersCacheablyTest.php::testAnErrorAnswerIsLeftAlone (phpunit)

#### Scenario: A request with a body

- **GIVEN** a cache time of 60 seconds
- **WHEN** an anonymous reader calls `GET /api/{catalogSlug}` with `Content-Type: application/json` and a body
- **THEN** the answer carries `Cache-Control: no-store` and no `ETag`, because a shared cache keys on the URL and not on the body
- @e2e exclude covered by tests/Unit/Controller/AnswersCacheablyTest.php::testARequestWithABodyGetsNoPublicAnswer (phpunit)

### Requirement: Answers to a signed-in user stay private (REQ-PAC-002)

An answer of the same endpoints to a signed-in user SHALL carry `Cache-Control: private, no-store` and no `ETag`, because it can hold records the public cannot read.

#### Scenario: An editor searches

- **GIVEN** an editor signed in to Nextcloud
- **WHEN** the editor calls `GET /api/search?_search=begroting`
- **THEN** the answer carries `Cache-Control: private, no-store`
- @e2e exclude covered by tests/Unit/Controller/AnswersCacheablyTest.php::testASignedInAnswerIsPrivateWithoutEtag (phpunit)

### Requirement: The administrator sets the cache time (REQ-PAC-003)

The admin settings SHALL offer the cache time in seconds, default 60, at most 3600. Zero SHALL switch the public cache headers off. A higher value, also one set with `occ`, SHALL be sent as 3600, because a browser keeps a public answer for the full max-age and a CDN purge does not reach it.

#### Scenario: An administrator switches caching off

- **GIVEN** an administrator on the publishing section of the OpenCatalogi admin settings
- **WHEN** they set the cache time to 0 and save
- **THEN** an anonymous `GET /api/{catalogSlug}` answer carries no public cache header
- @e2e exclude covered by tests/Unit/Service/SettingsServiceTest.php::testTheAdministratorSetsThePublicCacheTime and tests/Unit/Controller/AnswersCacheablyTest.php::testTheConfiguredTimeIsUsedAndZeroTurnsCachingOff (phpunit)

#### Scenario: An administrator sets a cache time of a year

- **GIVEN** an administrator on the publishing section of the OpenCatalogi admin settings
- **WHEN** they set the cache time to 31536000 and save
- **THEN** the stored value is 3600, and an anonymous answer carries `max-age=3600`
- @e2e exclude covered by tests/Unit/Service/SettingsServiceTest.php::testTheAdministratorSetsThePublicCacheTime and tests/Unit/Controller/AnswersCacheablyTest.php::testACacheTimeAboveTheCeilingIsSentAsTheCeiling (phpunit)
