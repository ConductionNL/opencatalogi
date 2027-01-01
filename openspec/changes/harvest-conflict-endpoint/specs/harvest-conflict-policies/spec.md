## ADDED Requirements

### Requirement: One endpoint lists the conflicts of every source (REQ-HCP-003)

The app SHALL serve `GET /api/harvest/conflicts`, a paginated list with one row per conflict of every OpenCatalogi source: `key`, `sourceId`, `recordId`, `feed`, `title` (the publication's title, else the dataset's), `dataset`, `reason`, `since`, `route` and `objectUuid`. The route SHALL list only conflicts OpenRegister returns for the caller, so a conflict on a publication the caller may not update is not listed. A source whose records cannot be read SHALL be named in `failed` and SHALL NOT empty the other rows.

#### Scenario: One list over every source
- **GIVEN** several sources with conflict sync records
- **WHEN** the caller reads `GET /api/harvest/conflicts`
- **THEN** one paginated list returns a row per conflict with key, publication title, publication route, dataset title, feed, reason and since
- **AND** only conflicts on publications the caller may update are listed

#### Scenario: A failing source does not empty the list
- **GIVEN** a source whose sync-record read fails
- **WHEN** the list is read
- **THEN** the other sources' rows still return and the failing source is named in the response
