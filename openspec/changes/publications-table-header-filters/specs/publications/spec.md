# publications

## ADDED Requirements

### Requirement: The publications table filters on publication status (PHF-001)

The catalogue endpoint `/api/{catalogSlug}` SHALL take a `_status` parameter naming one or more of `concept`,
`scheduled`, `published` and `depublished`, in any case, as one value, a list or a comma-separated string, and SHALL
return only the objects in one of those statuses, with totals and pages to match. With P the publication date and D
the depublication date, an object SHALL be Depublished when D is set and on or before now, whatever P is; otherwise
Concept when P is not set, Scheduled when P is after now and Published when P is on or before now. Each schema SHALL be
read under its own date names, `publicationDate`/`depublicationDate` or `publicatiedatum`/`depublicatiedatum`; a
schema with neither has no status and SHALL be left out of a status filter. Unknown values SHALL be ignored. The
status filter SHALL apply on top of the caller's read rights and other filters. The publications table's Status
column SHALL offer the four statuses as a header filter, labelled in the user's language, that sends `_status`.

#### Scenario: Only published publications

- **GIVEN** a catalogue with publications in every status
- **WHEN** an editor filters the Status column on Published
- **THEN** the table SHALL list exactly the publications whose publication date has passed and that are not depublished
- **AND** the count SHALL be the number of those publications

> @e2e exclude Ageing publications into every status needs dates relative to the run; asserted by PublicationStatusFilterTest and checked against the seeded WOO catalogue (3 concept, 3 scheduled, 14 published, 3 depublished).

#### Scenario: Several statuses at once

- **GIVEN** the same catalogue
- **WHEN** an editor filters on Concept and Scheduled
- **THEN** the table SHALL list the publications in either status

> @e2e exclude Asserted by PublicationStatusFilterTest.

#### Scenario: A catalogue that mixes date names

- **GIVEN** a catalogue over the publication schema (`publicationDate`) and Woo schemas (`publicatiedatum`)
- **WHEN** an editor filters on Published
- **THEN** the published objects of both SHALL be listed

> @e2e exclude Asserted by PublicationStatusFilterTest with a schema of each kind.

### Requirement: The publications table filters on name and update time (PHF-002)

The publications table's Name column SHALL offer a text filter that finds the objects whose name contains the term,
sent as `@self[name][like]`, and its Updated column a date range sent as `@self[updated][gte]` and
`@self[updated][lte]`, the latter to the end of the chosen day. The Files column SHALL offer no filter.

#### Scenario: Filtering on part of a name

- **GIVEN** a catalogue with a publication named "Besluit op Woo-verzoek over de renovatie van zwembad De Golfslag"
- **WHEN** an editor filters the Name column on "zwembad"
- **THEN** the table SHALL list that publication

> @e2e exclude The query parameters the filter sends are asserted by Jest in src/patches/nextcloud-vue/utils/columnFilters.spec.js; the endpoint's answer to them was checked live.

### Requirement: Table headers show sort and filter state by shape (PHF-003)

A sortable column header SHALL show an up-and-down arrow while unsorted and an up or a down arrow while sorted, at a
contrast of at least 3:1, and the sorted column's label SHALL be bold. A header filter SHALL show an outline funnel,
and a filled funnel on a tinted background once it is set. The sort and filter icons SHALL be 16px Material Design
Icons, and each control a target of at least 24 by 24 pixels. A chip that removes an active filter SHALL be a 24 by 24
pixel button named after the filter it removes. No state SHALL rest on colour alone.

#### Scenario: Telling a sorted column from a sortable one

- **GIVEN** the publications table sorted on Name, ascending
- **WHEN** an editor looks at the headers
- **THEN** Name SHALL show an up arrow and a bold label, and Updated an up-and-down arrow

> @e2e exclude A visual state; checked in a browser screenshot of the WOO catalogue's table.

### Requirement: The active filters show above the list and can be removed (PHF-004)

The publications page SHALL list every filter on the list between its toolbar and the list, outside the table's frame,
as a chip naming the filter and its value: each header filter that is set, any other filter the list carries (such as
a filter on a column that is not shown), and the search term. Each chip SHALL have a button, named after the filter,
that removes that filter only; a "Clear all filters" button SHALL remove them all. The chips SHALL stay when the filters
leave the list without rows, and the page SHALL then say that no publications match the filters and offer to clear
them. Without an active filter the page SHALL show no chips and keep its plain empty text.

#### Scenario: Two filters that match nothing

- **GIVEN** the WOO catalogue's table filtered on Status Published
- **WHEN** an editor also filters Titel on a term no publication has
- **THEN** the chips "Status: Published" and "Titel: <term>" SHALL show above the empty list, which says no publications match these filters
- **AND** removing the Status chip SHALL keep the Titel chip and the empty list
- **AND** removing the Titel chip SHALL list every publication

> @e2e exclude Checked in a browser on the WOO catalogue, with axe-core reporting no WCAG 2.2 AA violation; the chips and their removal are asserted by Jest in CatalogPublicationsIndex.spec.js.

#### Scenario: A filter from the address

- **GIVEN** the publications page opened with `?titel[like]=<term>` while the Titel column is not shown
- **WHEN** the list loads
- **THEN** a "Titel: <term>" chip SHALL show and remove the filter

> @e2e exclude Checked in a browser on the WOO catalogue; asserted by Jest in CatalogPublicationsIndex.spec.js.
