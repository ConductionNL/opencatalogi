# app-packaging Specification

**Status**: done
**Scope**: opencatalogi
**OpenSpec changes**:

- [product-metadata-and-readme-honesty](../../changes/archive/2026-07-07-product-metadata-and-readme-honesty/) _(archived 2026-07-07)_

## Purpose

Keep the app's packaging metadata and user-facing documentation
consistent with what the code actually ships. The four packaging
declarations (`appinfo/info.xml`, `LICENSE`, `composer.json`,
`publiccode.yml`) must agree on the licence and on the supported
Nextcloud range, and the READMEs must describe the search backend,
document-content search state, and aggregated-publications endpoint
that are actually implemented — no over-promising, no dead endpoint
paths. This capability exists so store submissions, integrators, and
downstream users see the same app.

## Requirements

### Requirement: info.xml declares the actual EUPL-1.2 licence (PKG-001)

`appinfo/info.xml` `<licence>` MUST reflect the app's actual licence, which is
**EUPL-1.2** as declared in `LICENSE` (EUROPEAN UNION PUBLIC LICENCE v. 1.2),
`composer.json` (`"license": "EUPL-1.2"`), and `publiccode.yml`
(`license: EUPL-1.2`). It MUST NOT declare `agpl`. The four declarations
(`info.xml`, `LICENSE`, `composer.json`, `publiccode.yml`) MUST be mutually
consistent.

#### Scenario: licence is consistent across all metadata files

- **GIVEN** the repository at HEAD
- **WHEN** the licence declaration in `appinfo/info.xml` is compared with
  `LICENSE`, `composer.json`, and `publiccode.yml`
- **THEN** `info.xml` MUST declare EUPL-1.2 (not `agpl`)
- **AND** all four MUST agree on EUPL-1.2

### Requirement: info.xml Nextcloud baseline is NC >= 32 (PKG-002)

`appinfo/info.xml` `<nextcloud min-version>` MUST be `32`, the lowest Nextcloud
that OpenRegister (a required dependency) installs on: OpenRegister implements
`OCP\ContextChat\IContentProvider`, which core does not have before Nextcloud 32.
Declaring 31 advertised a range the app cannot deliver. The `max-version` MUST
remain the currently supported ceiling.

#### Scenario: minimum Nextcloud version is 32

- **GIVEN** `appinfo/info.xml`
- **WHEN** the `<nextcloud>` dependency is read
- **THEN** `min-version` MUST be `32`
- **AND** `max-version` MUST remain at the supported ceiling
- @e2e exclude covered by tests/Unit/AppInfo/InfoXmlNextcloudBaselineTest.php::testTheNextcloudBaselineIsThirtyTwoWithTheSupportedCeiling (phpunit)

### Requirement: README describes the real search backend and does not over-promise search (PKG-003)

User-facing documentation MUST NOT claim capabilities the code does not provide.
Specifically: the README MUST NOT claim an **ElasticSearch** backend (none exists
in `lib/`; the actual optional high-performance backend is OpenRegister **SOLR**),
and it MUST NOT present **document-content full-text search** as a shipped
feature — that capability is the in-progress `add-public-fulltext-search` change
and MUST be described as planned, pointing at it.

#### Scenario: no ElasticSearch claim

- **GIVEN** the README
- **WHEN** its Features and Tech-Stack sections are read
- **THEN** they MUST NOT claim an ElasticSearch backend
- **AND** the optional high-performance search backend MUST be described as
  OpenRegister SOLR

#### Scenario: document-content search is marked planned

- **GIVEN** the README's search description
- **WHEN** it references searching across attached document content
- **THEN** it MUST mark that capability as planned (the
  `add-public-fulltext-search` change), not as currently shipped

### Requirement: aggregated-publications documentation matches the routed endpoint (PKG-004)

`README_AGGREGATED_PUBLICATIONS.md` MUST document the endpoint that is actually
registered in `appinfo/routes.php`. The reachable endpoint is
`GET /api/federation/publications` (`FederationController` →
`PublicationService::getAggregatedPublications`), specified by the `federation`
capability (FED-001). The document MUST NOT present the unrouted path
`GET /api/publications/aggregated`, and MUST name `PublicationService::getAggregatedPublications`
(not `DirectoryService::getPublications`) as the entry point.

#### Scenario: documented path is reachable

- **GIVEN** `README_AGGREGATED_PUBLICATIONS.md`
- **WHEN** its documented endpoint path is checked against `appinfo/routes.php`
- **THEN** the documented path MUST be `GET /api/federation/publications`
- **AND** the unrouted `/api/publications/aggregated` MUST NOT appear as the
  endpoint
- **AND** the document MUST cross-reference the `federation` capability (FED-001)

### Requirement: The app runs on the organisation's own Nextcloud with no vendor cloud (PKG-005)

OpenCatalogi MUST install and run on a Nextcloud the organisation hosts
itself, with OpenRegister as its only app dependency. Storing, publishing and
serving publications MUST NOT need a service hosted by Conduction or another
vendor. The default directory address MUST only be an optional federation
peer: catalogues and publications MUST keep working when it is unreachable or
removed.

> @e2e exclude Packaging and hosting property: verified by installing the app on a self-hosted instance (CI install job), not by a browser journey.

#### Scenario: a self-hosted install publishes without outside services

- **GIVEN** a self-hosted Nextcloud with OpenRegister and OpenCatalogi installed
- **AND** no network route to the default directory address
- **WHEN** an editor creates a catalogue and publishes a publication in it
- **THEN** the publication MUST be served by the public API of that instance

### Requirement: Staff sign in through Nextcloud's own login (PKG-006)

OpenCatalogi MUST NOT have a login of its own. Every staff request MUST take
the user from the Nextcloud session, so any sign-in backend the Nextcloud
installation uses (its own accounts, LDAP, OpenID Connect through user_oidc,
SAML through user_saml) signs staff in to OpenCatalogi as well.

> @e2e exclude Platform property: single sign-on is configured in Nextcloud, not in the app; the app only reads the Nextcloud session.

#### Scenario: a user signed in through single sign-on reaches the app

- **GIVEN** a Nextcloud that signs users in through an OpenID Connect provider
- **WHEN** a staff member signs in there and opens /apps/opencatalogi
- **THEN** the app MUST open for that user without asking for credentials again
