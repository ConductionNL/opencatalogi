## ADDED Requirements

### Requirement: The Woo annual report shows the timeliness of every publication with a deadline (REQ-WAR-010)

The `woo-jaarverslag` template MUST label every publication whose `wooDeadline` falls in the report year with exactly one of: on time, late, not yet published, deadline passed, published without deadline, using the rules of OpenRegister's Woo report.

#### Scenario: Timeliness per document
- GIVEN publications in the publication register with `wooCategory`, `publicationDate` and `wooDeadline`
- WHEN the `woo-jaarverslag` template renders for a year
- THEN every publication of that year is counted as exactly one of: on time, late, not published, overdue, published without deadline
- AND a publicationDate on or before the deadline is on time, after it is late, no publicationDate with a deadline in the future is not published, no publicationDate with a deadline before today is overdue, and a publicationDate without deadline is published without deadline

#### Scenario: Compliance per Woo category with the previous year
- GIVEN the same publications grouped by `wooCategory`
- WHEN the template renders for 2026
- THEN each category shows its counts per label and the percentage published on time, with the 2025 figure next to it

#### Scenario: Document list
- GIVEN the same year
- WHEN the template renders as xlsx or pdf
- THEN a list of documents follows the figures with title, Woo category, deadline, publication date and timeliness label

#### Scenario: Same figures as openregister's report
- GIVEN a fixture of publications and the output of openregister's `GET /api/reports/woo-compliance` for it, with the field names mapped to opencatalogi's
- WHEN the template renders on the same fixture
- THEN every count and percentage is equal
