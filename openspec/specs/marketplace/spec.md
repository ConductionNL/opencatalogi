# marketplace Specification

## Purpose
The Marketplace (Store) entry in the navigation footer opens a store page that works on every install, also one without a store registry. OpenRegister hosts the store (ADR-080, ADR-114 Decision 4); this app declares the page and routes the store endpoints to OpenRegister's store controller. Holds MKT-001.

## Requirements

### Requirement: The Marketplace entry opens a working store page (MKT-001)

The Marketplace entry SHALL sit in the navigation footer, as ADR-114 Decision 4
places it in every app. The app MUST route `GET /api/store/items` and
`POST /api/store/items/{slug}/install` to OpenRegister's store controller,
built with this app's id, and declare both before the public
`/api/{catalogSlug}` routes, so the store path never reaches the catalog
route. On an install without a store registry the search MUST answer
`not_configured` without a network call, and the page MUST show its
no-registry state rather than an error.

@e2e tests/e2e/app-chrome.spec.ts

#### Scenario: The Marketplace entry is in the footer

- **GIVEN** a signed-in user on any page of the app
- **WHEN** they look at the navigation footer
- **THEN** it lists Documentation, Marketplace and Features & roadmap, in that order

#### Scenario: The store page works without a registry

- **GIVEN** an install with no store registry configured
- **WHEN** a user opens the Marketplace
- **THEN** the store search answers `not_configured` and the page shows that no registry is connected, not that the store register gave no answer
