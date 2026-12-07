## ADDED Requirements

### Requirement: `_content` opt-in flag adds matches in attachment text (SCH-PFTS-CONTENT-001)

`GET /apps/opencatalogi/api/search` MUST accept an optional boolean `_content`, default false. When absent or false the response MUST match the WOO-506 baseline (no content search). When `_content=true`, the assembler MUST turn on OpenRegister's `_content_search`, so a publication whose attached file's extracted text matches the query is returned. The scope MUST stay the resolved catalog's; no `document` schema is added.

#### Scenario: default omits content search

- GIVEN `GET /apps/opencatalogi/api/search?_search=<query>` without `_content`,
- WHEN the response is compared to the WOO-506 baseline,
- THEN the response envelope MUST be byte-identical to the pre-WOO-517 baseline for that query.

@e2e tests/e2e/spec-coverage/content-search-endpoint.spec.ts

#### Scenario: opt-in finds the publication by its attachment's text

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

## REMOVED Requirements

### Requirement: `_content` opt-in flag widens matching to include document body text (SCH-PFTS-CONTENT-001)

**Reason**: Content matches no longer come from `document` rows; the requirement is restated for attachments on the publication (SCH-PFTS-CONTENT-001 above).

**Migration**: None.

### Requirement: A dedicated `document` schema is bundled in the publication register (SCH-PFTS-005)

**Reason**: Attachments are files on the publication (REQ-ATT-101); the `document` schema left the register descriptor (attachments-are-files 4.4) and the content-search widening to it went once the demo host reported the schema gone (4.3).

**Migration**: The attachments migration moved every document onto a file of its publication before the schema was dropped.
