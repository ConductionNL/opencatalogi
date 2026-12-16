---
kind: code
depends_on: []
---

# Proposal: publications-table-without-detail-pages

## Why

A row click on a catalog's publications page opened the row on a detail page: `PublicationDetail` for the
publication schema, `CatalogObjectDetail` for any other schema. Those pages are not ready for this release, and a
row of a Woo schema landed on a page that could not find it. The table also had no way to select a row other than its
checkbox.

## What changes

- A row click selects the row and navigates nowhere, also on a ctrl, cmd, shift or middle click.
- The Edit row action opens the row in the app's object dialog, for a row of any schema with numeric register and
  schema ids; a row without them opens in CnIndexPage's form. There is no View row action: it opened the same dialog.
- No row opens on `PublicationDetail` or `CatalogObjectDetail`. Both pages stay in the manifest and still open by
  their URL, so a later release can link to them again.
- Rows are no longer links, so their checkbox and actions cells no longer paint over the sticky table header.
