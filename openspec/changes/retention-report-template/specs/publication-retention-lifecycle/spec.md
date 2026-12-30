## MODIFIED Requirements

### Requirement: Retention report export (RET-009)
The retention report MUST be the report template `retention` on OpenRegister's report engine. Its figures, exports and schedules MUST come from the engine. Only administrators MAY render it, as the old admin-only export (an internal accountability surface, never public); within that, the rights of the user who renders it MUST decide which publications are listed. It MUST list up to 10,000 publications, as the old export read, and a longer list MUST end with a row naming the cut.

#### Scenario: The template lists the publications of one catalog
- **GIVEN** publications in two catalogs
- **WHEN** the template `retention` renders with the parameter `catalog` set to one of them
- **THEN** only the publications of that catalog are listed
- **AND** each row has the id, title, publication date, retention category, term in months, expiry date and status
- **AND** the action taken, by whom, when and the note of the publication's last retention decision, with `pending` as the action when it has none

#### Scenario: The template renders in every engine format
- **GIVEN** the template `retention`
- **WHEN** it is rendered as csv, xlsx, ods, html or pdf
- **THEN** each format has the same rows and columns

#### Scenario: The template gives the same figures as the old report
- **GIVEN** publications with a decision log of several entries, an empty one, none, and missing fields
- **WHEN** the template's columns are read for them
- **THEN** every column equals the row the old `RetentionReport` produced, apart from the differences the proposal names

#### Scenario: The screen downloads the report from the engine
- **GIVEN** the Retention review page
- **WHEN** a user downloads the report
- **THEN** the page asks OpenRegister's report engine for the template `retention` as csv
- **AND** opencatalogi has no route `/api/retention/report` and no report code of its own

#### Scenario: Only administrators render the report
- **GIVEN** a signed-in user who is not in the `admin` group but may read publications
- **WHEN** the user asks the report engine for the template `retention`
- **THEN** the engine refuses the render
- **AND** a user in the `admin` group gets the report
