---
status: proposed
---

# Harvest conflict policies

## ADDED Requirements

### Requirement: One endpoint lists the conflicts of every source (REQ-HCP-005)

`GET /api/harvest/conflicts` SHALL return one paginated list with a row per conflict sync record of every OpenCatalogi source, each row carrying `key`, `title` (the local publication's title, else the harvested dataset's), `route` (the publication route, or null), `dataset`, `feed`, `reason` and `since`. It SHALL list only conflicts on publications the caller may update, using OpenRegister's filter, and SHALL NOT store queue items. A source whose sync records cannot be read SHALL be named under `failed` while the other sources' rows are still returned.

#### Scenario: One list over every source
<!-- @e2e exclude API route; proven by HarvestConflictControllerTest::testOneListCoversEverySource and the Newman request "harvest conflicts". -->

- **GIVEN** several sources with conflict sync records
- **WHEN** the caller reads `GET /api/harvest/conflicts`
- **THEN** one paginated list returns a row per conflict with key, publication title, publication route, dataset title, feed, reason and since
- **AND** only conflicts on publications the caller may update are listed (REQ-HCP-003, scenario "A user without update rights does not see the item")

#### Scenario: A failing source does not empty the list
<!-- @e2e exclude API route; proven by HarvestConflictControllerTest::testAFailingSourceIsNamedAndTheRestReturn. -->

- **GIVEN** a source whose sync-record read fails
- **WHEN** the list is read
- **THEN** the other sources' rows still return and the failing source is named in the response

### Requirement: One route resolves a selection of conflicts across sources (REQ-HCP-005)

`POST /api/harvest/conflicts/resolve` SHALL take `keys` (as the list returns them) and one `action` (`keep-local`, `use-harvested` or `discard`; a merge is decided one conflict at a time) and resolve each key through OpenRegister, which checks the caller's update right on the publication before its write. The answer lists the `settled` keys and the `failed` ones with the reason.

#### Scenario: A bulk keep-ours over conflicts of two sources
<!-- @e2e exclude API route; proven by HarvestConflictResolverTest::testAKeepOursSelectionOfTwoSourcesResolvesEachKey and the Newman request "resolve a selection". -->

- **GIVEN** two conflict rows from different sources, keyed as `GET /api/harvest/conflicts` keys them
- **WHEN** the caller posts the keys with the action keep ours, use the harvested version or drop it
- **THEN** each conflict is resolved with that action through OpenRegister's resolver for its source

#### Scenario: One failing row does not stop the rest
<!-- @e2e exclude API route; proven by HarvestConflictResolverTest::testOneFailingKeyIsNamedAndTheRestAreResolved. -->

- **GIVEN** a selection in which one row fails (no update right, or the source refuses)
- **WHEN** the bulk route runs
- **THEN** the other rows are resolved and the response names the failing row and why
