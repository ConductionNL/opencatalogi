---
status: done
---

# Prometheus Metrics and Health

## Purpose
OpenCatalogi hands its own metrics and one health check to OpenRegister's AppHost observability engine. The engine serves `GET /api/metrics` (Prometheus text format) and `GET /api/health` (JSON); this spec describes what OpenCatalogi contributes to them, so alerts and dashboards follow what is really served.

@e2e exclude machine endpoints with no browser-observable surface. The endpoints themselves (format, admin-only access, status codes, the `info` and `up` metrics, the database and filesystem checks) are OpenRegister's and are tested there; what OpenCatalogi adds is covered by the PHPUnit tests named under each scenario.

## Context
The engine and its manifest block are described in `openspec/specs/adopt-apphost/spec.md`. OpenCatalogi contributes two classes under `lib/Observability/`:

- `OpenCatalogiMetricsProvider` adds the domain metrics to the engine's response.
- `SearchBackendHealthProvider` adds the `search_backend` check to the engine's health response.

`ObservabilityRegistrar` registers both with the engine. There is no `MetricsController` or `HealthController` in this app, and OpenCatalogi runs no SQL of its own: the provider reads objects through OpenRegister.

## Requirements

### Requirement: The metrics provider MUST hand publication, catalog, listing and directory totals to the engine
`OpenCatalogiMetricsProvider` SHALL add these metrics, all with the `opencatalogi_` prefix: `publications_total` (gauge, labels `status` and `catalog`), `catalogs_total` (gauge), `listings_total` (gauge, label `status`) and `directory_entries_total` (gauge).

#### Scenario: Publication counts by status and catalog
- GIVEN publications spread over several catalogs with various statuses
- WHEN the engine collects the provider's metrics
- THEN `opencatalogi_publications_total` has one point per unique status and catalog combination
- AND the points add up to the number of publications
- @e2e exclude covered by tests/Unit/Observability/OpenCatalogiMetricsSpecScenariosTest.php::testPublicationCountsByStatusAndCatalog (phpunit)

#### Scenario: No publications gives no points
- GIVEN no publications exist
- WHEN the engine collects the provider's metrics
- THEN `opencatalogi_publications_total` has no points
- @e2e exclude covered by tests/Unit/Observability/OpenCatalogiMetricsSpecScenariosTest.php::testNoPublicationsGivesNoPoints (phpunit)

#### Scenario: Catalog count ignores other schemas
- GIVEN catalog objects and objects of other schemas exist
- WHEN the engine collects the provider's metrics
- THEN `opencatalogi_catalogs_total` counts only the catalogs
- @e2e exclude covered by tests/Unit/Observability/OpenCatalogiMetricsSpecScenariosTest.php::testCatalogCountIgnoresOtherSchemas (phpunit)

#### Scenario: Listing counts by status
- GIVEN listings with the statuses published, draft and archived
- WHEN the engine collects the provider's metrics
- THEN `opencatalogi_listings_total` has one point per status with that status's count
- @e2e exclude covered by tests/Unit/Observability/OpenCatalogiMetricsSpecScenariosTest.php::testListingCountsByStatus (phpunit)

#### Scenario: No listings shows zero without a label
- GIVEN no listings exist
- WHEN the engine collects the provider's metrics
- THEN `opencatalogi_listings_total` shows 0 without a status label
- @e2e exclude covered by tests/Unit/Observability/OpenCatalogiMetricsSpecScenariosTest.php::testNoListingsShowsZeroWithoutLabel (phpunit)

#### Scenario: The empty dataset keeps its zero lines
- GIVEN OpenRegister holds no OpenCatalogi objects
- WHEN the engine collects the provider's metrics
- THEN the catalog, listing, directory entry, view and download totals are present with value 0
- @e2e exclude covered by tests/Unit/Observability/OpenCatalogiMetricsProviderTest.php::testEmptyDatasetEmitsZeroFallbacks (phpunit)

#### Scenario: Listing metric handles null status
- GIVEN a listing stored without a status field in its JSON object
- WHEN the engine collects the provider's metrics
- THEN the listing MUST be counted under status "unknown"
- AND no error MUST occur
- @e2e exclude covered by tests/Unit/Observability/OpenCatalogiMetricsSpecScenariosTest.php::testAListingWithoutAStatusIsCountedAsUnknown (phpunit)

### Requirement: The metrics provider MUST report federation reachability
The provider SHALL add `federation_reachable_total` and `federation_unreachable_total` gauges, counting listings by the outcome of their last directory sync.

#### Scenario: Federation reachability
- GIVEN 15 listings, 12 whose last sync answered successfully and 3 whose last sync failed
- WHEN the engine collects the provider's metrics
- THEN `opencatalogi_federation_reachable_total` is 12 and `opencatalogi_federation_unreachable_total` is 3
- @e2e exclude covered by tests/Unit/Observability/OpenCatalogiMetricsSpecScenariosTest.php::testFederationReachability (phpunit)

#### Scenario: Listings never synced count in neither gauge
- GIVEN a listing that has no sync status
- WHEN the engine collects the provider's metrics
- THEN it is counted as neither reachable nor unreachable
- @e2e exclude covered by tests/Unit/Observability/OpenCatalogiMetricsProviderTest.php::testFederationSplitsListingsByTheirLastSync (phpunit)

#### Scenario: No federation configured
- GIVEN no directory entries and no listings
- WHEN the engine collects the provider's metrics
- THEN `opencatalogi_directory_entries_total` is 0 and both reachability gauges are 0
- @e2e exclude covered by tests/Unit/Observability/OpenCatalogiMetricsSpecScenariosTest.php::testDirectoryEntryCountAndNoFederation (phpunit)

### Requirement: The metrics provider MUST report usage per catalog
The provider SHALL add `publication_views_total` and `file_downloads_total` counters with a `catalog` label, built from the counted views and downloads in OpenRegister.

#### Scenario: Usage totals are aggregated by catalog
- GIVEN counted views and downloads in two catalogs
- WHEN the engine collects the provider's metrics
- THEN each counter has one point per catalog with its total
- @e2e exclude covered by tests/Unit/Observability/OpenCatalogiMetricsProviderTest.php::testAggregatesPublicationsAndUsageFromOr (phpunit)

#### Scenario: Without OpenRegister's register mapper nothing is searched
- GIVEN OpenRegister's register mapper is not available
- WHEN the engine collects the provider's metrics
- THEN OpenRegister is not searched for usage objects
- AND the view and download counters show their zero line
- @e2e exclude covered by tests/Unit/Observability/OpenCatalogiMetricsProviderTest.php::testWithoutTheRegisterMapperNothingIsSearched (phpunit)

### Requirement: Metric names MUST follow Prometheus naming
Every metric the provider adds SHALL start with `opencatalogi_`, use snake_case and declare its type; counters SHALL end in `_total`.

#### Scenario: Names and counter suffixes
- GIVEN the metrics the provider adds
- WHEN their names and types are read
- THEN every name starts with `opencatalogi_` and is snake_case
- AND every counter name ends in `_total`
- @e2e exclude covered by tests/Unit/Observability/OpenCatalogiMetricsSpecScenariosTest.php::testNamesAndCounterSuffixes (phpunit)

#### Scenario: Metric types match the contract
- GIVEN the families the provider returns
- WHEN their types are read
- THEN totals of things that go up and down are gauges and view and download totals are counters
- @e2e exclude covered by tests/Unit/Observability/OpenCatalogiMetricsProviderTest.php::testMetricTypesMatchContract (phpunit)

### Requirement: The health response MUST include the search backend
`SearchBackendHealthProvider` SHALL add a `search_backend` check to the engine's health response. The check has severity `degraded`, so a failing backend never turns the response into an error. The backend is read from the `search_backend` app setting: `elasticsearch`, or `database` for anything else.

#### Scenario: The database backend passes without a ping
- GIVEN the search backend is the default database
- WHEN the check runs
- THEN it passes and nothing is contacted
- @e2e exclude covered by tests/Unit/Observability/SearchBackendHealthProviderTest.php::testTheDefaultDatabaseBackendPassesWithoutAPing (phpunit)

#### Scenario: An unknown backend counts as the database
- GIVEN the `search_backend` setting holds a value other than `elasticsearch`
- WHEN the check runs
- THEN the backend is treated as the database and the check passes
- @e2e exclude covered by tests/Unit/Observability/SearchBackendHealthProviderTest.php::testAnUnknownBackendCountsAsTheDatabase (phpunit)

#### Scenario: A reachable Elasticsearch passes
- GIVEN the backend is `elasticsearch` and its address answers with a success status
- WHEN the check runs
- THEN it passes
- @e2e exclude covered by tests/Unit/Observability/SearchBackendHealthProviderTest.php::testAReachableElasticsearchPasses (phpunit)

#### Scenario: A failing Elasticsearch degrades
- GIVEN the backend is `elasticsearch` and its address does not answer or answers with an error
- WHEN the check runs
- THEN it fails with a message naming the problem, at severity `degraded`
- @e2e exclude covered by tests/Unit/Observability/SearchBackendHealthProviderTest.php::testAFailingElasticsearchDegrades (phpunit)

#### Scenario: Elasticsearch without an address fails
- GIVEN the backend is `elasticsearch` and no address is configured
- WHEN the check runs
- THEN it fails with the message "elasticsearch: no address configured"
- @e2e exclude covered by tests/Unit/Observability/SearchBackendHealthProviderTest.php::testElasticsearchWithoutAnAddressFails (phpunit)

## Relied on from OpenRegister
These behaviours are served by the AppHost engine and tested in OpenRegister: the Prometheus content type and `# HELP` / `# TYPE` lines, admin-only access to `/api/metrics`, the `opencatalogi_info` and `opencatalogi_up` metrics with their version labels, label escaping, the `database` and `filesystem` checks, and the health status codes. `openspec/specs/adopt-apphost/spec.md` states how OpenCatalogi wires them.

## Standards & References
- Prometheus text exposition format: https://prometheus.io/docs/instrumenting/exposition_formats/
- Prometheus naming best practices: https://prometheus.io/docs/practices/naming/
