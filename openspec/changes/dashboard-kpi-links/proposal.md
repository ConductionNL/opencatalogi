---
kind: code
depends_on: [publications-table-header-filters, library-patches-for-the-release]
---

# Proposal: dashboard-kpi-links

## Why

The dashboard's KPI tiles count the publications of the `publications` catalog, but a click opened the first catalog
the store held, which can be another one: on the WOO install the tiles count the WOO catalog (slug `publications`) and
opened "Publications" (slug `publications0`). A tile also opened the list unfiltered, so Concept 3 led to every
publication.

The Status header filter writes `_status` (and `_statusDate[gte]` / `[lte]`) to the address, but nextcloud-vue reads a
list's filters back from the address skipping every key that starts with `_`, which it takes for list settings such as
`_page`. So a reload or a shared link of a status-filtered list came back unfiltered, and a link could not set the
filter either.

## What changes

- A tile opens the `publications` catalog, the one its count covers. Concept, Scheduled, Published and Depublished put
  their status in the address as `_status`; the total tile opens the list unfiltered.
- For the WOO release a catalog with slug `publications` always exists, so the tiles name it outright and no longer
  fall back to the Catalogs list.
- A publication in a status list opens in the object dialog, as in the publications table, instead of on a detail page
  of the catalog it was guessed to be in (the first catalog in the store when it named none).
- A third library patch, `utils/routeFilters.js`, reads `_status` and `_statusDate[gte]` / `[lte]` back from the
  address on top of what the library reads, so the list opens with the Status filter set and shows its chip.
