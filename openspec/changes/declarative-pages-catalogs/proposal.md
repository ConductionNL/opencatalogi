# Declarative pages: the Catalogs page

## Why
The Catalogs list (`/catalogi`) was a custom Vue view: a wrapper around the shared index page with an administrator-only notice, four bespoke column renderers and a custom row-action list. The shared index page now declares per-column formatters, header and row actions with a reader-group condition, and a notice with a condition, so the page can be manifest configuration like the other list pages of this app.

## What changes
- The `Catalogs` page in `src/manifest.json` becomes `type: "index"` on the catalog schema. Its columns use the formatters `catalogListing` (Public or Private), `catalogCount` (registers and schemas) and `catalogOrganisation` (the organisation's name from OpenRegister).
- View opens the detail page. Edit, Copy and Delete are administrator-only row actions and Add is an administrator-only header action; they open the same modal and dialogs as before through named handlers (`editCatalog`, `copyCatalog`, `deleteCatalog`, `addCatalog`). View Catalog opens the catalog's publications.
- The read-only note is a manifest notice shown to everyone who is not an administrator.
- `CatalogiIndex.vue`, its route registration and its specs are removed. `@conduction/nextcloud-vue` is bumped to `2.313.0-dev.113`.

## Out of scope
- Who may edit a catalog: the server keeps its own check.
- The Public and Private pills: the column shows the word, without the coloured pill the old view drew.
