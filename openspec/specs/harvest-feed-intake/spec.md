# harvest-feed-intake Specification

## Purpose
The rule every inbound harvest slice of the re-scoped `dcat-oai-pmh-harvesting` umbrella follows since decision 80: harvesting is OpenRegister's (`openregister/app-harvest-fetchers-and-flow-node`), OpenCatalogi contributes fetchers and settings.

## Requirements

### Requirement: Every inbound harvest runs as an OpenRegister source (REQ-DOH-001)

OpenCatalogi SHALL run every inbound harvest as an OpenRegister `Source` with `application: opencatalogi` and a fetcher it registers through `RegisterSourceFetchersEvent`. It MUST NOT ship a harvest feed, item or run schema, a scheduler, a flow node or writer for harvesting, a checksum or tombstone store, or an outbound URL guard of its own. Item state SHALL be read from OpenRegister's `SyncRecord` and run state from the source's flow runs.

#### Scenario: No harvest schema ships with the app
<!-- @e2e exclude Architecture rule; proven by HarvestArchitectureTest::testNoHarvestSchemaShips, which loads every register file under lib/Settings and fails on a schema named harvest-feed, harvested-item or harvest-run. -->
- **WHEN** the app's register files are loaded
- **THEN** none declares a schema `harvest-feed`, `harvested-item` or `harvest-run`

#### Scenario: A feed is a source
<!-- @e2e exclude Architecture rule; proven by HarvestFeedServiceTest::testAFeedIsSavedThroughOpenRegistersSourceService. -->
- **WHEN** an administrator saves a harvest feed
- **THEN** it is stored as an OpenRegister source with `application: opencatalogi` and no OpenCatalogi object is written for it

### Requirement: OpenCatalogi registers one fetcher per protocol (REQ-HPP-001)

The system SHALL register, through OpenRegister's `RegisterSourceFetchersEvent`, the fetchers `opencatalogi.dcat-rdf`, `opencatalogi.oai-pmh`, `opencatalogi.ckan-api`, `opencatalogi.schema-org-dataset`, `opencatalogi.website-sitemap` and `opencatalogi.wordpress-rest`, each with a display name and a config schema that requires `targetCatalog` and `sourceUrl`. Each SHALL implement `IBatchSourceFetcher`, read only through the `HarvestHttpClient` OpenRegister hands it, return items keyed by a stable external id, and return `complete: false` when any page failed. The feed form SHALL offer exactly the OpenCatalogi types `GET /api/sources/types` lists. The app MUST NOT keep a protocol registry, checksum, tombstone or URL guard of its own.

#### Scenario: The six types are offered
<!-- @e2e exclude Registry contract; proven by RegisterSourceFetchersListenerTest against the real event class. -->
- **WHEN** an administrator opens the feed form
- **THEN** the type list holds the six types above beside `opencatalogi.dcat-jsonld`

#### Scenario: A failed page leaves nothing tombstoned
<!-- @e2e exclude Fetcher contract; proven by CkanApiFetcherTest::testAFailedPageMakesTheBatchIncomplete. -->
- **GIVEN** a CKAN feed whose second result page answers 500
- **WHEN** the feed runs
- **THEN** the batch is `complete: false` and OpenRegister tombstones no record of the feed

### Requirement: A website or CMS is a standing harvest source (REQ-HPP-002)

`opencatalogi.website-sitemap` SHALL read a sitemap or sitemap index at `sourceUrl`, fetch each listed page and return each page's schema.org JSON-LD block of the types in `config.types` (default `Article`, `NewsArticle`, `WebPage`, `GovernmentService`, `DigitalDocument`), keyed by the page's canonical URL; a page without such a block SHALL be reported in `errors` as skipped. `opencatalogi.wordpress-rest` SHALL read `{sourceUrl}/wp-json/wp/v2/posts` and `/pages`, follow the `X-WP-TotalPages` header, pass `modified_after` from the `since` OpenRegister hands in, and key each item by its `link`.

#### Scenario: A WordPress site feeds draft publications
<!-- @e2e exclude Server-side harvest; proven by WordpressRestFetcherTest::testPostsBecomeItemsKeyedByLink and HarvestDraftOnlyTest::testAHarvestedPublicationHasNoPublicationDate, against a recorded WordPress REST fixture. -->
- **GIVEN** a `wordpress-rest` feed on the publication schema, with a mapping of `title.rendered` to `title` and `excerpt.rendered` to `summary`
- **WHEN** its run reads three posts
- **THEN** three draft publications exist with those titles, each carrying the post URL as its source

#### Scenario: A website's pages are read from their JSON-LD
<!-- @e2e exclude Server-side harvest; proven by WebsiteSitemapFetcherTest::testPagesWithJsonLdBecomeItemsAndPagesWithoutAreSkipped. -->
- **GIVEN** a sitemap listing four pages, three of which carry `GovernmentService` JSON-LD
- **WHEN** the feed runs
- **THEN** three items are returned and the run summary names one page skipped for having no matching JSON-LD

#### Scenario: An internal address is refused
<!-- @e2e exclude Fail-closed path; proven by WebsiteSitemapFetcherTest::testAPrivateAddressIsRefusedByTheGuard. -->
- **GIVEN** a feed whose sitemap lists a page on `http://10.0.0.5/`
- **WHEN** the feed runs
- **THEN** the `HarvestHttpClient` refuses that page and the run summary names it

### Requirement: The other protocols read whole sources incrementally (REQ-HPP-003)

`opencatalogi.oai-pmh` SHALL follow resumption tokens to the end, pass `from` from `since`, key each record by its OAI identifier, and return a record whose header has `status="deleted"` in `errors` with the reason "deleted at the source" and not as an item, so OpenRegister tombstones its record after a complete run. `opencatalogi.ckan-api` SHALL page `package_search` and key each package by its `id`. `opencatalogi.dcat-rdf` SHALL parse Turtle and RDF/XML into the same dataset nodes the JSON-LD fetcher returns, keyed by the dataset IRI. `opencatalogi.schema-org-dataset` SHALL do what `website-sitemap` does with type `Dataset` only.

#### Scenario: OAI-PMH paging to the end
<!-- @e2e exclude Fetcher contract; proven by OaiPmhFetcherTest::testResumptionTokensAreFollowedToTheEnd against a recorded fixture. -->
- **GIVEN** a recorded OAI-PMH repository answering three pages
- **WHEN** the feed runs
- **THEN** the batch holds the records of all three pages and is complete

### Requirement: A harvested record stays a draft (REQ-HPP-004)

A source of any of these types SHALL be saved by `HarvestFeedService` with the same `protectedFields`, `provenance`, `identityProperty`, `deleteStrategy: flag` and `conflictStrategy: manual` as a DCAT JSON-LD source, so no harvest sets `publicationDate`, `depublicationDate` or `status`, and an update to a publication an editor changed is held as a conflict by OpenRegister.

#### Scenario: A harvest never publishes
<!-- @e2e exclude Fail-closed contract; proven by HarvestFeedServiceTest::testEveryTypeGetsTheDraftOnlySettings. -->
- **GIVEN** a `website-sitemap` feed whose page changed after an editor published the matching publication
- **WHEN** the feed runs
- **THEN** the public publication is unchanged and its sync record is `conflict`

### Requirement: OpenCatalogi registers a DCAT JSON-LD fetcher (REQ-HFI-001)

The system SHALL register one fetcher through OpenRegister's `RegisterSourceFetchersEvent` with type `opencatalogi.dcat-jsonld`, display name "DCAT catalogue (JSON-LD)" and a config schema that requires `targetCatalog` and exactly one of `sourceUrl` or `sourceSlug`. The fetcher SHALL implement `IBatchSourceFetcher`: it SHALL read the whole document through the `HarvestHttpClient` OpenRegister hands it and return every node typed `dcat:Dataset` (under `dcat:dataset` or in `@graph`) keyed by its `@id`. A dataset without `@id` SHALL be returned as an error, not an item. A fetch or parse failure SHALL return `complete: false` and no items. The app MUST NOT ship its own harvest node, flow writer, scheduler or URL guard.

#### Scenario: The type is offered to forms
<!-- @e2e exclude Registry contract; proven by RegisterSourceFetchersListenerTest against the real event class. -->
- **WHEN** an administrator lists OpenRegister's source types
- **THEN** the list holds `opencatalogi.dcat-jsonld` with display name "DCAT catalogue (JSON-LD)" and owning app `opencatalogi`

#### Scenario: Datasets in a graph are found
<!-- @e2e exclude Parser contract; proven by DcatJsonLdFetcherTest::testDatasetsInAGraphAreItems. -->
- **GIVEN** a JSON-LD document with a `@graph` holding one `dcat:Catalog` and three `dcat:Dataset` nodes with an `@id`
- **WHEN** the fetcher gathers it
- **THEN** the batch holds three items keyed by their `@id` and `complete` is true

#### Scenario: A dataset without an identifier is reported
<!-- @e2e exclude Parser edge; proven by DcatJsonLdFetcherTest::testADatasetWithoutIdIsAnError. -->
- **GIVEN** a catalogue where one of four datasets has no `@id`
- **WHEN** the fetcher gathers it
- **THEN** the batch holds three items and one error for the dataset without an identifier

#### Scenario: A broken document flags nothing
<!-- @e2e exclude Fail-safe path; proven by DcatJsonLdFetcherTest::testAParseErrorIsIncomplete. -->
- **GIVEN** a source that answers with invalid JSON
- **WHEN** the fetcher gathers it
- **THEN** the batch is `complete: false` with no items, so no harvested publication is flagged as gone

#### Scenario: A source slug without integriq says what is missing
<!-- @e2e exclude Degraded path; proven by DcatJsonLdFetcherTest::testASourceSlugWithoutIntegriqFailsWithAReason. -->
- **GIVEN** a feed with `sourceSlug` `data-overheid` on an instance without integriq
- **WHEN** the feed runs
- **THEN** the batch is `complete: false` with the error that integriq is not installed

### Requirement: A harvest feed is an OpenRegister source owned by OpenCatalogi (REQ-HFI-002)

The system SHALL store a feed as an OpenRegister `Source` written through OpenRegister's `SourceService`, with `application: opencatalogi`, `type: opencatalogi.dcat-jsonld`, `config` (`sourceUrl` or `sourceSlug`, `targetCatalog`), `mappingId`, `targetRegister` and `targetSchema` taken from the catalogue, `schedule`, `runAs`, `syncEnabled`, `identityProperty: source`, `deleteStrategy: flag` and `conflictStrategy: manual`. Only administrators SHALL read or write feeds. The system SHALL refuse a feed whose `targetSchema` is not one of `targetCatalog`'s schemas, with a message naming the schema. Refusals from OpenRegister (an invalid `config`, a `schedule` without `runAs`) SHALL be shown on the field they name. The app MUST NOT add a schema for feeds, items or runs.

#### Scenario: A valid feed is saved
- **GIVEN** an administrator on the "Harvest feeds" section of the settings page
- **WHEN** they save a feed with source `https://data.example.nl/catalog.jsonld`, schedule `15 3 * * *`, run as `harvest-bot`, catalogue "Open data", schema `publication` and mapping `dcat-dataset-to-publication`
- **THEN** an OpenRegister source with `application` `opencatalogi` exists
- **AND** the section shows a card for it with its source and "Never run"

#### Scenario: A schema outside the catalogue is refused
<!-- @e2e exclude Validation path; proven by HarvestFeedServiceTest::testASchemaOutsideTheCatalogueIsRefused. -->
- **GIVEN** a catalogue "Open data" whose only schema is `publication`
- **WHEN** the administrator saves a feed for it with schema `listing`
- **THEN** the save is refused with a message naming `listing`
- **AND** no source exists

#### Scenario: A schedule without an acting account is refused
<!-- @e2e exclude OpenRegister's 422 surfaced on the field; proven by HarvestFeedServiceTest::testARunAsRefusalIsShownOnTheField. -->
- **GIVEN** a feed form with a schedule and an empty "Run as"
- **WHEN** the administrator saves it
- **THEN** the save is refused and the "Run as" field says the harvest needs an account to act as

#### Scenario: A non-administrator cannot read feeds
<!-- @e2e exclude Authorization path; proven by HarvestFeedServiceTest::testANonAdminIsRefused. -->
- **GIVEN** a signed-in user who is not an administrator
- **WHEN** they request the feed list
- **THEN** the response is 403 and lists nothing

### Requirement: The settings page shows one card per feed (REQ-HFI-003)

The settings page SHALL hold a "Harvest feeds" section after the GitHub harvest card, with one card per OpenCatalogi source: its name, its source address or slug, "Last run" with date, time, status and the number of datasets found (from the source's last-sync fields and the latest run summary of its flow), or "Never run", and the actions Run now, Switch off (or Switch on) and "Open the source in OpenRegister". "New" SHALL open the feed modal. Run now SHALL call OpenRegister's `POST /api/sources/{id}/sync`, which starts the source flow's manual trigger; the app SHALL NOT run a harvest itself. A run that OpenRegister skips with reason `already-running` SHALL be shown with that reason.

#### Scenario: An administrator runs a feed by hand
- **GIVEN** an enabled feed that has never run
- **WHEN** the administrator clicks "Run now"
- **THEN** a run of the source's flow starts
- **AND** after it ends the card shows "Last run" with its time and the number of datasets found

#### Scenario: Switching a feed off stops its schedule
<!-- @e2e exclude Flow state is OpenRegister's; proven by HarvestFeedServiceTest::testSwitchOffSavesSyncDisabled. -->
- **GIVEN** an enabled feed
- **WHEN** the administrator clicks "Switch off"
- **THEN** the source is saved with `syncEnabled: false` and the card offers "Switch on"

### Requirement: Harvested datasets stay drafts (REQ-HFI-004)

Every OpenCatalogi source SHALL carry `protectedFields` `publicationDate`, `depublicationDate` and `status` (and `unlisted` once the publication schema has it), so OpenRegister never writes them from a harvest, on create, on update or on a conflict resolution. A harvested publication SHALL therefore not be public until an editor publishes it. The seeded mapping `dcat-dataset-to-publication` SHALL NOT map any protected field.

#### Scenario: Three datasets become three drafts
- **GIVEN** a feed on the fixture catalogue with three datasets
- **WHEN** the feed runs for the first time
- **THEN** three publications exist in the target schema, none with a `publicationDate`
- **AND** none of them is returned by the public publications API

#### Scenario: An update does not publish
<!-- @e2e exclude Fail-closed contract; proven by HarvestFeedServiceTest::testEveryFeedProtectsThePublicationFields and OpenRegister's REQ-HAF-008 test. -->
- **GIVEN** a harvested draft and a mapping an administrator edited to map `dct:issued` onto `publicationDate`
- **WHEN** the dataset changes upstream and the feed runs
- **THEN** the publication is updated and still has no `publicationDate`

### Requirement: A harvested publication names its source (REQ-HFI-005)

The publication schema SHALL have the properties `source` (the dataset's `@id`) and `derivedFrom` (the OpenRegister source uuid), added through a register fragment. Every OpenCatalogi source SHALL carry `provenance` `{"externalIdProperty": "source", "sourceProperty": "derivedFrom"}`, so OpenRegister sets both after mapping and a mapping cannot override them. The publication detail page SHALL show "Harvested from" with the feed's name when `derivedFrom` is set.

#### Scenario: The source is on the publication
- **GIVEN** a mapping that tries to write `source` from the dataset's title
- **WHEN** the feed runs
- **THEN** the publication's `source` is the dataset's `@id` and its `derivedFrom` is the source's uuid
- **AND** its detail page shows "Harvested from" with the feed's name
