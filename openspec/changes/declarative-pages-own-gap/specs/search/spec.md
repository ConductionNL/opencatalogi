## ADDED Requirements

### Requirement: The search page is manifest config over the federation endpoint

The `/search` page SHALL be a manifest `type: "search"` page whose one source is `/api/federation/publications`, with no hand-written view behind it. It SHALL keep every function the old view offered.

#### Scenario: opening the search page
- **GIVEN** a user opens `/search`
- **WHEN** the page loads
- **THEN** it SHALL request `/api/federation/publications` and show the first 20 publications

#### Scenario: paging and the source line
- **GIVEN** the federation reports more than 20 publications
- **WHEN** the user picks the next page
- **THEN** the page SHALL request that page with `_page`
- **AND** a federated result SHALL show the directory it came from

#### Scenario: opening a result
- **GIVEN** a search result
- **WHEN** the user clicks a local result with a catalog slug
- **THEN** the page SHALL open PublicationDetail for that catalog and publication
- **WHEN** the user clicks a federated result
- **THEN** the page SHALL open FederatedPublication with its id, and the catalog slug when the result has one
