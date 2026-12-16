---
kind: code
depends_on: []
---

# Proposal: publications-sidebar-columns-per-schema

## Why

A catalog's publications page lists the objects of all of its schemas, but the sidebar's Columns tab offered only the
properties of the page's own schema, under that schema's name. In the WOO catalog that read as if only Woo-verzoeken
could be shown, although its Woo schemas share the same properties; in a catalog whose schemas differ, the properties
of the other schemas could not be shown at all. Naming the page schema's properties "shared" does not fix that either:
once a schema with other properties joins a Woo catalog and becomes the page schema, the Woo properties most rows
have end up in an accordion of their own at the bottom.

## What changes

- In a catalog of more than one schema, the Columns tab groups the properties by how many of the catalog's schemas
  have them: first "Shared by all schemas", then "Shared by most schemas" for those at least 70% of the schemas have,
  then an accordion per schema, under its title, with its properties fewer schemas share.
- A property fewer schemas share shows in the accordion of every schema that has it; a column is one column, so
  either checkbox turns it on.
- A catalog of one schema keeps the Columns tab as it was.
- The library builds its first accordion and the sidebar's filters from the schema the sidebar gets, so the page hands
  it its own schema with only the properties every schema shares. The filters therefore cover those properties only.
  The library's Metadata accordion stays after the first accordion.
