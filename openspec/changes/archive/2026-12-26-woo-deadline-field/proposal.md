# Publications carry their statutory Woo deadline

## Why

The annual Woo report has to say, per publication, whether it was published on time, late, not yet
due or overdue. That needs the date the Woo set for the publication. The publication schema has
`wooCategory` and `publicationDate` but no deadline, so the `woo-jaarverslag` template cannot
classify timeliness (opencatalogi#3934).

## What changes

- The `publication` schema gets an optional `wooDeadline` date-time property.
- The register version moves from 0.7.5 to 0.7.6 and the schema version from 0.0.10 to 0.0.11.
- Title and description are translated in English and Dutch.

## Out of scope

The `classify` and `rows` sections of the template. They wait for the report engine
(openregister#17163) and stay in opencatalogi#3934.
