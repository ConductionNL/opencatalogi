## MODIFIED Requirements

### Requirement: Retention report export (RET-009)
The retention report MUST be the report template `retention` on OpenRegister's report engine. Its figures, exports and schedules MUST come from the engine, and the rights of the user who renders it MUST decide which publications are listed.

#### Scenario: The template lists the publications of one catalog
- **GIVEN** publications in two catalogs
- **WHEN** the template `retention` renders with the parameter `catalog` set to one of them
- **THEN** only the publications of that catalog are listed
- **AND** each row has the id, title, publication date, retention category, term in months, expiry date and status

#### Scenario: The template renders in every engine format
- **GIVEN** the template `retention`
- **WHEN** it is rendered as csv, xlsx, ods, html or pdf
- **THEN** each format has the same rows and columns
