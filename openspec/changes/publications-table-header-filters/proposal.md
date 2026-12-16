---
kind: code
depends_on: [library-patches-for-the-release]
---

# Proposal: publications-table-header-filters

## Why

The publications table's header filters covered only the columns a schema property backs (Titel, Kenmerk,
Ontvangstdatum). Name, Status and Updated, the columns an editor scans first, had none: Name and Updated are object
metadata, which nextcloud-vue does not filter, and Status is worked out in the browser from the publication and
depublication date, so no stored value backs it and OpenRegister's search, which has no OR, cannot ask for it.

The sort indicator was also hard to read. An unsorted column showed a down chevron at half opacity, under WCAG's 3:1
for graphics that carry state (1.4.11), and a column sorted descending showed the same chevron, darker: the state
rested on colour alone (1.4.1).

## What changes

- The catalogue endpoint `/api/{catalogSlug}` takes `_status` (concept, scheduled, published, depublished; one, a
  list or comma-separated) and answers it after the status table. `PublicationStatusFilter` turns each status into
  its date condition per schema, under the schema's own date names (`publicationDate`/`depublicationDate` or
  `publicatiedatum`/`depublicatiedatum`), and takes the depublished objects out by id, since "not depublished" is the
  OR OpenRegister cannot express. A schema without a publication date has no status and is left out.
- The Status column filters on `_status` with the four statuses as options, labelled in the user's language.
- Name filters on the object name (`@self[name][like]`) and Updated on a date range (`@self[updated][gte]`/`[lte]`),
  through a second library patch (`utils/columnFilters.js`) that gives metadata columns a header filter and lets a
  column label its enum options.
- Sort indicators become arrows at full contrast: up-and-down for a sortable column, one arrow for the direction, and
  the sorted column's label is bold. The filter is an outline funnel, filled on a tint once set. All are 16px Material
  Design Icons in 24px targets, and the active-filter chips lose the Nextcloud button styling that leaked into them.
- The active filters show as removable chips with Clear all filters between the toolbar and the list, outside the
  table's frame, in place of the library's chips inside it. They include filters no shown column carries, such as one
  from the address, and they stay when the filters leave no rows: the library then replaces the whole table, header
  filters and all, with its empty state, so a filter could not be taken back.
- Files gets no filter: OpenRegister does not keep the file metadata it would filter on.
