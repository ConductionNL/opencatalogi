# The Woo annual report shows timeliness per document

## Why

OpenRegister computes Woo publication timeliness in its own code (`GET /api/reports/woo-compliance`, `TransparencyComplianceReport`). Since the report engine can label objects with rules (`classify`) and list them (`rows`, openregister#17163), opencatalogi's own `woo-jaarverslag` template can show the same figures, and OpenRegister can drop its Woo-specific report code.

## What changes

- The `woo-jaarverslag` template gets a `classify` section: per Woo information category, how many publications with a Woo deadline in the year were published on time, late, without a deadline, not yet, or after the deadline passed, with the percentage on time and the previous year beside it.
- It gets a `rows` section: the documents with title, category, deadline, publication date and timeliness label.
- Both sections name the publication schema themselves, so they also count publications that are not public yet, and scope the year on `wooDeadline`.
- The template can also be generated as xlsx.

## Open points

- OpenRegister's report-templates schema (1.1.1) does not admit `classify` and `rows` sections yet; that is a separate openregister story.
- OpenRegister's report places a document in the year of its deadline, else of its publication date, else of its creation date. The engine scopes a section on one date field. Exact parity for publications without a deadline needs the engine to take a list of date fields (first filled wins). Until then the timeliness sections cover the publications with a deadline in the year.
- OpenRegister compares the publication day with the deadline day; the engine compares two dates as moments. The parity test decides whether the deadline needs an end-of-day time or the engine a day comparison.

Story: ConductionNL/opencatalogi#3934.
