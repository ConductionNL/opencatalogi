---
status: in-progress
---

# WOO Compliance (Sitemaps, Robots, DIWOO)

## Purpose

OpenCatalogi supports Dutch WOO (Wet Open Overheid) compliance by generating XML sitemaps and robots.txt files that conform to the DIWOO metadata standard. This enables government organizations to make their publications discoverable by the Dutch government's central search index (KOOP/DIWOO). Sitemaps are generated per catalog and per WOO information category (informatiecategorie), mapping publications to the DIWOO XML schema with proper metadata including creation dates, publishers, file formats, and document handling information.

## Requirements

### Requirement: Generate XML sitemap index per catalog per WOO information category (WOO-001)
The system MUST generate an XML sitemap index per catalog per WOO information category.

**Priority:** Must **Status:** Implemented

#### Scenario: sitemap index generated for a catalog and category
<!-- @e2e exclude sitemap index XML read by the Woo-index harvester; no page. Proven by SitemapIndexGoldenTest::testIndexMatchesTheRecording, case "one source, three pages". -->
- GIVEN a catalog with slug "woo-publicaties" and `hasWooSitemap=true`
- WHEN a GET request is made to `/api/woo-publicaties/sitemaps/sitemapindex-diwoo-infocat014.xml`
- THEN the system MUST return a `<sitemapindex>` XML with `<sitemap>` entries for that catalog and WOO category

### Requirement: Generate XML sitemap with DIWOO Document metadata for publications (WOO-002)
The system MUST generate a category sitemap page in the DiWoo 0.9.8 sitemap structure: a sitemaps.org `urlset` with one `url` per downloadable file of the page's publications. The `urlset` MUST declare the sitemaps.org namespace as its default namespace, the `diwoo` namespace `https://standaarden.overheid.nl/diwoo/metadata/`, the `xsi` namespace, and an `xsi:schemaLocation` naming the sitemaps.org schema and the DiWoo schema of the version the app declares. Each `url` MUST hold, in this order, `loc` (the file's download URL), `lastmod` and one `diwoo:Document`. The page MUST hold the same documents, in the same order, as before this structure was adopted.

**Priority:** Must **Status:** Implemented

#### Scenario: DIWOO sitemap generated for publications
<!-- @e2e exclude Public XML contract; proven by SitemapServiceTest::testEveryDocumentOfAPageValidatesAgainstTheDiwooXsd and ::testEachUrlHoldsLocLastmodAndTheDocumentInThatOrder, which render a page through buildSitemap(). -->
- **GIVEN** publications with downloadable files exist for a catalog and WOO category
- **WHEN** a GET request is made to the `.../publications` sitemap endpoint
- **THEN** the response root MUST be a `urlset` in the sitemaps.org namespace
- **AND** each file MUST be one `url` whose children are `loc`, `lastmod` and `diwoo:Document`, in that order
- **AND** `diwoo:DiWoo` MUST NOT contain `loc` or `lastmod`

#### Scenario: an empty page is still a valid urlset
<!-- @e2e exclude Public XML contract; proven by SitemapServiceTest::testAPageWithoutFilesIsAnEmptyUrlset. -->
- **GIVEN** a catalog and category whose page has no downloadable files
- **WHEN** the sitemap page is requested
- **THEN** the response MUST be a `urlset` with no `url` children

### Requirement: Support all 17 WOO information categories (informatiecategorieen) (WOO-003)
The system MUST support all 17 WOO information categories (informatiecategorieen).

**Priority:** Must **Status:** Implemented

#### Scenario: every WOO category code is resolvable
<!-- @e2e exclude sitemap XML per category code read by the harvester; no page. Proven by WooCategoryRegistryTest::testEveryMandatoryCategoryCodeIsResolvable. -->
- GIVEN the 17 mandatory WOO information categories
- WHEN a sitemap request uses any of the `sitemapindex-diwoo-infocat001..017.xml` codes
- THEN the system MUST map the code to its category and generate a sitemap for it

### Requirement: Generate robots.txt with sitemap URLs for all WOO-enabled catalogs (WOO-004)
The system MUST generate a robots.txt with sitemap URLs for all WOO-enabled catalogs.

**Priority:** Must **Status:** Implemented

#### Scenario: robots.txt lists sitemap URLs
<!-- @e2e exclude robots.txt plain-text response; no page. Proven by RobotsControllerTest::testTwoWooCataloguesAndOneOther. -->
- GIVEN WOO-enabled catalogs exist
- WHEN a GET request is made to `/api/robots.txt`
- THEN the response MUST be plain text containing a `Sitemap: {url}` line for each WOO category of each qualifying catalog

### Requirement: Paginate sitemaps (max 1000 entries per page) (WOO-005)
The system MUST paginate sitemaps (max 1000 entries per page).

**Priority:** Must **Status:** Implemented

#### Scenario: sitemap pagination caps page size
<!-- @e2e exclude sitemap XML paging read by the harvester; no page. Proven by SitemapIndexPaginationTest::testOneEntryPerPageOfAThousand and SitemapServiceTest::testMaxPerPageDefaultsTo1000. -->
- GIVEN a catalog/category with more than 1000 publications
- WHEN sitemaps are generated
- THEN the system MUST split entries into pages of at most 1000 and expose additional `?page=N` sitemap entries

### Requirement: Map publication + file metadata to DIWOO Document XML structure (WOO-006)

The system MUST map publication and file metadata to the DIWOO Document XML structure, reading the DiWoo fields stored on the publication (REQ-DWP-001) and falling back to a derivation only for a record created before the DiWoo fields were introduced (REQ-DWP-004).

**Priority:** Must **Status:** Implemented, extended by diwoo-metadata-on-the-publication

#### Scenario: publication and file metadata mapped to DIWOO
<!-- @e2e exclude DIWOO XML mapping in the sitemap; no page -->
- GIVEN a publication with attached files
- WHEN the DIWOO sitemap is generated
- THEN each file MUST map to a `diwoo:Document` with loc, lastmod, officieleTitel, creatiedatum, publisher, verantwoordelijke, format, informatiecategorie, documentsoort when stored, language, geldigheid when stored, soortHandeling and atTime
- AND a document lacking a mandatory field after the fallback MUST be omitted from the page and reported by the DIWOO validator

### Requirement: Validate that requested category belongs to the catalog's schemas (WOO-007)
The system MUST validate that the requested category belongs to the catalog's schemas.

**Priority:** Must **Status:** Implemented

#### Scenario: schema not in catalog is rejected
<!-- @e2e exclude 400 XML response of the sitemap endpoint; no page. Proven by SitemapRequestGoldenTest::testValidationMatchesTheRecording, case "schema outside the catalog". -->
- GIVEN a valid category code maps to a schema the catalog does not include
- WHEN the sitemap endpoint is called
- THEN the system MUST return a 400 XMLResponse with "Schema not configured in catalog"

### Requirement: Only catalogs with `hasWooSitemap: true` appear in robots.txt (WOO-008)
Only catalogs with `hasWooSitemap: true` MUST appear in robots.txt.

**Priority:** Must **Status:** Bug (RobotsController does NOT check hasWooSitemap)

#### Scenario: robots.txt restricted to WOO-enabled catalogs
<!-- @e2e exclude robots.txt content rule; no page. Proven by RobotsControllerTest::testTwoWooCataloguesAndOneOther. -->
- GIVEN catalogs both with and without `hasWooSitemap=true`
- WHEN `/api/robots.txt` is generated
- THEN only catalogs with `hasWooSitemap: true` MUST contribute sitemap entries

### Requirement: All sitemap/robots endpoints are public (WOO-009)
All sitemap/robots endpoints MUST be public.

**Priority:** Must **Status:** Implemented

#### Scenario: sitemap endpoints require no authentication
<!-- @e2e exclude anonymous access to XML/robots endpoints, an HTTP authorization contract; no page. Proven by SitemapEndpointsArePublicTest. -->
- GIVEN an unauthenticated client
- WHEN it requests any sitemap or robots.txt endpoint
- THEN the request MUST succeed without authentication

### Requirement: Include file metadata: download URL, format, creation date, publisher, handling type (WOO-010)
The system MUST include file metadata: download URL, format, creation date, publisher, handling type.

**Priority:** Must **Status:** Implemented

#### Scenario: DIWOO document carries file metadata
<!-- @e2e exclude DIWOO XML document fields in the sitemap; no page. Proven by SitemapDocumentGoldenTest::testTheMappedDocumentMatchesTheRecordedOutput, case "every axis binds". -->
- GIVEN a file attached to a publication
- WHEN its `diwoo:Document` is generated
- THEN it MUST include the download URL, format, creation date, publisher, and handling type

### Requirement: `diwoo:informatiecategorie` is bound to the official TOOI value list (WOO-TOOI-001)

The system MUST resolve each `diwoo:informatiecategorie` to an official TOOI
informatiecategorie URI drawn from the bundled 17-category waardelijst, rather
than trusting free-object `tooiCategorieNaam`/`tooiCategorieUri` fields. A
publication's own category value MUST resolve to a value-list member; when it does,
the emitted `diwoo:informatiecategorie` MUST carry both the official `@resource`
URI and its canonical label. When a publication carries no per-object category
value at all, the system MUST fall back to the type-level default sourced from
the `woo-category-mapping` capability — an active `WooCategoryMapping` row keyed
by `(app: "opencatalogi", objectType: <the publication's schema slug>)` — before
treating the axis as unresolved. A category value (per-object or type-level
default) that does not resolve to a value-list member MUST NOT be emitted as a
free-text `@resource`.

#### Scenario: mapped category emits the official TOOI URI
<!-- @e2e exclude TOOI URI in the DIWOO XML; no page. Proven by SitemapCategoryMappingTest::testAMappedCategoryEmitsTheOfficialTooiUriAndLabel. -->

- **GIVEN** a publication in WOO category "Woo-verzoeken en -besluiten" (infocat014)
- **WHEN** its `diwoo:Document` is generated
- **THEN** `diwoo:informatiecategorie @resource` MUST be the official TOOI URI
  for that category
- **AND** the element text MUST be the category's canonical label

#### Scenario: unresolved category is not leaked as a literal
<!-- @e2e exclude TOOI URI in the DIWOO XML; no page. Proven by SitemapCategoryMappingTest::testAnUnresolvedCategoryIsNotLeakedAsALiteral. -->

- **GIVEN** a publication whose category value has no TOOI value-list mapping
- **AND** no active `WooCategoryMapping` row exists for the publication's schema slug
- **WHEN** its `diwoo:Document` is generated
- **THEN** the document MUST NOT carry a free-text `diwoo:informatiecategorie @resource`
- **AND** the document MUST be reported by the DIWOO validator (WOO-TOOI-004)

#### Scenario: publication with no declared category falls back to the type-level default
<!-- @e2e exclude TOOI URI in the DIWOO XML; no page. Proven by SitemapCategoryMappingTest::testAPublicationWithoutACategoryFallsBackToTheMapping. -->

- **GIVEN** a publication whose `category`, `tooiCategorieUri`, and `tooiCategorieNaam`
  fields are all absent
- **AND** an active `WooCategoryMapping` row exists for
  `(app: "opencatalogi", objectType: <the publication's schema slug>)`
- **WHEN** its `diwoo:Document` is generated
- **THEN** `diwoo:informatiecategorie @resource` MUST be the TOOI URI resolved from that
  `WooCategoryMapping` row
- **AND** the element text MUST be that row's resolved canonical label

#### Scenario: a publication's own category still wins over the type-level default
<!-- @e2e exclude TOOI URI in the DIWOO XML; no page. Proven by SitemapCategoryMappingTest::testAPublicationsOwnCategoryWins. -->

- **GIVEN** a publication that declares its own `category` value
- **AND** an active `WooCategoryMapping` row also exists for the publication's schema slug
- **WHEN** its `diwoo:Document` is generated
- **THEN** `diwoo:informatiecategorie` MUST reflect the publication's own declared category
- **AND** MUST NOT be overridden by the type-level default

### Requirement: `diwoo:publisher @resource` is a TOOI organisatie URI (WOO-TOOI-002)

The system MUST emit `diwoo:publisher @resource` as a valid TOOI organisatie
identifier URI (`https://identifier.overheid.nl/tooi/id/…`), resolved from the
publication's owning OpenRegister organisation via its `tooiIdentifier`
property, not as the organisation's OpenRegister UUID. When the organisation
carries no `tooiIdentifier`, the `@resource` attribute MUST be omitted (the
human-readable `#text` publisher MAY still be emitted) and the document MUST be
reported by the DIWOO validator.

#### Scenario: organisation with a TOOI identifier
<!-- @e2e exclude TOOI organisatie URI in the DIWOO XML; no page. Proven by SitemapOrganisationElementsTest::testThePublisherIsTheOwningOrganisationReadOncePerRequest (gm0855). -->

- **GIVEN** a publication whose owning organisation has
  `tooiIdentifier = https://identifier.overheid.nl/tooi/id/gemeente/gm0855`
- **WHEN** its `diwoo:Document` is generated
- **THEN** `diwoo:publisher @resource` MUST be that TOOI organisatie URI

#### Scenario: organisation without a TOOI identifier
<!-- @e2e exclude TOOI organisatie URI in the DIWOO XML; no page. Proven by SitemapServiceTest::testADocumentMissingAMandatoryFieldIsOmittedAndReported: the document is held back from the page, so no UUID reaches `@resource`, and the validator reports it. -->

- **GIVEN** a publication whose owning organisation has no `tooiIdentifier`
- **WHEN** its `diwoo:Document` is generated
- **THEN** `diwoo:publisher` MUST NOT carry a `@resource` that is the OR UUID
- **AND** the document MUST appear in the DIWOO validator report

### Requirement: `diwoo:soortHandeling` is bound to the DiWoo value list (WOO-TOOI-003)

The system MUST resolve `diwoo:soortHandeling` through the bundled DiWoo
soortHandeling waardelijst rather than emitting a hard-coded constant. The
default MUST remain `ontvangst` (a value-list member) for backwards
compatibility, but a publication or catalog MAY declare a different handling
type, which MUST resolve to a value-list member before it is emitted.

The publication schema MUST carry the property that holds that declaration,
`soortHandeling`, with the three members of the DiWoo documenthandelingen value
list as its enum. Without the property the renderer reads a value nothing can
store, so every document claims the default.

#### Scenario: default handling type resolves through the value list
<!-- @e2e exclude value-list resolution in the DIWOO XML; no page. Proven by SitemapHandlingTypeScenarioTest::testTheDefaultHandlingTypeResolvesThroughTheValueList. -->

- **GIVEN** a publication that declares no explicit handling type
- **WHEN** its `diwoo:Document` is generated
- **THEN** `diwoo:soortHandeling` MUST be `ontvangst` resolved as a value-list member

#### Scenario: declared handling type is honoured
<!-- @e2e exclude value-list resolution in the DIWOO XML; no page. Proven by SitemapHandlingTypeScenarioTest::testADeclaredHandlingTypeIsHonoured and ::testAHandlingTypeOffTheValueListIsNotEmitted. -->

- **GIVEN** a publication declaring handling type `vaststelling`
- **WHEN** its `diwoo:Document` is generated
- **THEN** `diwoo:soortHandeling` MUST be `vaststelling` from the value list

#### Scenario: the handling type is a stored choice on the publication

- **GIVEN** the shipped publication schema
- **WHEN** a publication is saved with `soortHandeling` set to `vaststelling`
- **THEN** validation passes and the value is stored
- **AND** a value outside the documenthandelingen list fails validation naming the property

> @e2e exclude Schema validation contract; PHPUnit validates the real payload with the Opis validator against the merged shipped schema (PublicationWooCategoryTest).

### Requirement: Bundled TOOI/DiWoo value lists and a DIWOO validator (WOO-TOOI-004)

The TOOI/DiWoo value lists (informatiecategorieën, organisatie-identificatoren,
soortHandeling, documentsoorten, talen) MUST be read from OpenRegister's
vocabulary register and refreshed from their national source (REQ-WVC-001,
REQ-WVC-002); OpenCatalogi MUST NOT ship a bundled copy. Admin/publisher
settings MUST provide a "Validate DIWOO output" action that runs the sitemap
mapping in a dry-run mode and reports, per document, any axis that could not
resolve to an official value-list URI. The validator MUST be advisory: it MUST
NOT prevent the sitemap from being served.

#### Scenario: value lists resolvable at render time
<!-- @e2e exclude value lists read while rendering the DIWOO XML; no page -->

- **GIVEN** OpenRegister's vocabulary register holds the TOOI schemes
- **WHEN** a DIWOO sitemap is generated
- **THEN** the informatiecategorie, organisatie, and soortHandeling value lists
  MUST be resolvable for binding

#### Scenario: validator reports an unresolved axis

- **GIVEN** a catalog with one publication whose organisation lacks a `tooiIdentifier`
- **WHEN** the publisher runs "Validate DIWOO output"
- **THEN** the report MUST list that document with the unresolved `publisher` axis
- **AND** the sitemap endpoint MUST still serve XML for the catalog
- @e2e exclude covered by tests/Unit/Service/SitemapServiceTest.php::testMapDiwooDocumentOmitsUnresolvedAxesAndReports (phpunit)

### Requirement: Harvester-readiness self-check validates the deployed public WOO surface (WOO-HR-001)

**Priority:** Must **Status:** Implemented

The system MUST provide an admin-triggered harvester-readiness self-check that
validates, using outbound HTTP requests against the instance's own public base
URL, every precondition for KOOP Woo-harvester ingestion:

1. `robots.txt` is publicly reachable (HTTP 200) and references the DIWOO
   sitemapindex location(s) rendered by `RobotsController`;
2. every WOO-enabled catalog's sitemapindex is publicly reachable and is
   well-formed XML;
3. each per-informatiecategorie sitemap referenced by a sitemapindex is
   publicly reachable, well-formed, and carries the `diwoo:` metadata
   extension elements;
4. the DIWOO metadata in a sampled sitemap validates against the bundled
   DIWOO XSD (same schema version used by the existing admin DIWOO
   validation endpoint);
5. a sampled publication URL from a sitemap resolves publicly with HTTP 200.

Each check MUST produce an individual `pass` / `fail` result with a
machine-readable reason on failure. A check that cannot run because its
prerequisite failed MUST report `skipped`, not `pass`. Outbound requests MUST
go through the existing SSRF-hardened outbound URL guard.

#### Scenario: fully harvestable instance reports all checks passing

- GIVEN an instance with at least one WOO-enabled catalog whose robots.txt,
  sitemapindex, category sitemaps and publication URLs are publicly reachable
  and DIWOO-valid,
- WHEN an admin runs the readiness self-check,
- THEN the report MUST list every check with status `pass`,
- AND the overall verdict MUST be `ready`.

> @e2e exclude Backend outbound-validation contract against the instance's own public surface; requires a publicly-resolvable deployment topology not present in the e2e harness; covered by PHPUnit tests with a mocked HTTP client.

#### Scenario: publicly unreachable sitemapindex fails the check with a reason

- GIVEN a WOO-enabled catalog whose sitemapindex URL returns HTTP 404 from
  the public base URL,
- WHEN an admin runs the readiness self-check,
- THEN the sitemapindex check MUST report `fail` with reason `http-404`,
- AND dependent per-category sitemap checks MUST report `skipped`,
- AND the overall verdict MUST be `not-ready`.

> @e2e exclude Same backend contract as above; PHPUnit with mocked HTTP client.

### Requirement: Readiness report is persisted and retrievable (WOO-HR-002)

**Priority:** Must **Status:** Implemented

The system MUST persist the most recent readiness report (per-check results,
overall verdict, run timestamp, checked base URL) and expose it via an
admin-gated endpoint so the settings UI can render the last-known state
without re-running the checks. Running a new self-check MUST replace the
persisted report atomically.

#### Scenario: last report is returned without re-running checks

- GIVEN a readiness self-check completed at time T,
- WHEN an admin requests the readiness report,
- THEN the persisted report from time T MUST be returned,
- AND no outbound validation requests may be made by that read.

> @e2e exclude Backend persistence contract; covered by PHPUnit.

### Requirement: Woo-index registration status is tracked in configuration (WOO-HR-003)

**Priority:** Must **Status:** Implemented

The system MUST track the organisation's Woo-index registration state as an
admin-editable configuration object with fields `status`
(`not_registered` | `requested` | `registered`), `registeredUrl` (the public
base URL registered in the Woo-index / Register van Overheidsorganisaties)
and `registeredAt` (date). The readiness report MUST include this
registration object, and when `status=registered` the self-check MUST verify
that `registeredUrl` matches the public base URL the checks ran against,
reporting a `url-mismatch` failure otherwise.

#### Scenario: registered URL mismatch is surfaced

- GIVEN registration status `registered` with `registeredUrl`
  `https://old.example.org`,
- AND the instance's configured public base URL is `https://new.example.org`,
- WHEN an admin runs the readiness self-check,
- THEN the registration check MUST report `fail` with reason `url-mismatch`.

> @e2e exclude Backend config contract; covered by PHPUnit.

### Requirement: Readiness endpoints are admin-gated and fail closed (WOO-HR-004)

**Priority:** Must **Status:** Implemented

The readiness run and report endpoints MUST be gated with
`#[AuthorizedAdminSetting]`. When the WOO configuration is absent or no
WOO-enabled catalog exists, the run endpoint MUST fail closed with an
explicit `not-configured` error (HTTP 409) rather than reporting `ready`,
and MUST NOT perform any outbound request.

#### Scenario: unconfigured instance refuses the check instead of passing

- GIVEN an instance with no WOO-enabled catalog,
- WHEN an admin runs the readiness self-check,
- THEN the endpoint MUST respond HTTP 409 with error `not-configured`,
- AND no outbound HTTP request may be made.

> @e2e exclude Backend auth/fail-mode contract; covered by PHPUnit.

### Requirement: A hand-over to a national channel calls the gateway with a real source (REQ-WND-001)

The hand-over to any national channel SHALL resolve the channel to an integriq source object named in the `channel_sources` setting and call the gateway with that object. A channel with no source configured SHALL fail before any call, with a message that names the channel and the setting.

#### Scenario: A configured channel is reached
<!-- @e2e exclude outbound call to the national publication gateway (server to server, external platform) -->

- **GIVEN** the Woo index channel has a source set in the Woo settings
- **WHEN** an admin requests registration with the Woo index
- **THEN** the gateway is called with that source object and the stored answer is the platform's reply

#### Scenario: A channel with no source
<!-- @e2e exclude outbound call to the national publication gateway (server to server, external platform) -->

- **GIVEN** the PLOOI channel has no source set
- **WHEN** a delivery to PLOOI is attempted
- **THEN** it fails with a message naming the PLOOI channel and the `channel_sources` setting
- **AND** nothing is recorded as delivered

### Requirement: Official notices travel by reference through the publication gateway (REQ-WND-002)

An official notice for the national publication platform SHALL be sent by dispatching a gateway delivery request for the `publicatie` gateway that carries a document reference and a publication instruction, and never the document itself. A request that integriq does not take SHALL be reported as unreachable and never as acknowledged.

#### Scenario: A notice is announced
<!-- @e2e exclude outbound publicatie delivery through the gateway (server to server, external platform) -->

- **GIVEN** a decision with a publication type and an effective date
- **WHEN** an admin announces it
- **THEN** a `publicatie` delivery request is dispatched with the reference and the instruction
- **AND** the response shows the delivery returned by integriq

#### Scenario: integriq is not installed
<!-- @e2e exclude outbound publicatie delivery through the gateway (server to server, external platform) -->

- **GIVEN** no integriq app answers the request
- **WHEN** an admin announces a decision
- **THEN** the response says the channel could not be reached
- **AND** the notice is not marked as sent

### Requirement: A publication that turns public is delivered to PLOOI when the catalogue asks for it (REQ-WND-003)

When a publication in a catalogue with `plooiDelivery` on becomes public, the app SHALL post its DiWoo metadata and document links to the PLOOI source and store `plooiStatus`, `plooiDeliveredAt` and `plooiIdentifier` on the publication. When a delivered publication changes in a DiWoo field or in its public documents, or stops being public, the app SHALL deliver the update or the withdrawal the same way (REQ-WNO-001). A failed delivery SHALL store `plooiStatus` as failed with the reason, SHALL raise a pipeline incident (REQ-WNO-004), and SHALL NOT block publishing.

#### Scenario: A publication is published
<!-- @e2e exclude needs a reachable PLOOI platform answering with its identifier (external national system) -->

- **GIVEN** a catalogue with `plooiDelivery` on and a PLOOI source set
- **WHEN** an editor publishes a publication in it
- **THEN** the publication shows the PLOOI delivery status and the identifier returned by the platform

#### Scenario: PLOOI refuses
<!-- @e2e exclude needs a reachable PLOOI platform answering with its identifier (external national system) -->

- **GIVEN** the PLOOI source answers with an error
- **WHEN** an editor publishes a publication
- **THEN** the publication is public
- **AND** its `plooiStatus` is failed with the platform's reason

### Requirement: The announce endpoint has a screen (REQ-WND-004)

The publication page SHALL offer an Announce action for an admin that calls `POST /api/publications/announce` and shows the delivery result per channel.

#### Scenario: An admin announces a decision

- **GIVEN** an admin on the page of a publication that is a decision
- **WHEN** the admin chooses Announce
- **THEN** the page lists each channel with its delivery result

### Requirement: A publication stores the Woo information category it belongs to (REQ-WPC-001)

The publication schema SHALL carry an optional property `wooCategory` whose value is one of the codes `infocat001` to `infocat018`, the members of version 4 of the `scw_woo_informatiecategorieen` waardelijst, or a code this instance added as data (REQ-WIC-001). A value outside that list SHALL fail validation against the publication schema, and no category sitemap SHALL list it.

#### Scenario: An editor files a publication

- **GIVEN** an editor on a publication in a Woo-enabled catalogue
- **WHEN** the editor chooses "Jaarplannen en jaarverslagen" in the category select and saves
- **THEN** the stored publication has `wooCategory` equal to `infocat012`

> @e2e exclude The value is written by the generic nc-vue data widget into OpenRegister; the stored property and its enum are proven by PHPUnit against the shipped schema fragment (PublicationWooCategoryTest).

#### Scenario: An unknown code is refused

- **GIVEN** a publication with `wooCategory` set to `infocat099`
- **WHEN** it is validated against the publication schema
- **THEN** validation fails with an error naming the property

> @e2e exclude Schema validation contract; PHPUnit validates the payload with the Opis validator against the shipped fragment (PublicationWooCategoryTest).

### Requirement: Each category sitemap lists the publications filed under it (REQ-WPC-002)

`GET` on the sitemap of category `infocat012` for a Woo catalogue SHALL list the publications of that catalogue whose `wooCategory` is `infocat012` and no others. On an instance that still runs a register titled `woo`, the schema-title lookup SHALL contribute its rows as well. The DiWoo information category of a listed document SHALL come from `wooCategory` when it is set.

#### Scenario: The harvester reads one category

- **GIVEN** three publications, two with `infocat012` and one with `infocat004`
- **WHEN** the national Woo index harvester requests the sitemap of `infocat012`
- **THEN** the sitemap lists exactly the two publications filed under it

> @e2e exclude Server-side XML sitemap generation with no browser surface; PHPUnit (SitemapServiceTest) builds the sitemap from three filed publications.

### Requirement: The editor is offered the 17 categories (REQ-WPC-003)

`GET /api/woo/categories` SHALL return every information category this instance serves, with its Dutch and English name, the waardelijst URI it publishes under and whether it is a waardelijst member or a local addition, for an admin or an editor. The publication form SHALL show them in a labelled select.

#### Scenario: The select lists all categories

- **GIVEN** an editor opening a new publication in a Woo-enabled catalogue
- **WHEN** the category select is opened
- **THEN** it lists every category this instance serves, each named in the user's language

> @e2e exclude The options come from the schema enum and its x-enum-labels through the generic nc-vue select; the enum, labels and Dutch names are asserted by PHPUnit (PublicationWooCategoryTest), the API list by tests/e2e/woo-category.spec.ts.

#### Scenario: The category list is read over the API
<!-- @e2e exclude HTTP contract of GET /api/woo/categories; the on-screen select is the scenario above -->

- **GIVEN** a signed-in user
- **WHEN** they call `GET /api/woo/categories`
- **THEN** the response lists every category, each with its code, Dutch name, English name, waardelijst URI and origin

### Requirement: The information categories are data, not code (REQ-WIC-001)

Adding an information category SHALL need no code change. `WooCategoryRegistry` SHALL serve the 18 members of the `scw_woo_informatiecategorieen` waardelijst together with every category stored as an `informationCategory` object, and the sitemap routes, the `robots.txt` lines, the national-index registration request and `GET /api/woo/categories` SHALL all be built from that one set. The sitemap file name of a category SHALL be `sitemapindex-diwoo-{code}.xml`, because the national harvester matches that name. Every category of the set, hidden or not, SHALL keep its sitemap index; a hidden category's index SHALL be well formed and empty (REQ-WVL-004, decision D5). Officer pick lists and `GET /api/woo/categories/public` SHALL leave hidden categories out and follow the administrator's order (REQ-WVL-002).

#### Scenario: An operator adds a category of their own

- **GIVEN** an admin stores an `informationCategory` with code `aanbestedingen` that publishes under `infocat018`
- **WHEN** the registry is read
- **THEN** `sitemapindex-diwoo-aanbestedingen.xml` is served, appears in `robots.txt` and is offered by `GET /api/woo/categories`
- **AND** no code was changed to get it

> @e2e exclude Server-side registry over an OpenRegister schema with no browser surface of its own; PHPUnit (WooCategoryRegistryTest) hands the registry the stored rows where OpenRegister hands them in.

#### Scenario: The art 3.1 category is one of the bundled members

- **GIVEN** a publication filed under `infocat018`
- **WHEN** the harvester requests `sitemapindex-diwoo-infocat018.xml`
- **THEN** the publication is listed with the TOOI URI `…/kern/c_816e508d`

> @e2e exclude The emitted XML carries this; PHPUnit (SitemapServiceTest, WooCategoryRegistryTest) asserts the file name and the URI.

#### Scenario: The set is stable for the harvester
<!-- @e2e exclude Sitemap and robots contract; proven by WooCategoryRegistryTest::testAHiddenCategoryKeepsItsSitemapIndexAndRobotsLine. -->

- **GIVEN** one hidden category
- **WHEN** `robots.txt` and that category's sitemap index are requested
- **THEN** `robots.txt` still names the index and the index is valid and empty

### Requirement: A locally added category publishes under a waardelijst member (REQ-WIC-002)

A stored `informationCategory` SHALL name, in `mapsTo`, the waardelijst member it is offered to the national index as. One whose `mapsTo` resolves to no member SHALL be refused: it SHALL get no record, no sitemap file and no route, its publications SHALL be listed by no sitemap, and the refusal SHALL be logged and reported by `rejected()`. A category whose code is already a waardelijst member SHALL be refused the same way, and the waardelijst member SHALL stay as it was. No category SHALL reach a sitemap without a waardelijst URI.

#### Scenario: A category that names no member publishes nothing

- **GIVEN** a stored `informationCategory` with code `verzonnen` whose `mapsTo` is `iets anders`
- **WHEN** the harvester requests `sitemapindex-diwoo-verzonnen.xml`
- **THEN** the request is refused with 400
- **AND** the category is absent from `robots.txt` and from the registration request
- **AND** `rejected()` names it with the reason

> @e2e exclude The refusal happens in the registry before any HTTP surface; PHPUnit (WooCategoryRegistryTest) asserts the absent record, the absent sitemap file and the recorded reason.

#### Scenario: A document filed under a refused category emits no category axis

- **GIVEN** a publication whose `wooCategory` is a refused local code
- **WHEN** its DiWoo document is rendered
- **THEN** `diwoo:informatiecategorie` is omitted and a violation is recorded
- **AND** no free-text `@resource` is emitted

> @e2e exclude Render-time fail-closed path; PHPUnit (WooCategoryRegistryTest, SitemapServiceTest) asserts the null resolution and the omitted axis.

### Requirement: A category names the schemas its sitemap lists (REQ-WIC-003)

A stored `informationCategory` MAY name schema slugs in `schemas`. When it does, the category's sitemap SHALL list publications from those schemas only, within the catalogue's own scope. When it names none, the catalogue's whole schema scope SHALL be searched, which is what the waardelijst members do. A named slug that no register declares SHALL narrow the search rather than widen it.

#### Scenario: Two categories list different schemas

- **GIVEN** a catalogue publishing the `publication` and `tender` schemas
- **AND** a stored category `aanbestedingen` naming `tender` only
- **WHEN** the harvester requests that category's sitemap
- **THEN** only `tender` rows filed under `aanbestedingen` are listed

> @e2e exclude Server-side query scoping with no browser surface; PHPUnit (WooCategoryRegistryTest) asserts the declared slugs and SitemapServiceTest the query they produce.

### Requirement: A batch publish from a Woo request files under the decision category (REQ-WPC-004)

Publishing a batch from a Woo request SHALL set `wooCategory` to `infocat014` on the publication record it stores on the batch.

#### Scenario: A batch is published

- **GIVEN** an approved Woo request batch
- **WHEN** the batch is published
- **THEN** the publication record stored on the batch has `wooCategory` equal to `infocat014`

> @e2e exclude Needs an approved batch with a completed approval chain, which the e2e harness does not seed; PHPUnit (WooServiceTest) publishes a batch and reads it back.

### Requirement: robots.txt names every Woo sitemap index on its own line (REQ-WIH-001)

The app's robots.txt at `GET /api/robots.txt` SHALL contain one `Sitemap:` line per category sitemap index of each catalogue whose `hasWooSitemap` is true, and no line for any other catalogue. Every line SHALL end in a line break character, never in the two characters backslash and n. The file SHALL allow the app's API paths, so a crawler that honours robots may fetch the sitemaps and the documents they list.

#### Scenario: Two Woo catalogues and one other
<!-- @e2e exclude robots.txt plain-text response read by harvesters; no page -->

- **GIVEN** catalogues `woo-a` and `woo-b` with `hasWooSitemap` true and catalogue `news` with it false
- **WHEN** a harvester requests `GET /index.php/apps/opencatalogi/api/robots.txt`
- **THEN** the response lists the sitemap indexes of `woo-a` and `woo-b`, each on its own line
- **AND** it lists nothing for `news`
- **AND** it contains no literal backslash-n

#### Scenario: The sitemap paths are allowed
<!-- @e2e exclude robots.txt plain-text response read by harvesters; no page -->

- **GIVEN** one Woo-enabled catalogue
- **WHEN** a harvester reads the app's robots.txt
- **THEN** it finds an `Allow:` line covering `/apps/opencatalogi/api/`

### Requirement: The administrator gets the rule that serves robots.txt at the domain root (REQ-WIH-002)

The Woo section of the admin settings SHALL show a ready Apache rule and a ready nginx rule that serve the app's robots.txt at `/robots.txt` on the instance's base URL. When the readiness check reports the root robots.txt as unreachable or without a sitemap line, the panel SHALL point at these rules.

#### Scenario: An administrator copies the nginx rule
@e2e exclude covered by src/views/settings/SettingsPanelsMounted.spec.js::shows both root rules, the requested registration and the Woo-index answer and ::copies a rule and says so on its button; a refused copy says to copy by hand (jest), and by tests/Unit/Service/WooRegistrationServiceTest.php::testTheRootRulesFollowTheBaseUrl (phpunit): the panel shows the nginx and Apache rules the server composes from the base URL, and each copy button puts its rule on the clipboard

- **GIVEN** an administrator on the Woo section of the OpenCatalogi admin settings
- **WHEN** they open the root robots.txt rule
- **THEN** they see an nginx `location = /robots.txt` block that targets the app's robots.txt route on their own base URL
- **AND** a copy button puts it on the clipboard

#### Scenario: A failing check points at the rule

- **GIVEN** a readiness report whose `robots-txt` check failed with `missing-sitemap-reference`
- **WHEN** the administrator opens the Woo section
- **THEN** the failed check says the root robots.txt does not reach the app and links to the rules

### Requirement: The Woo-index registration is requested through the gateway (REQ-WIH-003)

An administrator SHALL request the Woo-index registration with one action. The app SHALL compose the request from the organisation's name and TOOI identifier, the root robots.txt URL and the sitemap index URLs of every Woo-enabled catalogue, and hand it to the gateway's national Woo-index channel. The registration status SHALL move to `requested` only when the gateway answered, and the answer SHALL be stored with the time. When no gateway can take the request, nothing SHALL be recorded as sent, and the composed request SHALL be shown so the administrator can send it another way.

#### Scenario: The gateway takes the request
@e2e exclude covered by tests/Unit/Service/WooRegistrationServiceTest.php::testTheGatewayTakesTheRequest and tests/Unit/Controller/WooRegistrationControllerTest.php::testTheGatewayTakesTheRequest (phpunit): the registration moves to requested with the time and the gateway's answer, and the panel shows both (SettingsPanelsMounted.spec.js::shows both root rules, the requested registration and the Woo-index answer, jest)

- **GIVEN** integriq is installed with a `national-woo-index` source
- **WHEN** an administrator presses Request registration in the Woo section
- **THEN** the status shows requested, with the time and the gateway's answer

#### Scenario: No gateway is installed

- **GIVEN** no gateway app is installed
- **WHEN** an administrator presses Request registration
- **THEN** the status stays as it was
- **AND** the panel shows the composed request with the organisation, the robots.txt URL and every sitemap index URL

### Requirement: The readiness verdict stays current without anyone running it (REQ-WIH-004)

The harvester readiness check (WOO-HR-001) SHALL run once a day while at least one catalogue is Woo-enabled, and once whenever a catalogue's `hasWooSitemap` becomes true. The Woo section SHALL show when the last check ran.

#### Scenario: A catalogue is switched on
<!-- @e2e exclude background listener and daily job write the readiness report; nothing on a page changes in the WHEN -->

- **GIVEN** no catalogue was Woo-enabled
- **WHEN** an editor sets `hasWooSitemap` to true on a catalogue
- **THEN** a readiness report exists afterwards without anyone pressing Run check

#### Scenario: Nothing is Woo-enabled
<!-- @e2e exclude background listener and daily job write the readiness report; nothing on a page changes in the WHEN -->

- **GIVEN** no catalogue has `hasWooSitemap` true
- **WHEN** the daily job runs
- **THEN** it makes no outbound request and leaves the stored report unchanged

### Requirement: A publication rule names the information category its records are filed under (REQ-CVS-003)

A publication rule MUST name one Woo information category from the 17 the app
serves. A record published by the rule MUST carry that category as its
`wooCategory`, so it lands in that category's sitemap. The rule's preview MUST
show the category next to the records it would publish. A rule without a
category, or with a category the app does not serve, MUST NOT be saved.

#### Scenario: Council decisions are filed under their category
<!-- @e2e exclude publication rule applied by a backend listener when a record arrives; no page in the WHEN -->
- **GIVEN** a rule on record type "raadsbesluit" with category infocat004 and the condition status is "Vastgesteld"
- **WHEN** a council decision with status "Vastgesteld" arrives
- **THEN** it is public with `wooCategory` infocat004
- **AND** it is listed in the catalogue's sitemap for infocat004

#### Scenario: The preview shows the category
- **GIVEN** the same rule as a draft
- **WHEN** an administrator previews it
- **THEN** each record it would publish is shown with "Besluiten van de raad (infocat004)"
- @e2e exclude covered by tests/Unit/Service/Publication/PublicationRuleServiceTest.php::testAPreviewShowsTheRecordsAndThePropertiesBeforeTheRuleIsSaved (phpunit)

#### Scenario: A rule without a category
- **WHEN** an administrator saves a rule with no category
- **THEN** the save is refused and names the category field
- @e2e exclude covered by tests/Unit/Service/Publication/PublicationRuleServiceTest.php::testARuleWithoutACategoryIsRefusedAndNamesTheCategoryField (phpunit)


### Requirement: A document's lastmod follows its metadata as well as its file (REQ-WSD-001)

The `lastmod` of each DiWoo document in a category sitemap page SHALL be the latest of the file's modified time, the file's published time and the owning publication's last update time. A change to the publication's metadata alone SHALL move the `lastmod` of every document of that publication.

#### Scenario: An editor corrects the title of a published decision
<!-- @e2e exclude THEN is lastmod in the category sitemap XML read by the harvester; no page -->

- **GIVEN** a publication whose file was published on 1 March and whose title an editor corrects on 20 March
- **WHEN** the Woo-index harvester reads the category sitemap page that lists the file
- **THEN** that document's `lastmod` is 20 March

#### Scenario: A new file version is uploaded
<!-- @e2e exclude THEN is lastmod in the category sitemap XML read by the harvester; no page -->

- **GIVEN** a publication last edited on 1 March
- **WHEN** an editor replaces its file on 5 March and the harvester reads the sitemap page
- **THEN** that document's `lastmod` is 5 March

### Requirement: Documents of one publication say they belong together (REQ-WSD-002)

When a publication has two or more files in a category sitemap, every one of those documents SHALL carry an `isPartOf` relation. Without a marked main document, the relation SHALL point at the publication's public API URL. A publication with one file SHALL carry no relation.

#### Scenario: A decision with two annexes
<!-- @e2e exclude THEN is isPartOf in the category sitemap XML read by the harvester; no page -->

- **GIVEN** a publication with three files and no main document marked
- **WHEN** the harvester reads the sitemap page
- **THEN** each of the three documents carries `isPartOf` with the publication's public API URL as its resource

#### Scenario: A single document
<!-- @e2e exclude THEN is isPartOf in the category sitemap XML read by the harvester; no page -->

- **GIVEN** a publication with one file
- **WHEN** the harvester reads the sitemap page
- **THEN** that document carries no `isPartOf` and no `hasParts`

### Requirement: A main document lists its parts (REQ-WSD-003)

When exactly one file of a publication carries the label `main-document`, that document SHALL list every other file of the publication as a part, and every other document's `isPartOf` SHALL point at the main document. When more than one file carries the label, the sitemap SHALL fall back to REQ-WSD-002 and the DiWoo validator SHALL report the publication.

#### Scenario: An editor marks the decision as the main document
<!-- @e2e exclude THEN is hasParts in the category sitemap XML read by the harvester; no page -->

- **GIVEN** a publication with a decision and two annexes, and the decision's file labelled `main-document`
- **WHEN** the harvester reads the sitemap page
- **THEN** the decision's document lists both annexes as parts
- **AND** each annex's `isPartOf` points at the decision's document

#### Scenario: Two files marked by mistake

- **GIVEN** a publication where two files carry `main-document`
- **WHEN** an administrator runs Validate DIWOO output for the catalogue
- **THEN** the report names the publication and says two files are marked as the main document
- @e2e exclude covered by tests/Unit/Service/SitemapServiceTest.php::testValidatorReportsTwoMainDocuments (phpunit)

### Requirement: The publication stores its DiWoo metadata (REQ-DWP-001)

The publication schema SHALL declare these optional properties, added in a new fragment `lib/Settings/register.d/diwoo-metadata-on-the-publication.json` under the `publication` schema with its `slug` and a bumped `version`:

- `documentsoort`: string, the resource URI of a member of the DiWoo documentsoorten list (REQ-DWP-002).
- `fileDocumentsoorten`: object, keyed by the id of a file attached to the publication, each value a documentsoorten URI. It overrides `documentsoort` for that one file.
- `language`: string, a code from the bundled language list, default `nl`.
- `creationDate`: string, `format: date`, the day the document was made.
- `validFrom`: string, `format: date`, the day the content takes legal effect.
- `validUntil`: string, `format: date`, the day the content loses legal effect.

`title` SHALL be the official title (`diwoo:officieleTitel`). `validFrom` and `validUntil` SHALL be independent of `publicationDate` and `depublicationDate`. A `validUntil` before `validFrom` SHALL be refused. The national announcement (`NationalAnnounceWidget.vue`, `NationalIndexService::composeNotice()`) SHALL take its effective date from the stored `validFrom` when the editor gives none.

#### Scenario: An editor records the legal effect apart from the publication date
<!-- @e2e exclude Schema contract; proven by PublicationDiwooFieldsTest::testValidityDatesAreStoredApartFromThePublicationDate, which validates the payload with the Opis validator against the merged shipped schema. -->

- **GIVEN** a publication with `publicationDate` 2026-11-02
- **WHEN** it is saved with `validFrom` 2027-01-01 and `validUntil` 2030-12-31
- **THEN** the stored publication holds both dates and its `publicationDate` is still 2026-11-02

#### Scenario: A validity that ends before it starts
<!-- @e2e exclude Server-side refusal on the save path; proven by DiwooCompletenessListenerTest::testAValidityThatEndsBeforeItStartsIsRefused. -->

- **GIVEN** a publication with `validFrom` 2027-01-01
- **WHEN** it is saved with `validUntil` 2026-12-31
- **THEN** the save is refused naming `validUntil`

#### Scenario: The language defaults to Dutch
<!-- @e2e exclude Schema default; proven by PublicationDiwooFieldsTest::testTheLanguageDefaultsToDutch. -->

- **GIVEN** a publication saved without `language`
- **WHEN** it is read back
- **THEN** its `language` is `nl`

#### Scenario: The announcement takes the stored effective date
<!-- @e2e exclude Server-side composition of the national notice; proven by NationalIndexServiceTest::testTheNoticeTakesTheStoredValidFromAsItsEffectiveDate. -->

- **GIVEN** a publication with `validFrom` 2027-01-01
- **WHEN** a notice is composed for it without an effective date
- **THEN** the notice's `effectiveDate` is 2027-01-01

### Requirement: A document type comes from the national documentsoorten list (REQ-DWP-002)

OpenCatalogi SHALL bundle the DiWoo documentsoorten list as it is enumerated in the DiWoo value-list XSD the instance declares (`StandardsVersionService::DIWOO_LISTS_XSD`), with each member's code, Dutch label and resource URI, the XSD version and the source URL recorded beside it. `TooiVocabularyService` SHALL expose `resolveDocumentsoort(?string $value): ?array` returning `{code, label, uri}` for a URI, code or exact label (case-insensitive), and `documentsoortList(): array`. The same SHALL hold for the language list (`resolveLanguage()`, `languageList()`), taken from the vocabulary the DiWoo XSD names for the language element.

A pre-save listener SHALL rewrite a `documentsoort` or `fileDocumentsoorten` value given as a code or label to its URI, and SHALL refuse a value that resolves to no member. `GET /api/woo/documentsoorten` SHALL list the members as `{code, label, uri}` with the same posture as `GET /api/woo/categories`.

#### Scenario: A known document type given as a label
<!-- @e2e exclude Pre-save normalisation; proven by DiwooCompletenessListenerTest::testALabelIsStoredAsItsUri, built on the real ObjectCreatingEvent. -->

- **GIVEN** a publication saved with `documentsoort` `besluit`
- **WHEN** the save completes
- **THEN** the stored `documentsoort` is the resource URI of the member labelled besluit

#### Scenario: An unknown document type
<!-- @e2e exclude Pre-save refusal; proven by DiwooCompletenessListenerTest::testAnUnknownDocumentsoortIsRefused. -->

- **GIVEN** a publication saved with `documentsoort` `memo van de wethouder`
- **WHEN** the save runs
- **THEN** the save is refused naming `documentsoort`
- **AND** nothing is stored

#### Scenario: One file of a publication is an annex
<!-- @e2e exclude Sitemap XML contract; proven by SitemapServiceTest::testAFileOverrideGivesThatDocumentItsOwnType. -->

- **GIVEN** a publication with `documentsoort` for a decision and `fileDocumentsoorten` naming one file as an annex
- **WHEN** its DiWoo sitemap page is rendered
- **THEN** that file's `diwoo:Document` carries the annex type and the other files carry the decision type

### Requirement: A Woo publication without the metadata the Woo-index requires does not go public (REQ-DWP-003)

The mandatory DiWoo fields SHALL be the elements the DiWoo metadata XSD at `StandardsVersionService::DIWOO_METADATA_XSD` requires under `diwoo:DiWoo`, recorded in a fixture read from that XSD. At the time of writing these are expected to include the official title, the publisher with a TOOI organisation URI, the informatiecategorie, the creation date and the documenthandeling; where the XSD differs, the XSD wins.

A listener on OpenRegister's `ObjectCreatingEvent` and `ObjectUpdatingEvent`, `OCA\OpenCatalogi\Listener\DiwooCompletenessListener`, SHALL apply to a publication the DiWoo sitemaps would list: one with a `wooCategory`, or one in a schema a category declares (REQ-WIC-003). When the save leaves `publicationDate` set (public now or scheduled), and a mandatory field is missing or does not resolve through `TooiVocabularyService` or the category registry, the listener SHALL stop the event with errors naming every missing field, so OpenRegister refuses the save with `HookStoppedException`. A save without `publicationDate` SHALL be accepted: a draft may be incomplete. `WooService::publishBatch()` SHALL report the refusal with the fields named and SHALL NOT mark the batch published.

#### Scenario: A Woo publication without a category is not made public
<!-- @e2e exclude Fail-closed contract on OpenRegister's pre-save event; proven by DiwooCompletenessListenerTest::testAWooPublicationMissingAMandatoryFieldIsNotMadePublic, which fails on today's code because no listener exists and the save succeeds. -->

- **GIVEN** a publication in a schema the Woo category registry declares, with a title and a TOOI-resolvable organisation, and no `wooCategory`
- **WHEN** an editor saves it with `publicationDate` set to now
- **THEN** the save is refused naming `wooCategory`
- **AND** the publication is not public and does not appear in any DiWoo sitemap

#### Scenario: A scheduled publication is checked when it is scheduled, not when the date passes
<!-- @e2e exclude Pre-save refusal; proven by DiwooCompletenessListenerTest::testAScheduledWooPublicationIsCheckedWhenScheduled. -->

- **GIVEN** a Woo publication whose organisation has no TOOI identifier
- **WHEN** an editor sets its `publicationDate` to next week
- **THEN** the save is refused naming the publisher

#### Scenario: A draft may be incomplete
<!-- @e2e exclude Pre-save path; proven by DiwooCompletenessListenerTest::testADraftWithoutPublicationDateIsAccepted. -->

- **GIVEN** a Woo publication without `wooCategory` and without `publicationDate`
- **WHEN** it is saved
- **THEN** it is stored

#### Scenario: A complete Woo publication goes public
<!-- @e2e exclude Pre-save path; proven by DiwooCompletenessListenerTest::testACompleteWooPublicationIsAccepted. -->

- **GIVEN** a Woo publication with every mandatory field resolvable
- **WHEN** it is saved with `publicationDate` now
- **THEN** it is stored and public

#### Scenario: A publication outside the Woo is not held to DiWoo
<!-- @e2e exclude Pre-save path; proven by DiwooCompletenessListenerTest::testAPublicationNoWooCategoryListsIsNotChecked. -->

- **GIVEN** a publication in a schema no Woo category declares and without `wooCategory`
- **WHEN** it is saved with `publicationDate` now
- **THEN** it is stored and public

### Requirement: The sitemap emits the stored DiWoo values (REQ-DWP-004)

`SitemapService::mapDiwooDocument()` SHALL emit, from the stored fields: `diwoo:officieleTitel` from `title`, the document type from `fileDocumentsoorten[fileId]` or else `documentsoort`, the language from `language`, `diwoo:creatiedatum` from `creationDate`, the geldigheid start and end from `validFrom` and `validUntil`, and `diwoo:verantwoordelijke` with the same TOOI organisation URI as the publisher until a separate responsible organisation is stored. Element names and nesting SHALL follow the XSD fixture.

For a record created before the moment stored in app config `diwoo_fields_introduced_at` (written once by the repair step), a missing stored field SHALL fall back to today's derivation: `@self.created` for the creation date, `nl` for the language. A record created after that moment SHALL get no fallback. A document that, after the fallback, still lacks a mandatory field SHALL be omitted from the page and listed by `collectDiwooViolations()` with its location, the field and the reason. The page SHALL still be served (WOO-TOOI-004).

#### Scenario: The sitemap emits what the publication stores
<!-- @e2e exclude Sitemap XML contract on a public endpoint; proven by SitemapServiceTest::testTheDocumentCarriesTheStoredDiwooValues, which fails on today's code because no officieleTitel, document type, language or geldigheid is emitted. -->

- **GIVEN** a public Woo publication with title "Besluit parkeerregulering", `documentsoort` for a decision, `language` nl, `creationDate` 2026-09-30, `validFrom` 2027-01-01 and one public file
- **WHEN** its category sitemap page is requested
- **THEN** the file's `diwoo:Document` carries that official title, that document type, that language, creatiedatum 2026-09-30 and a geldigheid starting 2027-01-01
- **AND** its creatiedatum is not the moment the object was saved

#### Scenario: A legacy record falls back to the derivation
<!-- @e2e exclude Sitemap XML contract; proven by SitemapServiceTest::testALegacyRecordFallsBackToTheDerivation. -->

- **GIVEN** a public Woo publication created before `diwoo_fields_introduced_at`, without `creationDate` or `language`
- **WHEN** its category sitemap page is requested
- **THEN** its creatiedatum is the date of `@self.created` and its language is nl

#### Scenario: A legacy record the Woo-index would refuse is held back and reported
<!-- @e2e exclude Fail-closed sitemap contract; proven by SitemapServiceTest::testADocumentMissingAMandatoryFieldIsOmittedAndReported. -->

- **GIVEN** a legacy public Woo publication whose organisation has no TOOI identifier, and another complete one in the same category
- **WHEN** the category sitemap page is requested
- **THEN** the page lists only the complete one's documents
- **AND** `GET /api/{catalogSlug}/sitemaps/{categoryCode}/validate` lists the held-back document with the publisher field and the reason

#### Scenario: A new record gets no fallback
<!-- @e2e exclude Sitemap XML contract; proven by SitemapServiceTest::testARecordCreatedAfterTheMigrationGetsNoFallback. -->

- **GIVEN** a Woo publication created after `diwoo_fields_introduced_at` whose stored `creationDate` was removed directly in the database
- **WHEN** its category sitemap page is requested
- **THEN** its document is omitted and reported, not dated from `@self.created`

### Requirement: A documentsoort written into the summary is moved to its field (REQ-DWP-005)

The repair step `OCA\OpenCatalogi\Repair\MoveDocumentsoortOutOfSummary` SHALL be registered under `<post-migration>` in `appinfo/info.xml`, after `InitializeSettings`. It SHALL walk every publication object in every register through OpenRegister's `ObjectService`, the way `RenameDutchPublicationColumns` reaches every shard. For a publication whose trimmed `summary` resolves through `resolveDocumentsoort()` and whose `documentsoort` is empty, it SHALL set `documentsoort` to the member's URI and empty `summary`. It SHALL leave every other summary, and every publication that already has a `documentsoort`, as it is. It SHALL write `diwoo_fields_introduced_at` once, the first time it runs, and never move it. It SHALL report how many publications it moved and how many summaries it left. A second run SHALL move nothing.

#### Scenario: A summary that is a document type
<!-- @e2e exclude Repair step, no browser surface; proven by MoveDocumentsoortOutOfSummaryTest::testASummaryThatIsADocumentTypeIsMoved, which fails on today's code because the class does not exist. -->

- **GIVEN** a publication handed off by filinq with `summary` `besluit` and no `documentsoort`
- **WHEN** the repair step runs
- **THEN** its `documentsoort` is the URI of the besluit member and its `summary` is empty

#### Scenario: A real summary is left alone
<!-- @e2e exclude Repair step; proven by MoveDocumentsoortOutOfSummaryTest::testARealSummaryIsLeftAlone. -->

- **GIVEN** a publication with `summary` "Het college besluit over parkeren in de binnenstad"
- **WHEN** the repair step runs
- **THEN** its summary and `documentsoort` are unchanged

#### Scenario: The step runs twice
<!-- @e2e exclude Repair step idempotence; proven by MoveDocumentsoortOutOfSummaryTest::testASecondRunMovesNothing. -->

- **GIVEN** the repair step has run once
- **WHEN** it runs again
- **THEN** it reports zero moved and `diwoo_fields_introduced_at` is unchanged

#### Scenario: The step is registered
<!-- @e2e exclude Registration contract; proven by MoveDocumentsoortOutOfSummaryTest::testTheStepIsRegisteredPostMigration, which reads appinfo/info.xml. -->

- **WHEN** `appinfo/info.xml` is read
- **THEN** `OCA\OpenCatalogi\Repair\MoveDocumentsoortOutOfSummary` is a post-migration repair step after `InitializeSettings`

### Requirement: Woo-index fields come from the editable mapping when integriq answers (REQ-WIM-001)

For each publication in a Woo sitemap, the system SHALL dispatch integriq's `MappingExecutionRequestedEvent` with slug `woo-index-publication`, source app `opencatalogi` and the publication's fields, and SHALL use each of `publisher`, `officieleTitel`, `informatiecategorie` and `soortHandeling` from the output when it is a non-empty string. The event SHALL be dispatched at most once per publication per request.

#### Scenario: An administrator changes where the official title comes from
<!-- @e2e exclude Server-side XML; proven by SitemapServiceTest::testAMappedOfficialTitleIsInTheSitemap with a listener on the real event class. -->
- **GIVEN** integriq is installed and `woo-index-publication` maps `officieleTitel` from `summary`
- **WHEN** a Woo sitemap is generated for a publication with summary "Besluit windpark Oostpolder"
- **THEN** the document's official title is "Besluit windpark Oostpolder"

### Requirement: The sitemap never depends on the mapping answering (REQ-WIM-002)

When the event is not handled, is refused (`not-found`, `not-allowed`, `failed`) or a listener throws, the system SHALL use its built-in reads for all four fields, and the sitemap SHALL be generated. A field the output leaves empty SHALL use the built-in read for that field only.

#### Scenario: Without integriq nothing changes
<!-- @e2e exclude Fallback path; proven by SitemapServiceTest::testWithoutIntegriqTheSitemapIsUnchanged. -->
- **GIVEN** integriq is not installed
- **WHEN** a Woo sitemap is generated
- **THEN** its XML is the same as before this change

#### Scenario: A refused mapping falls back
<!-- @e2e exclude Fallback path; proven by PublicationIndexFieldMapperTest::testANotAllowedRefusalFallsBackAndIsKept. -->
- **GIVEN** the mapping's `callableBy` no longer lists `opencatalogi`
- **WHEN** a Woo sitemap is generated
- **THEN** all four fields use the built-in reads and the refusal `not-allowed` is kept for the readiness report

### Requirement: Mapped values are checked like built-in ones (REQ-WIM-003)

A mapped `informatiecategorie` SHALL resolve to a member of the TOOI informatiecategorieen list, a mapped `publisher` SHALL be a TOOI organisation URI and a mapped `soortHandeling` SHALL be a DiWoo value; a value that fails SHALL be recorded as a violation on the same axis as a built-in value.

#### Scenario: A wrong edit shows up in the readiness check
<!-- @e2e exclude Validation path; proven by PublicationIndexFieldMapperTest::testAMappedCategoryOutsideTheListIsAViolation. -->
- **GIVEN** the mapping returns `informatiecategorie` "vergaderstukken" (not a URI)
- **WHEN** the readiness self-check runs
- **THEN** it reports an `informatiecategorie` violation for that publication

### Requirement: The administrator sees where the fields come from (REQ-WIM-004)

The Woo readiness report SHALL state whether the Woo-index fields came from integriq's mapping or the built-in reads, which fields came from the mapping, and the refusal code and reason when there was one. The settings page's readiness card SHALL show that in one line.

#### Scenario: The settings page names the source
- **GIVEN** integriq answers the mapping for all four fields
- **WHEN** the administrator runs the readiness check on the settings page
- **THEN** the card reads "Woo-index fields from integriq mapping woo-index-publication"

### Requirement: A change to a delivered publication is delivered again (REQ-WNO-001)

`PlooiDeliveryListener::handle()` SHALL also queue a `PlooiDelivery` job when a publication that is public before and after the update has `plooiStatus` `delivered` and the update changed a field `SitemapService::mapDiwooDocument()` emits or the set of its public files. The job SHALL send the update, and a withdrawal for each document that is no longer public, through `NationalIndexService::deliverToPlooi()`. A publication that stops being public with `plooiStatus` `delivered` SHALL queue a withdrawal of the whole record. A change to a field DiWoo does not carry SHALL queue nothing.

#### Scenario: A corrected title reaches PLOOI without publishing again
<!-- @e2e exclude Server-side delivery; proven by PlooiDeliveryListenerTest::testAChangedTitleOnADeliveredPublicationQueuesAnUpdate, built on the real ObjectUpdatedEvent, which fails on today's code because the listener returns for a publication that was already public. -->

- **GIVEN** a public publication delivered to PLOOI
- **WHEN** an editor corrects its title
- **THEN** a PLOOI delivery job is queued for it, and after it runs `plooiDeliveredAt` is the new moment

#### Scenario: A removed annex is withdrawn from PLOOI
<!-- @e2e exclude Server-side delivery; proven by PlooiDeliveryServiceTest::testADocumentNoLongerPublicIsWithdrawn. -->

- **GIVEN** a delivered publication with two documents
- **WHEN** one document is withdrawn
- **THEN** the next delivery carries a withdrawal for that document

#### Scenario: An internal note changes nothing
<!-- @e2e exclude Server-side delivery; proven by PlooiDeliveryListenerTest::testAChangeOutsideDiwooQueuesNothing. -->

- **GIVEN** a delivered publication
- **WHEN** only `retentionNote` changes
- **THEN** no delivery is queued

### Requirement: The DiWoo output is validated as it is generated, against the current standard (REQ-WNO-002)

`SitemapService` SHALL validate each `diwoo:Document` it renders against the DiWoo metadata XSD shipped in `lib/Settings/diwoo/` (the same files as the test fixture of `diwoo-metadata-on-the-publication`), with `DOMDocument::schemaValidate()` on the document's fragment wrapped as the XSD requires. An invalid document SHALL be left out of the page, logged with the XSD errors, and listed by `collectDiwooViolations()` with reason `xsd-invalid`. A daily `TimedJob` `DiwooStandardCheck` SHALL read the current DiWoo metadata version from the standard's authority (the version index under `https://standaarden.overheid.nl/diwoo/metadata/`) and store it; when it is newer than `StandardsVersionService::DIWOO_VERSION` the readiness check SHALL fail with "DiWoo <new> is current; this instance emits <ours>". When the authority cannot be read it SHALL report "could not verify".

#### Scenario: An invalid document is held back at render time
<!-- @e2e exclude Sitemap XML contract; proven by SitemapServiceTest::testAnXsdInvalidDocumentIsLeftOutAndReported, which fails on today's code because nothing validates at render time. -->

- **GIVEN** a category page with two documents, one of whose rendered `diwoo:Document` violates the XSD
- **WHEN** the page is requested
- **THEN** the page lists only the valid document and is itself valid against the XSD
- **AND** the validator lists the other with `xsd-invalid` and the XSD message

#### Scenario: A newer DiWoo version is noticed
<!-- @e2e exclude Background job against a recorded authority response; proven by DiwooStandardCheckTest::testANewerVersionFailsReadiness and ::testAnUnreachableAuthorityIsNotCurrent. -->

- **GIVEN** the authority lists DiWoo 0.9.9 and the instance emits 0.9.8
- **WHEN** the job runs
- **THEN** the readiness check fails naming both versions and an incident is raised

### Requirement: The sitemaps are reconciled against the register daily (REQ-WNO-003)

A daily `TimedJob` `DiwooSitemapReconciliation` SHALL, per catalogue with `hasWooSitemap` and per category, count the public Woo publications and their public documents through the anonymous public read, collect the document locations from every sitemap page of that category, and store `{catalog, category, expected, listed, missing: [loc], extra: [loc], checkedAt, complete: bool}`. The readiness report SHALL show it. A missing or extra entry SHALL raise an incident. When a read fails, `complete` SHALL be false with the reason.

#### Scenario: A document missing from the sitemap is reported
<!-- @e2e exclude Background job; proven by DiwooSitemapReconciliationTest::testADocumentMissingFromTheSitemapIsReported, which fails on today's code because no reconciliation exists. -->

- **GIVEN** a category with three public documents in the register, one of which the sitemap does not list
- **WHEN** the reconciliation runs
- **THEN** the result lists that document under `missing` and an incident is raised

#### Scenario: A read failure is not a clean bill
<!-- @e2e exclude Fail-closed path; proven by DiwooSitemapReconciliationTest::testAFailedReadIsIncomplete. -->

- **GIVEN** a sitemap page that cannot be built
- **WHEN** the reconciliation runs
- **THEN** `complete` is false with the reason

### Requirement: A pipeline failure reaches a named group (REQ-WNO-004)

A schema `wooPipelineIncident` (`kind`, `subject`, `message`, `at`, `resolvedAt`) SHALL declare an `x-openregister-notifications` rule on `created` with channels `nc-notification` and `email` to the members of the group in app config `woo_incident_group`. `OCA\OpenCatalogi\Service\Disclosure\PipelineIncidents::raise(string $kind, string $subject, string $message): void` SHALL create one, coalescing an identical open incident within 24 hours. It SHALL be called on: a failing readiness check (`WooReadinessService`), a refused sitemap or category, a failed `publishBatch()`, a failed national hand-over (`NationalIndexService::deliver()`, `deliverToPlooi()`, `PlooiDeliveryService::deliver()`), a reconciliation gap and a stale DiWoo version. When `woo_incident_group` is empty, the readiness check SHALL fail with "nobody receives pipeline failures". The Woo settings SHALL offer the group setting and list open incidents.

#### Scenario: A failed PLOOI delivery reaches the Woo team
<!-- @e2e exclude failure of a background delivery to the external PLOOI platform; the e-mail lands in an outside inbox -->

- **GIVEN** `woo_incident_group` set to `woo-team` and a PLOOI source that answers an error
- **WHEN** a publication is delivered
- **THEN** members of `woo-team` get a Nextcloud notification and an e-mail naming the publication and the reason
- **AND** the Woo settings list the open incident

#### Scenario: Every failure path raises
<!-- @e2e exclude Wiring contract; proven by PipelineIncidentsWiringTest, one case per named failure path driven through its real caller, each failing on today's code because nothing raises. -->

- **WHEN** each named failure path fails
- **THEN** one `wooPipelineIncident` is created with its kind

### Requirement: Reads of non-public Woo records are logged (REQ-WAB-001)

The schemas `wooAssessment`, `wooBatch`, `depublication`, `wooRequest` and `publication` SHALL declare `x-openregister-processing: {logReads: true, activity: "opencatalogi-woo-records"}`, with their versions bumped. OpenCatalogi SHALL seed the processing activity `opencatalogi-woo-records` (purpose: carrying out the Woo; legal basis: legal obligation, Woo) through its register import. A read of one of these objects through OpenRegister's `ObjectService` SHALL then write a processing log entry attributed to that activity. The Woo readiness check SHALL report how many entries in the last 30 days fell back to OpenRegister's unclassified activity for these schemas.

#### Scenario: An officer reads an assessment and the read is logged
<!-- @e2e exclude Server-side log; proven by WooReadLoggingTest::testAReadOfAnAssessmentWritesAnAttributedEntry, which runs against OpenRegister's ProcessingLogService when it exists and fails on today's schemas because they do not opt in. -->

- **GIVEN** a `wooAssessment` and an officer who may read it
- **WHEN** the officer opens it
- **THEN** OpenRegister's processing log holds an entry for that object, the officer and the activity `opencatalogi-woo-records`

### Requirement: A test proves the public side cannot reach a non-public record (REQ-WAB-002)

`tests/Unit/Boundary/PublicBoundaryTest.php` SHALL read every route in `appinfo/routes.php` whose controller method carries `#[PublicPage]`, call each through its controller with an anonymous session against a fixture holding one object of each non-public kind (a draft publication, a scheduled one, a withdrawn one, an archived one, an unlisted one when that property exists, a `wooAssessment`, a `wooBatch`, a `depublication`, a `wooRequest`, and a withdrawn file on a public publication), with every id-taking route called with each fixture id, and SHALL fail when any response body contains a fixture's id or title. `tests/e2e/public-boundary.spec.ts` SHALL do the same over HTTP anonymously against the CI seed, which SHALL contain those kinds. Both SHALL also assert that every non-public OpenCatalogi route answers 401 or 403 to an anonymous caller.

#### Scenario: No public route returns a non-public record
<!-- @e2e exclude Proven by the boundary suite itself: PublicBoundaryTest::testNoPublicRouteReturnsANonPublicRecord and tests/e2e/public-boundary.spec.ts. -->

- **GIVEN** the fixture with every non-public kind
- **WHEN** every public route is called anonymously with every fixture id
- **THEN** no response contains a fixture's id or title
- **AND** every non-public route answers 401 or 403

#### Scenario: A new public route is covered by default
<!-- @e2e exclude Suite contract; proven by PublicBoundaryTest::testTheRouteListIsReadFromTheRouteTable, which fails when the suite's route count differs from the PublicPage count in appinfo/routes.php. -->

- **GIVEN** a developer adds a `#[PublicPage]` route
- **WHEN** the suite runs
- **THEN** that route is called without anyone adding it to a list

### Requirement: The officer side and acceptance installs stay out of search indexes (REQ-WAB-003)

`RobotsController::index()` SHALL add `Disallow` lines for OpenCatalogi's officer paths (`/apps/opencatalogi/` and `/index.php/apps/opencatalogi/` except the `api/` paths it allows today, and the OpenCatalogi settings paths). A middleware SHALL add `X-Robots-Tag: noindex, nofollow` to every OpenCatalogi response whose controller method is not `#[PublicPage]`. The admin setting `search_indexing` (`allowed` by default, or `blocked`) SHALL, when `blocked`, add `X-Robots-Tag: noindex, nofollow` to every OpenCatalogi response and make robots.txt `Disallow: /`, without closing the public side.

#### Scenario: Officer paths are not indexed
<!-- @e2e exclude Response headers and robots text; proven by RobotsControllerTest::testOfficerPathsAreDisallowed and NoIndexMiddlewareTest::testANonPublicResponseCarriesNoindex, which fail on today's code. -->

- **GIVEN** a default install
- **WHEN** robots.txt and an officer page are requested
- **THEN** robots.txt disallows the officer paths and still allows the API
- **AND** the officer page answers `X-Robots-Tag: noindex, nofollow`

#### Scenario: An acceptance install is not indexed
<!-- @e2e exclude Response headers; proven by NoIndexMiddlewareTest::testBlockedIndexingMarksEveryResponse. -->

- **GIVEN** `search_indexing` set to `blocked`
- **WHEN** a public sitemap page and robots.txt are requested
- **THEN** the sitemap answers with `noindex` and robots.txt disallows everything
- **AND** the sitemap is still served

### Requirement: Capabilities are rights granted per group (REQ-WAB-004)

A listener on OpenRegister's `PermissionsDeclaringEvent` SHALL declare the verbs `openInspection`, `openCommentPeriod`, `depublish`, `announceNationally`, `decideRetention`, `processWooBatch`, `publishWooBatch` and `requestWooRegistration` for app `opencatalogi` at the `schema` level, each with a description. Grants SHALL live in the `catalog` schema's `authorization` block, a verb mapped to a list of Nextcloud group ids. A listener on `CustomScopeEvaluatingEvent` SHALL decide these verbs: allow when the user is an administrator or in a granted group, deny otherwise, and deny when the groups or the block cannot be read. `OCA\OpenCatalogi\Service\CapabilityRights::may(string $verb, ?string $userId): bool` SHALL call `PermissionHandler::hasPermission()` with the catalog schema and the verb. These controller methods SHALL replace `#[AuthorizedAdminSetting]` with `#[NoAdminRequired]` and a `may()` check that answers 403 naming the verb: `InspectionController::open` (`openInspection`), `CommentPeriodController::open` (`openCommentPeriod`), `DepublicationController::depublish` and `acknowledgeWithdrawal` (`depublish`), `PublicationDisclosureController::announce` (`announceNationally`), `RetentionController::decide` (`decideRetention`), `WooController::createBatch`, `getBatch`, `updateAssessment`, `markReadyForReview` and `inventarislijst` (`processWooBatch`), `WooController::publishBatch` (`publishWooBatch`), `WooRegistrationController::request` and `confirm` (`requestWooRegistration`). The OpenCatalogi admin settings SHALL show a table of the eight rights with the groups granted each, editable by an administrator.

#### Scenario: A group may open inspection periods and nothing else

- **GIVEN** the group `ter-inzage` granted `openInspection` only, and a user in it who is not an administrator
- **WHEN** the user opens an inspection period on a publication
- **THEN** the period opens
- **AND** when the same user tries to publish a Woo batch the answer is 403 naming `publishWooBatch`

#### Scenario: The grant list cannot be read
<!-- @e2e exclude Fail-closed path; proven by CapabilityScopeListenerTest::testAnUnreadableGrantListDenies, built on the real CustomScopeEvaluatingEvent. -->

- **GIVEN** a catalog schema whose authorization block cannot be read
- **WHEN** a non-administrator asks for `openInspection`
- **THEN** the listener denies

#### Scenario: Every gated method checks its verb
<!-- @e2e exclude Wiring contract; proven by CapabilityRightsWiringTest::testEveryListedMethodChecksItsVerbAndHasNoAdminAttribute, which reads the controllers by reflection and fails on today's code. -->

- **WHEN** the controller methods listed above are read
- **THEN** none carries `#[AuthorizedAdminSetting]` and each calls `may()` with its verb before acting

### Requirement: A file's type comes from its bytes (REQ-PFF-001)

`OCA\OpenCatalogi\Service\FileFacts::mimeTypeOf(\OCP\Files\File $file): ?string` SHALL read at most the first 8 KB of the stored file and answer `IMimeTypeDetector::detectString()` on them, or `null` when the bytes cannot be read. `SitemapService::mapDiwooDocument()` SHALL take `diwoo:format` from that type (mapped to the DiWoo format list by MIME type), `DcatMappingService` SHALL take `dcat:mediaType` from it, and `WooService` SHALL store it as `wooAssessment.fileType`, overwriting a caller's value. When the caller's value differs, the assessment SHALL record `fileTypeClaimed` with the caller's value, and `collectDiwooViolations()` SHALL list the document with reason `type-mismatch`. When the type is `null`, `diwoo:format` SHALL be omitted and the document reported with reason `type-unreadable`; the extension SHALL NOT be used.

#### Scenario: A PDF named .docx is listed as a PDF
<!-- @e2e exclude Sitemap XML contract; proven by SitemapServiceTest::testTheFormatComesFromTheBytesNotTheName, which fails on today's code because the format is the extension. -->

- **GIVEN** a public Woo publication with a file named `besluit.docx` whose bytes are a PDF
- **WHEN** its DiWoo sitemap page is rendered
- **THEN** its `diwoo:format` is the PDF format
- **AND** the validator lists it with `type-mismatch`

#### Scenario: A caller's type is overwritten
<!-- @e2e exclude Service contract; proven by WooServiceTest::testTheAssessmentFileTypeIsTheDetectedTypeAndTheClaimIsKept. -->

- **GIVEN** an assessment saved with `fileType` `text/plain` for a PDF
- **WHEN** the document is assessed
- **THEN** `fileType` is `application/pdf` and `fileTypeClaimed` is `text/plain`

#### Scenario: Unreadable bytes give no format
<!-- @e2e exclude Fail-closed path; proven by SitemapServiceTest::testUnreadableBytesOmitTheFormatAndReportIt. -->

- **GIVEN** a file whose content read throws
- **WHEN** the sitemap page is rendered
- **THEN** the document has no `diwoo:format` and is reported `type-unreadable`

### Requirement: The published file carries its official title (REQ-PFF-002)

`OCA\OpenCatalogi\Service\Publication\EmbeddedTitleWriter::write(\OCP\Files\File $file, string $title, string $identifier): array` SHALL be called by `BatchPublicationWriter::attach()` and by the attachment upload path for a public publication, after `DocumentRedactor::assertPublishable()` has passed. For a PDF it SHALL append one incremental update holding a new Info dictionary with `/Title` and an XMP metadata stream with `dc:title` and `dc:identifier`, and a new trailer pointing at the previous cross-reference with `/Prev`; it SHALL NOT rewrite any earlier byte. For docx, xlsx, pptx, odt, ods and odp it SHALL set the core properties title and identifier through `ZipArchive`. It SHALL skip, with the reason, an encrypted PDF, a signed PDF and a PDF it cannot parse. It SHALL answer `{status: written|skipped|failed, hashBefore, hashAfter, reason?}`, which SHALL be stored on the attachment as `embeddedTitle`. For a redacted document `hashBefore` SHALL equal the verified `anonymizedDocumentHash`, and the first `size(before)` bytes of the published file SHALL equal the verified file.

#### Scenario: The published PDF carries the official title
<!-- @e2e exclude File bytes; proven by EmbeddedTitleWriterTest::testThePdfInfoAndXmpCarryTheTitle, which reads the result back with smalot/pdfparser and fails on today's code because nothing writes it. -->

- **GIVEN** a public publication titled "Besluit parkeerregulering binnenstad 2027" and a PDF whose own title is "Microsoft Word - concept v3"
- **WHEN** the PDF is attached
- **THEN** the published PDF's Info title and XMP `dc:title` read "Besluit parkeerregulering binnenstad 2027"
- **AND** its XMP `dc:identifier` is the publication's identifier

#### Scenario: The approved redaction is untouched
<!-- @e2e exclude Integrity contract with REQ-WRP-001; proven by EmbeddedTitleWriterTest::testTheVerifiedRedactedBytesAreAnExactPrefix. -->

- **GIVEN** a verified redacted PDF with hash H
- **WHEN** the title is written on publication
- **THEN** the published file's first bytes, of the redacted file's length, hash to H
- **AND** `embeddedTitle.hashBefore` is H

#### Scenario: A signed PDF is skipped and said so
<!-- @e2e exclude Fail-closed path; proven by EmbeddedTitleWriterTest::testASignedPdfIsSkippedWithTheReason. -->

- **GIVEN** a PDF carrying a digital signature
- **WHEN** it is attached
- **THEN** its bytes are unchanged and `embeddedTitle` reads `skipped` with reason `signed`

#### Scenario: The officer sees what was written

- **GIVEN** a publication with one PDF written and one signed PDF skipped
- **WHEN** an officer opens the attachments
- **THEN** the first shows "Title written into the file" and the second "Title not written: the file is signed"

### Requirement: A publication names its responsible organisation apart from its publisher (REQ-PRO-001)

The publication schema SHALL carry `responsibleOrganization`, `{"format": "uuid", "$ref": "nc-organisation"}`, optional. `SitemapService::mapDiwooDocument()` SHALL emit `diwoo:verantwoordelijke` with the TOOI organisation URI of `responsibleOrganization`, or of `organization` when it is empty, and SHALL keep emitting `diwoo:publisher` from `organization`. When the responsible organisation has no TOOI identifier, the element SHALL be omitted and `collectDiwooViolations()` SHALL report `verantwoordelijke` with the reason. When the DiWoo XSD fixture marks the element mandatory, `DiwooCompletenessListener` SHALL treat a missing TOOI identifier on the responsible organisation as a missing mandatory field. The publication form SHALL offer Responsible organisation with the same organisation picker as Publisher.

#### Scenario: A shared service centre publishes for a municipality
<!-- @e2e exclude Sitemap XML contract; proven by SitemapServiceTest::testVerantwoordelijkeComesFromTheResponsibleOrganisation, which fails on today's code because verantwoordelijke is the publisher. -->

- **GIVEN** a public Woo publication whose `organization` is "Servicecentrum Drechtsteden" and whose `responsibleOrganization` is "Gemeente Dordrecht", both with TOOI identifiers
- **WHEN** its category sitemap page is rendered
- **THEN** `diwoo:publisher` names the service centre's TOOI URI and `diwoo:verantwoordelijke` names the municipality's

#### Scenario: Without a separate responsible organisation
<!-- @e2e exclude Sitemap XML contract; proven by SitemapServiceTest::testWithoutAResponsibleOrganisationThePublisherIsResponsible. -->

- **GIVEN** a publication with no `responsibleOrganization`
- **WHEN** its DiWoo record is rendered
- **THEN** `diwoo:verantwoordelijke` is the publisher's TOOI URI

#### Scenario: A responsible organisation without a TOOI identifier
<!-- @e2e exclude Fail-closed path; proven by SitemapServiceTest::testAResponsibleOrganisationWithoutTooiIsOmittedAndReported. -->

- **GIVEN** a responsible organisation with no TOOI identifier
- **WHEN** the record is rendered and validated
- **THEN** no `diwoo:verantwoordelijke` literal is emitted and the validator reports it

#### Scenario: An editor sets the responsible organisation

- **GIVEN** a draft publication
- **WHEN** an editor picks "Gemeente Dordrecht" as Responsible organisation and saves
- **THEN** the publication page shows the publisher and the responsible organisation separately

### Requirement: The publisher's RSIN travels with every stored document (REQ-PRO-002)

`OCA\OpenCatalogi\Service\Publication\PublisherIdentity::of(array $publication): array` SHALL resolve `{rsin, name, tooi}` from the `nc-organisation` object `organization` refers to, and SHALL answer `rsin` only when it is nine digits that pass the 11-proef. When a document is attached to a public publication (`BatchPublicationWriter::attach()` and the attachment upload path), OpenCatalogi SHALL write `rsin`, `publisherName` and `publisherTooi` to the file's metadata through OpenRegister's file metadata service (route `files#updateMetadata`), and SHALL store `publisherRsin` on the publication. When `EmbeddedTitleWriter` (from `published-file-carries-its-facts`) exists, it SHALL also write the RSIN into the file's embedded metadata (XMP `dc:publisher` with the name and a property carrying the RSIN). When the RSIN is missing or invalid, nothing SHALL be stamped, the file metadata SHALL hold `rsinStatus: missing` with the reason, and the DiWoo validator SHALL list the document.

#### Scenario: The RSIN travels with the file
<!-- @e2e exclude File metadata contract; proven by PublisherIdentityTest::testTheRsinIsWrittenToTheFileMetadataOnAttach, which fails on today's code because nothing resolves or writes an RSIN. -->

- **GIVEN** an organisation with RSIN 002220647 and a public publication of that organisation
- **WHEN** a document is attached
- **THEN** the file's metadata holds `rsin` 002220647, the organisation's name and its TOOI identifier
- **AND** the publication holds `publisherRsin` 002220647

#### Scenario: An RSIN that fails the 11-proef
<!-- @e2e exclude Fail-closed path; proven by PublisherIdentityTest::testAnInvalidRsinIsNotStamped. -->

- **GIVEN** an organisation whose RSIN is 123456789, which fails the 11-proef
- **WHEN** a document is attached
- **THEN** no RSIN is written, the file metadata holds `rsinStatus: missing` with the reason, and the validator lists it

### Requirement: The organisation's own text sits beside the normative entry (REQ-WVL-001)

A schema `valueListChoice` SHALL hold `scheme` (URI), `entry` (concept URI), `order` (integer), `localLabel`, `explanation` (at most 1,000 characters), `hidden` (boolean) and `active` (boolean), readable by authenticated users and writable by administrators. A save that sets a property not in this list SHALL be refused. `OCA\OpenCatalogi\Service\Disclosure\ValueListView::entries(string $scheme): array` SHALL answer each concept of the scheme from OpenRegister's vocabulary register merged with its choice, as `{code, uri, sourceLabel, label, explanation, order, hidden, active, status}`, where `label` is `localLabel` when set and `sourceLabel` otherwise. A refresh of the scheme (`TooiSchemeRefresh`) SHALL NOT read or write `valueListChoice`. When choices cannot be read, `entries()` SHALL answer the concepts in source order with no choice applied and a flag `choicesUnavailable`.

#### Scenario: A refresh keeps the local label
<!-- @e2e exclude Background refresh; proven by ValueListViewTest::testARefreshChangesTheSourceLabelAndKeepsTheLocalOne, which fails on today's code because no overlay exists. -->

- **GIVEN** a category whose source label is "Bereikbaarheidsgegevens" and whose local label is "Contact en bereikbaarheid"
- **WHEN** the source renames it and the refresh runs
- **THEN** `sourceLabel` is the new name and `label` is still "Contact en bereikbaarheid"

#### Scenario: A normative field cannot be edited
<!-- @e2e exclude Pre-save refusal; proven by ValueListChoiceListenerTest::testANormativeFieldIsRefused, built on the real ObjectUpdatingEvent. -->

- **WHEN** an administrator saves a choice that sets `code` or `uri`
- **THEN** the save is refused naming the field

### Requirement: The administrator's order drives every pick list (REQ-WVL-002)

The Woo settings SHALL show each list (information categories, soort handeling, documentsoorten) with Move up and Move down buttons per entry, keyboard operable with a live-region announcement, writing `order`. `GET /api/woo/categories`, the publication form's category, handling and document type pickers, and `GET /api/woo/categories/public` SHALL list entries by `order`, then by source order.

#### Scenario: An administrator puts the most used category first

- **GIVEN** the 17 categories in source order
- **WHEN** an administrator moves "Subsidieverplichtingen anders dan met beschikking" to the top with the keyboard and saves
- **THEN** an officer creating a publication sees it first in the category picker

### Requirement: A category explanation is served publicly (REQ-WVL-003)

`GET /api/woo/categories/public` (public, CORS) SHALL answer the categories that are not hidden as `{code, uri, label, explanation, order}`. The Woo settings SHALL let an administrator write the explanation per category. This is the contract the portal's category filter reads.

#### Scenario: The explanation is served publicly
<!-- @e2e exclude Public API contract for the portal; proven by PublicCategoriesTest::testTheExplanationIsServedAndHiddenCategoriesAreNot, which fails on today's code because the route does not exist. -->

- **GIVEN** an explanation for "Convenanten" and one hidden category
- **WHEN** an anonymous client calls `GET /api/woo/categories/public`
- **THEN** "Convenanten" carries the explanation and the hidden category is absent

### Requirement: Categories that do not apply are hidden, and their sitemap stays valid (REQ-WVL-004)

The Woo settings SHALL let an administrator set `woo_organisation_type` (gemeente, provincie, waterschap, gemeenschappelijke regeling, rijksoverheid, zelfstandig bestuursorgaan, overig). `lib/Settings/category-applicability.json` SHALL propose, per type, the categories that do not apply, each with its legal basis in the Woo; an entry without a cited basis SHALL NOT be proposed. On choosing a type the page SHALL show the proposal for the administrator to confirm or change per category, writing `hidden`. A hidden category SHALL be absent from officer pick lists and from `GET /api/woo/categories/public`. Its sitemap index SHALL still be served as a well-formed `sitemapindex` in the sitemaps.org namespace with no entries, the same document every category without publications answers. (The sitemaps.org `siteindex.xsd` requires at least one `sitemap` element, so no index without entries validates against it; the requirement is the well-formed empty index, not schema validity.) Hiding a category with publications filed under it SHALL be refused, naming the count.

#### Scenario: A water board hides the categories it never publishes

- **GIVEN** an administrator of a water board
- **WHEN** they set the organisation type to waterschap and confirm the proposal
- **THEN** the proposed categories are hidden from the officer picker

#### Scenario: A hidden category's sitemap stays served and empty
<!-- @e2e exclude Sitemap XML contract; proven by SitemapServiceTest::testAHiddenCategoryServesAnEmptyValidIndex, which fails on today's code because no category can be hidden. -->

- **GIVEN** a hidden category with no publications
- **WHEN** its sitemap index is requested
- **THEN** it answers a well-formed sitemap index in the sitemaps.org namespace with no entries

#### Scenario: A category in use cannot be hidden
<!-- @e2e exclude Pre-save refusal; proven by ValueListChoiceListenerTest::testHidingACategoryInUseIsRefused. -->

- **GIVEN** a category with three publications
- **WHEN** an administrator hides it
- **THEN** the save is refused naming three publications

### Requirement: The administrator activates the organisations the installation publishes for (REQ-WVL-005)

The Woo settings SHALL let an administrator search the TOOI organisation scheme in OpenRegister's vocabulary register and activate entries, writing `active` on their choice. Activating SHALL link the OpenRegister organisation that carries that TOOI identifier, or create one with the TOOI identifier and the source name. Once an organisation is activated, the publisher and responsible-organisation pickers SHALL offer only organisations whose TOOI identifier is activated, to non-administrators and administrators alike; while none is activated they SHALL offer every organisation, so an installation that never curated keeps its choice. `SitemapService` SHALL emit a publisher or responsible organisation only when its TOOI identifier is activated, and report the rest through the DiWoo validator.

#### Scenario: Only activated organisations are offered

- **GIVEN** an installation that activated "Gemeente Dordrecht" and "Gemeente Zwijndrecht" out of the TOOI register
- **WHEN** an officer opens the publisher picker
- **THEN** exactly those two are offered

#### Scenario: A publication under an organisation that was not activated
<!-- @e2e exclude Sitemap XML contract; proven by SitemapServiceTest::testAPublisherNotActivatedIsOmittedAndReported. -->

- **GIVEN** a legacy publication whose organisation's TOOI identifier is not activated
- **WHEN** its sitemap page is rendered
- **THEN** no publisher is emitted for it and the validator reports it

### Requirement: The TOOI lists are read from OpenRegister's vocabulary register (REQ-WVC-001)

`TooiVocabularyService` SHALL resolve informatiecategorieën, soort handeling, organisaties, documentsoorten and talen through OpenRegister's vocabulary register (the concept repository behind `vocabulary#resolveByUri`, `resolveByNotation` and `listConcepts`), keeping its public method names and return shapes. `lib/Settings/tooi_waardelijsten.json` SHALL be removed. When the register cannot be read, a resolve SHALL throw; callers SHALL treat it as unresolved (omit and report in DiWoo, refuse on save), never fall back to a bundled copy. A deprecated concept SHALL resolve for existing records and SHALL be refused for a new value. A publication property that holds a list value (`wooCategory`, `soortHandeling`, `documentsoort`, `language`) SHALL declare `x-openregister-concepts` with its scheme and `store: uri` once every writer of that property sends the member's URI. Until then the app SHALL check membership itself on every write path (`DiwooCompletenessListener` refuses a documentsoort outside the list, `ValueListMembership` refuses a deprecated member as a new value), because OpenRegister refuses a code or a label under `store: uri`.

#### Scenario: A list property keeps its check in the app until its writers send URIs
<!-- @e2e exclude Schema declaration; proven by ConceptPropertyDeclarationTest::testAListPropertyKeepsItsCheckInTheAppUntilItsWritersSendUris. -->

- **GIVEN** the publication schema as the app imports it
- **WHEN** `wooCategory`, `soortHandeling`, `documentsoort` and `language` are read
- **THEN** none declares `x-openregister-concepts`
- **AND** a documentsoort outside the national list is refused on save by the app

#### Scenario: The category comes from the register
<!-- @e2e exclude Service source; proven by TooiVocabularyServiceTest::testTheCategoryResolvesFromTheVocabularyRegister, which fails on today's code because the service reads the bundled JSON. -->

- **GIVEN** the vocabulary register seeded with the 17 informatiecategorieën
- **WHEN** `resolveInformatiecategorie('infocat012')` is called
- **THEN** it answers the URI and label from the register

#### Scenario: An unreadable register is not a stale list
<!-- @e2e exclude Fail-closed path; proven by TooiVocabularyServiceTest::testAnUnreadableRegisterThrows. -->

- **GIVEN** a vocabulary read that throws
- **WHEN** a category is resolved
- **THEN** the call throws and no bundled value is used

### Requirement: Each scheme is refreshed from its national source daily (REQ-WVC-002)

A daily `TimedJob` `TooiSchemeRefresh` SHALL, for each scheme OpenCatalogi uses, download the JSON-LD from the source URL recorded in app config `tooi_scheme_sources` (seeded with the TOOI value-list download URLs) and call OpenRegister's `VocabularyImportService::importJsonLd()`, storing per scheme `{lastRefreshAt, created, updated, deprecated, error}`. It SHALL NOT import when the download fails or does not parse, or when the import would deprecate more than a third of the scheme's active concepts; it SHALL then keep the scheme as it is and raise a pipeline incident (`woo-national-output-assurance`, or a log error when that change is not merged).

#### Scenario: A new TOOI entry is usable the next day without a release
<!-- @e2e exclude Background job against a recorded source; proven by TooiSchemeRefreshTest::testANewConceptFromTheSourceIsImported, which fails on today's code because no job exists. -->

- **GIVEN** the documentsoorten source gains an entry "Adviesaanvraag"
- **WHEN** the job runs
- **THEN** the register holds the new concept and a publication can be saved with it, with no new release

#### Scenario: A broken download empties nothing
<!-- @e2e exclude Fail-closed path; proven by TooiSchemeRefreshTest::testAMassDeprecationIsRefused and ::testAFailedDownloadKeepsTheScheme. -->

- **GIVEN** a source answer holding 2 of 40 documentsoorten
- **WHEN** the job runs
- **THEN** nothing is imported, the 40 concepts stay active and a failure is raised

#### Scenario: A fresh install does not wait for the first cron tick
<!-- @e2e exclude Install-time repair step against a register double; proven by FillEmptyValueListsTest::testAnEmptySchemeIsFilledAtInstall and ::testFilledListsAreNotDownloadedAgain. -->

- **GIVEN** a new instance on which OpenCatalogi is installed and the vocabulary register holds none of its schemes
- **WHEN** the install's repair steps run (before any cron tick, for example an example set installed right after `occ app:enable`)
- **THEN** the same guarded refresh the daily job runs fills the lists, so a Woo publication with a valid `wooCategory` and `soortHandeling` can be published
- **AND** a register that already holds every scheme downloads nothing, and a failed download fails neither the install nor the upgrade

### Requirement: Refusal grounds come from dossiq, with a read-only snapshot for redaction only (REQ-WVC-003)

`WooService::WEIGERINGSGRONDEN` SHALL be removed. `OCA\OpenCatalogi\Service\Disclosure\RefusalGrounds::list(): array` SHALL, when dossiq is installed, answer `OCA\Dossiq\Woo\WooRefusalGrounds::list()` (keys `id, code, article, paragraph, letter, label, description, parent, status, legalSource`), and SHALL let `WooRefusalGroundsUnavailable` propagate. When dossiq is not installed, it SHALL answer the entries of `lib/Settings/woo-refusal-grounds.snapshot.json`, a vendored copy of dossiq's REQ-WRG-008 snapshot with its version, marked `source: snapshot`. `WooService::updateAssessment()` SHALL accept a ground only when its `code` is in that list, and the assessment form SHALL offer the list. The snapshot SHALL serve only the redaction assessment of publication batches (row 4.8); it SHALL NOT be offered to any Woo request path (D12). The Woo settings SHALL say, when the snapshot is in use, that the grounds come from a fixed copy, can be picked but not edited, and are maintained in dossiq. A repair step SHALL map stored `weigeringsgronden` codes on `wooAssessment` to dossiq's codes with the mapping dossiq's REQ-WRG-006 uses, leave an unmappable code as it is, flag it, and list it.

#### Scenario: With dossiq, its list is the list
<!-- @e2e exclude Cross-app call; proven by RefusalGroundsTest::testWithDossiqTheListIsDossiqs, built on a double of WooRefusalGrounds with REQ-WRG-007's exact keys, and its matching test on the dossiq side. -->

- **GIVEN** dossiq installed with a ground 5.1.2.e and a retired ground
- **WHEN** an officer cites grounds on an assessment
- **THEN** 5.1.2.e is offered and accepted, and the retired one is not offered

#### Scenario: dossiq is installed but unreadable
<!-- @e2e exclude Fail-closed path; proven by RefusalGroundsTest::testAnUnreadableDossiqRefusesTheSaveAndDoesNotUseTheSnapshot. -->

- **GIVEN** dossiq installed and `list()` throwing `WooRefusalGroundsUnavailable`
- **WHEN** an officer saves an assessment with a ground
- **THEN** the save is refused with the reason and the snapshot is not used

#### Scenario: Without dossiq, grounds can be picked for redaction and not edited

- **GIVEN** no dossiq
- **WHEN** an administrator opens the Woo settings, and an officer redacts a document for publication
- **THEN** the settings say the grounds are a fixed copy maintained in dossiq
- **AND** the officer can cite 5.1.2.e from the snapshot on a redacted passage

### Requirement: Every list entry is on one page for integrators (REQ-WVC-004)

`GET /api/value-lists` (public, CORS) SHALL answer every entry of every list OpenCatalogi uses (the TOOI schemes of REQ-WVC-001, the DCAT lists in `dcat_waardelijsten.json`, and the refusal grounds of REQ-WVC-003) as `{scheme, schemeUri, code, label, uri, status, lastRefreshAt}`, filterable by `scheme`. A public page `/apps/opencatalogi/value-lists` SHALL render the same, grouped per scheme, with a copy button per URI.

#### Scenario: An integrator copies a URI

- **GIVEN** the published value-lists page
- **WHEN** an integrator opens it and filters on documentsoorten
- **THEN** each entry shows its code, label, URI and status, and the URI can be copied with one button

#### Scenario: The JSON lists what the page shows
<!-- @e2e exclude Public API contract; proven by ValueListsControllerTest::testEveryUsedSchemeIsListedWithUris, which fails on today's code because the route does not exist. -->

- **WHEN** `GET /api/value-lists` is requested anonymously
- **THEN** it answers entries for every scheme OpenCatalogi uses, each with a URI

### Requirement: The Woo information categories are audited data, not a constant (REQ-WVC-005)

`WooCategory::ALL` SHALL no longer be the source of the Woo information categories. `Woo\WooCategoryRegistry` SHALL read the categories (code, Dutch and English label, URI, status) from the informatiecategorieën scheme in OpenRegister's vocabulary register, and SHALL merge the categories an operator added as data as it does today. The English label SHALL come from the concept's English label when the scheme carries one, and otherwise from the app's translation of the Dutch label in `l10n/`; it SHALL NOT come from a PHP constant. `BatchPublicationWriter` and `SavedSearchService` SHALL test membership through `WooCategoryRegistry::find()` instead of `WooCategory::ALL`. `WooCategory::WOO_REQUEST` MAY stay as a code. Every create, update and deprecation of an informatiecategorie concept, whether written by `TooiSchemeRefresh` or by an administrator, and every create, update and delete of an operator-added category, SHALL leave an OpenRegister audit trail row with who (the administrator, or `system` for the refresh job), when, and the values before and after. When audit trails are switched off for the vocabulary register, `TooiSchemeRefresh` SHALL NOT import the informatiecategorieën scheme; it SHALL keep the scheme as it is and raise the failure, because a category change nobody can trace is what the row forbids. This is the OpenCatalogi half of row 12.30; the organisation half is `openregister/history-schema-and-settings-edits-audited`.

#### Scenario: A category label changed at the source is on the audit trail
<!-- @e2e exclude Background job against a recorded source; proven by TooiSchemeRefreshTest::testACategoryChangeIsOnTheAuditTrailWithBeforeAndAfter, which fails on today's code because the categories are a PHP constant and no job exists. -->

- **GIVEN** the informatiecategorieën source renames infocat012
- **WHEN** the refresh job runs
- **THEN** the register holds the new label
- **AND** the audit trail of that concept holds one row with actor `system`, the time, the old label and the new label

#### Scenario: The categories no longer come from the constant
<!-- @e2e exclude Source of a registry; proven by WooCategoryRegistryTest::testTheCategoriesComeFromTheRegisterNotTheConstant, which fails on today's code because the registry merges WooCategory::ALL. -->

- **GIVEN** the vocabulary register holds 17 art. 3.3 categories and one deprecated category
- **WHEN** the registry lists the categories for a new publication
- **THEN** it answers the 17 from the register plus the operator's own, and not the deprecated one

#### Scenario: No audit trail, no refresh of the categories
<!-- @e2e exclude Fail-closed path; proven by TooiSchemeRefreshTest::testWithoutAuditTrailsTheCategoriesAreNotRefreshed. -->

- **GIVEN** audit trails switched off for the vocabulary register
- **WHEN** the refresh job runs with a changed category at the source
- **THEN** the informatiecategorieën scheme is not imported and a failure is raised

## Data Model

### WOO information categories

The waardelijst members mapped to sitemap file names. The set is served by `WooCategoryRegistry`, not by a constant, so a category this instance added appears beside these without a code change.

| Code | Category (Dutch) |
|------|-----------------|
| sitemapindex-diwoo-infocat001.xml | Wetten en algemeen verbindende voorschriften |
| sitemapindex-diwoo-infocat002.xml | Overige besluiten van algemene strekking |
| sitemapindex-diwoo-infocat003.xml | Ontwerpen van wet- en regelgeving met adviesaanvraag |
| sitemapindex-diwoo-infocat004.xml | Organisatie en werkwijze |
| sitemapindex-diwoo-infocat005.xml | Bereikbaarheidsgegevens |
| sitemapindex-diwoo-infocat006.xml | Bij vertegenwoordigende organen ingekomen stukken |
| sitemapindex-diwoo-infocat007.xml | Vergaderstukken Staten-Generaal |
| sitemapindex-diwoo-infocat008.xml | Vergaderstukken decentrale overheden |
| sitemapindex-diwoo-infocat009.xml | Agenda's en besluitenlijsten bestuurscolleges |
| sitemapindex-diwoo-infocat010.xml | Adviezen |
| sitemapindex-diwoo-infocat011.xml | Convenanten |
| sitemapindex-diwoo-infocat012.xml | Jaarplannen en jaarverslagen |
| sitemapindex-diwoo-infocat013.xml | Subsidieverplichtingen anders dan met beschikking |
| sitemapindex-diwoo-infocat014.xml | Woo-verzoeken en -besluiten |
| sitemapindex-diwoo-infocat015.xml | Onderzoeksrapporten |
| sitemapindex-diwoo-infocat016.xml | Beschikkingen |
| sitemapindex-diwoo-infocat017.xml | Klachtoordelen |
| sitemapindex-diwoo-infocat018.xml | Inspanningsverplichting art 3.1 Woo |

### DIWOO Document Metadata Mapping

Each file attached to a publication generates a `diwoo:Document` with:

| DIWOO Field | Source |
|-------------|--------|
| loc | file.downloadUrl |
| lastmod | file.published or publication.@self.updated |
| diwoo:creatiedatum | publication.@self.created |
| diwoo:publisher @resource | publication.@self.organisation |
| diwoo:publisher #text | file.owner or publication.@self.owner |
| diwoo:format @resource | europa.eu file-type URI from file.extension |
| diwoo:format #text | file.extension (lowercase) |
| diwoo:informatiecategorie #text | publication.tooiCategorieNaam |
| diwoo:informatiecategorie @resource | publication.tooiCategorieUri |
| diwoo:soortHandeling | "ontvangst" (receipt) |
| diwoo:atTime | file.published or publication.publicatiedatum (the removed object-level @self.published is always empty for magic-mapped publications) |

## API Endpoints

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/api/{catalogSlug}/sitemaps/{categoryCode}` | Sitemap index for a catalog + WOO category |
| GET | `/api/{catalogSlug}/sitemaps/{categoryCode}/publications` | Sitemap with DIWOO Document entries (paginated, ?page=N) |
| GET | `/api/robots.txt` | Robots.txt with sitemap URLs for all WOO-enabled catalogs |

## Scenarios

### Scenario: Generate sitemap index
- GIVEN a catalog with slug "woo-publicaties" and hasWooSitemap=true
- AND the WOO category "sitemapindex-diwoo-infocat014.xml" maps to schema "Woo-verzoeken en -besluiten"
- WHEN a GET request is made to `/api/woo-publicaties/sitemaps/sitemapindex-diwoo-infocat014.xml`
- THEN the SitemapService validates the category code and catalog
- AND verifies the schema exists in the catalog's schema list
- AND queries publications ordered by updated DESC with limit 1000
- AND generates a `<sitemapindex>` XML with `<sitemap>` entries containing:
  - loc: URL to the publications sitemap page
  - lastmod: updated timestamp of the first (most recent) publication in that batch
- AND pagination creates additional sitemap entries for each batch of 1000

### Scenario: Generate DIWOO sitemap
- GIVEN publications exist for the specified catalog and WOO category
- WHEN a GET request is made to `/api/woo-publicaties/sitemaps/sitemapindex-diwoo-infocat014.xml/publications?page=1`
- THEN publications are fetched with register/schema filters (limit 1000, page N)
- AND for each publication, files are fetched via FileService
- AND each file generates a `diwoo:Document` XML element with proper DIWOO metadata
- AND the response is wrapped in `<diwoo:Documents>` with proper XML namespaces (sitemaps.org, DIWOO, XSD schema locations)

### Scenario: Generate robots.txt
- GIVEN catalogs exist, some with hasWooSitemap=true
- WHEN a GET request is made to `/api/robots.txt`
- THEN all catalogs are fetched from the catalog register/schema
- AND only catalogs with a slug are included (**Bug**: `hasWooSitemap` is NOT checked by `RobotsController` -- all catalogs with a slug get sitemap entries. The `SitemapService.isValidSitemapRequest()` checks `hasWooSitemap` for individual sitemap requests, but the robots.txt generation does not.)
- AND for each qualifying catalog, 17 sitemap URLs are generated (one per WOO category)
- AND the response is plain text with "Sitemap: {url}" lines

### Scenario: Invalid category code
- GIVEN a request with an invalid category code "invalid.xml"
- WHEN the sitemap endpoint is called
- THEN a 400 error XMLResponse is returned with "Invalid category code"

### Scenario: Schema not in catalog
- GIVEN a valid category code maps to schema ID 5
- BUT the catalog does not include schema 5 in its schemas array
- WHEN the sitemap endpoint is called
- THEN a 400 error XMLResponse is returned with "Schema not configured in catalog"

## Cross-References

- **Woo category mapping** (in progress, `openspec/changes/woo-category-mapping-intake/`): the
  `diwoo:informatiecategorie` axis (WOO-TOOI-001) gains a type-level default fallback sourced from the
  `woo-category-mapping` capability, consumed by any publishing app (including a future decidesk
  `DiWooMetadataService`) via a direct OpenRegister object query — see that change's proposal and design for
  the full cross-app mapping contract.
- **Auto-publishing**: When `auto_publish_attachments` is enabled (see [auto-publishing spec](../auto-publishing/spec.md)), files get share links created automatically. These share links are used as `downloadUrl` values in DIWOO sitemap documents. Without auto-publishing or manual share link creation, the DIWOO sitemap `loc` fields may be empty.
- **File Management**: The [file management service](../file-management/spec.md) provides share link creation used by both auto-publishing and WOO sitemap generation.
- **Download Service**: The [download service](../download-service/spec.md) generates PDF/ZIP exports of publications, which is complementary to the WOO sitemap's XML-based discovery mechanism.

## Dependencies

- **SitemapService** - buildSitemapIndex(), buildSitemap(), mapDiwooDocument(), isValidSitemapRequest()
- **SettingsService** - getSettings() for register/schema lookups
- **OpenRegister ObjectService** - searchObjectsPaginated for publication queries
- **OpenRegister FileService** - getFiles(), formatFiles() for file metadata
- **Nextcloud IURLGenerator** - Base URL generation for sitemap URLs
- **XMLResponse** - Custom response class for XML output
- **TextResponse** - Custom response class for robots.txt output

### Requirement: filinq writes the document type to its field (REQ-DWP-006)

The cross-app contract with filinq SHALL be: on handoff (filinq REQ-DDWPP-005), filinq writes the DiWoo documentsoort to the publication property `documentsoort`, as a resource URI from `GET /api/woo/documentsoorten`, or as that list's code or exact label, which OpenCatalogi normalises to the URI (REQ-DWP-002). filinq SHALL NOT write a document type into `summary`. OpenCatalogi SHALL refuse a value outside the list; filinq SHALL surface that refusal to the operator as REQ-DDWPP-005 already requires for an OpenRegister failure. When filinq is not installed nothing here changes. When OpenCatalogi is not installed, filinq's handoff stays disabled with its explanation (REQ-DDWPP-005).

#### Scenario: A filinq handoff lands in the field
<!-- @e2e exclude Cross-app save contract; proven on this side by DiwooCompletenessListenerTest::testTheFilinqHandoffPayloadIsAccepted, which saves the exact payload filinq's OpenCatalogiPublicationMap::toPublication() produces after its paired change. -->

- **GIVEN** filinq's handoff payload with `title`, `publicationDate` and `documentsoort` `besluit` and no `summary`
- **WHEN** it is saved as a publication
- **THEN** the publication's `documentsoort` holds the besluit URI and its `summary` is empty

### Requirement: The overview reads every registered source and shows the ones it could not read (REQ-WOO-001)

`GET /api/obligations` SHALL, for an admin, read every enabled `obligationSource` and return the assembled overview with totals for published, late and outstanding obligations. A source that fails or has no reader SHALL appear in `unreadSources` with its reason and SHALL NOT be counted as zero obligations. The endpoint SHALL refuse a caller who is not an admin.

#### Scenario: One source answers and one fails
<!-- @e2e exclude HTTP contract of GET /api/obligations (aggregation and 403); the page is REQ-WOO-003 -->

- **GIVEN** two enabled sources, one answering with three obligations and one that throws
- **WHEN** an admin requests `GET /api/obligations`
- **THEN** the response lists the three obligations
- **AND** `unreadSources` names the failing source with its reason

#### Scenario: A non-admin asks
<!-- @e2e exclude HTTP contract of GET /api/obligations (aggregation and 403); the page is REQ-WOO-003 -->

- **GIVEN** a signed-in user who is not an admin
- **WHEN** the user requests `GET /api/obligations`
- **THEN** the response is 403

### Requirement: Harvested items count as a source (REQ-WOO-002)

The harvest intake SHALL be registered as the source `harvest`, and its obligations SHALL be listed beside those of the other sources. They SHALL be read from OpenRegister: every sync record, not tombstoned, of a source with `application: opencatalogi` whose publication is not public SHALL be an obligation, due `config.publishWithinDays` days after the record was first imported, or with an unknown due date when the source sets none. OpenCatalogi SHALL NOT keep a harvest store of its own for this.

#### Scenario: A harvested obligation appears

- **GIVEN** an OpenCatalogi harvest source with `publishWithinDays` 14 and one sync record first imported 20 days ago whose draft publication is not public
- **WHEN** an admin opens the overview
- **THEN** the item is listed with source `harvest` and state late
- @e2e exclude covered by tests/Unit/Listener/HarvestObligationsListenerTest.php::testAnUnpublishedRecordPastItsTermIsLate and ::testOnlyTheHarvestSourceIsAnsweredAndAFailedReadIsRaised (phpunit)

### Requirement: An admin can open the overview as a page (REQ-WOO-003)

The admin navigation SHALL offer an Obligations page that shows the totals, each obligation with its state, source and a link to its record, and the unread sources above the table. A late obligation SHALL be marked with the word Late as well as a colour.

#### Scenario: An admin reads the page

- **GIVEN** an overview with two published, one late and one unread source
- **WHEN** an admin opens the Obligations page
- **THEN** the page shows the totals 2 published and 1 late
- **AND** the unread source is listed with its reason above the table
- @e2e exclude covered by tests/Unit/Service/Publication/ObligationOverviewScenariosTest.php::testAnAdminReadsTheTotalsAndTheUnreadSourceAboveTheTable (phpunit)

### Requirement: OpenCatalogi declares the Woo annual report template (REQ-WAR-001)

OpenCatalogi SHALL ship a seed object `woo-jaarverslag` for OpenRegister's `report-templates` schema in `lib/Settings/register.d/woo-annual-report.json`, imported only when that schema exists. It SHALL declare these sections, each naming its data source (register, schema, filters) and aggregation in the template format `rapportage-bi-export` defines:

1. Publications per information category: the publication schemas each category's `WooCategoryRegistry::schemasFor()` lists, counted for public publications with `publicationDate` in the year, grouped by `wooCategory`, one row per category `WooCategoryRegistry::all()` returns (today the 18 waardelijst members, the 17 categories of art. 3.3 and the art. 3.1 member, plus any local category), zero rows included.
2. Publications per month in the year.
3. Timeliness: days from `creationDate` to `publicationDate`, median and the share within 14 days; publications without `creationDate` counted on a separate line.
4. Withdrawals: `depublication` records in the year, counted per reason.
5. Each of 1 to 4 for the previous year beside it.
6. Woo requests: a line linking dossiq's Woo request report when dossiq is installed, else the sentence that requests are handled in dossiq, which is not installed.

The template SHALL be generated per year and catalogue, with formats `pdf`, `ods` and `csv`. A test SHALL compare the categories in the template with `WooCategoryRegistry::all()` so a registry change cannot leave the report behind.

#### Scenario: Every category is in the report, zero included
<!-- @e2e exclude Template contract; proven by WooAnnualReportTemplateTest::testEveryRegistryCategoryHasARowIncludingZero, which fails on today's code because no template exists. -->

- **GIVEN** the registry's 18 members and publications in only three of them in 2026
- **WHEN** the template's category section is evaluated for 2026
- **THEN** it has 18 rows, 15 of them 0

#### Scenario: Timeliness never uses the save moment
<!-- @e2e exclude Template contract; proven by WooAnnualReportTemplateTest::testAPublicationWithoutCreationDateIsCountedApart. -->

- **GIVEN** a publication without `creationDate`
- **WHEN** the timeliness section is evaluated
- **THEN** it is counted on the "no creation date" line and not timed from `@self.created`

### Requirement: An officer generates the annual report from the publications report (REQ-WAR-002)

The publications report page (`PublicationsReport` in `src/manifest.json`) SHALL offer Generate annual report with a year and a catalogue, calling OpenRegister's `POST /api/reports/generate` with the `woo-jaarverslag` template. When OpenRegister has no report generation (the `report-templates` schema or the route is absent), the action SHALL be absent and the page SHALL say the annual report needs a newer OpenRegister.

#### Scenario: An officer generates the 2026 Woo annual report

- **GIVEN** a catalogue with publications in 2025 and 2026 and OpenRegister's report generation available
- **WHEN** an officer chooses Generate annual report for 2026 and PDF
- **THEN** a PDF downloads with every category, the months, the timeliness, the withdrawals and 2025 beside each

#### Scenario: OpenRegister cannot generate reports
<!-- @e2e exclude Absent-capability path; proven by WooAnnualReportCapabilityTest::testWithoutReportGenerationTheActionIsAbsent. -->

- **GIVEN** an OpenRegister without report generation
- **WHEN** the publications report page loads
- **THEN** there is no Generate annual report action and the page says why

### Requirement: A publication may carry its statutory Woo deadline (REQ-WDF-001)

The `publication` schema SHALL define an optional `wooDeadline` property of type string with format
`date-time`, with a title and a description. A publication without a `wooDeadline` SHALL stay valid.
The property is data for the annual Woo report, which counts a publication as on time, late, not yet
due or overdue against it.

#### Scenario: A publication records its Woo deadline
<!-- @e2e exclude Schema configuration; proven by PublicationWooDeadlineFieldTest. -->

- **GIVEN** the opencatalogi publication schema
- **WHEN** a publication is created or edited
- **THEN** it accepts an optional date-time `wooDeadline`, with a title and a description
- **AND** a publication without one stays valid

#### Scenario: The schema version moves
<!-- @e2e exclude Register configuration; proven by PublicationWooDeadlineFieldTest. -->

- **GIVEN** the publication register configuration
- **WHEN** the property is added
- **THEN** the register and the publication schema versions are higher than on main
