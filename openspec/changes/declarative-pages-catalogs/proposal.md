# The Catalogs page is manifest config

## Why
`Catalogs` (`/catalogi`) is a routed `type: "custom"` page backed by `CatalogiIndex.vue`, a 355-line wrapper around `CnIndexPage`. Its manifest note says it stays custom for a notice shown only to non-administrators, four column renderers and custom row actions. The library now lets an index page's notice and Add button depend on the reader (nextcloud-vue#4023), and the page's row actions can be registry handlers, as the catalog detail page's Edit already is.

## What changes
- `Catalogs` becomes a `type: "index"` page over the catalog schema. Its row actions (View, Edit, View Catalog, Copy, Delete) are manifest actions that call registered handlers (`src/services/catalogIndexActions.js`); the last three are administrator-only.
- The listed column is a badge, the registers and schemas columns use the `catalogCount` formatter, and the organisation column shows the organisation's name.
- Add is shown to administrators only, and the read-only notice only to everyone else.
- The `type: "custom"` entry, the `CatalogsIndexView` registry entry and `CatalogiIndex.vue` are removed.

## Out of scope
The detail page (`declarative-pages-catalog-detail`). The rights the catalog routes check do not change.

Story: ConductionNL/opencatalogi#4225
