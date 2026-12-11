# publications

## ADDED Requirements

### Requirement: The publications table filters on publication status (PHF-001)

The catalogue endpoint `/api/{catalogSlug}` SHALL take a `_status` parameter naming one or more of `concept`,
`scheduled`, `published`, `depublished` and `invalid` (never goes live, PHF-005), in any case, as one value, a list
or a comma-separated string, and SHALL return only the objects in one of those statuses, with totals and pages to
match. With P the publication date and D the depublication date, an object SHALL be Depublished when D is set and on or
before now, whatever P is; otherwise Concept when P is not set, Scheduled when P is after now and the window does not
close before it opens (PHF-005), and Published when P is on or before now. A date-only value SHALL count from the start
of its day in UTC. Each schema SHALL be read under its own date names, each resolved on its own: the publication date
`publicationDate`, else `publicatiedatum`, and the depublication date `depublicationDate`, else
`depublicatiedatum`, or none, in which case nothing of the schema is depublished. A schema without a publication date
has no status and SHALL be left out of a status filter. Unknown values SHALL be ignored. The status filter SHALL apply
on top of the caller's read rights and other filters, never widening them: of the caller's bound and the status's on
the same date the narrower SHALL hold. The publications table's Status column SHALL offer the statuses as a header
filter, labelled in the user's language, that sends `_status`.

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

#### Scenario: A status on top of the caller's own date filter

- **GIVEN** a request for publications with a publication date up to 2020-01-01
- **WHEN** it also asks for the status Published
- **THEN** only publications published up to 2020-01-01 SHALL be listed, not every published one

> @e2e exclude Asserted by PublicationStatusFilterTest (the status comes on top of the caller's own filters).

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

### Requirement: The status filter finds publications that never go live (PHF-005)

The status filter SHALL offer "Never goes live", sent as `_status=invalid`, for an object whose publication date P is
after now and whose depublication date D is set, after now and on or before P: a window that closes before it opens.
Such an object SHALL NOT count as Scheduled. Because OpenRegister cannot compare two fields, the backend SHALL read
these objects off those whose P and D both lie after now.

#### Scenario: A window that closes before it opens

- **GIVEN** the WOO catalogue with a publication whose publication date is 2031-01-01 and whose depublication date is 2029-06-01
- **WHEN** an editor filters the Status column on Never goes live
- **THEN** the table SHALL list that publication only
- **AND** filtering on Scheduled SHALL not list it

> @e2e exclude Needs dates relative to the run; asserted by PublicationStatusFilterTest and checked against the seeded WOO catalogue (1 never goes live, 2 scheduled).

### Requirement: The status filter narrows to a date range (PHF-006)

Under its options the status filter SHALL offer a from and to date, sent as `_statusDate[gte]` and `_statusDate[lte]`.
The range SHALL narrow Scheduled and Published to a publication date within it and Depublished to a depublication date
within it, a bare from date counting from the start of its day and a bare to date to its end, both days in UTC, as
the publication dates are compared. A bound that is neither a
date (`2024-01-01`) nor an ISO 8601 date and time SHALL be refused with a 400 that names it, rather than ignored. It
SHALL take part only
while Scheduled, Published or Depublished is chosen; otherwise its dates SHALL be disabled and say which statuses
take a date. Concept and Never goes live SHALL NOT be narrowed by it. The active-filter chip SHALL name the range.

#### Scenario: Published in one year

- **GIVEN** the WOO catalogue's publications
- **WHEN** an editor filters on Published from 2024-01-01 to 2024-12-31
- **THEN** the table SHALL list the publications published in 2024
- **AND** the chip SHALL read "Status: Published, 2024-01-01 to 2024-12-31"

> @e2e exclude Asserted by PublicationStatusFilterTest and the CnColumnFilterPopover and columnFilters specs; checked against the seeded WOO catalogue (3 published in 2024).

#### Scenario: A bound that is no date

- **GIVEN** a request for Published publications
- **WHEN** its `_statusDate[lte]` is `tomorrow`
- **THEN** the endpoint SHALL answer 400, naming `_statusDate[lte]`
- **AND** it SHALL NOT list the publications as if no bound were given

> @e2e exclude Asserted by PublicationStatusFilterTest, PublicationQueryServiceTest and PublicationsControllerTest.

#### Scenario: The dates wait for a dated status

- **GIVEN** the status filter open with no status chosen, or only Concept
- **WHEN** an editor looks under the options
- **THEN** the dates SHALL be disabled with a line saying to choose Scheduled, Published or Depublished

> @e2e exclude Asserted by the CnColumnFilterPopover spec.
