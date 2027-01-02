# Declarative pages: the catalog detail page

## Why
The catalog detail page (`/catalogi/:id`) was a custom Vue view: a thin wrapper around the shared detail page with its own header buttons, grids and an administrator-only Feed consumers panel. The shared detail page type now declares header actions (with `adminOnly`), widget visibility by reader group and sidebar tabs, so the page can be manifest configuration like the other detail pages of this app.

## What changes
- The `CatalogDetail` page in `src/manifest.json` becomes `type: "detail"` on the catalog schema, with header chips (slug, status, listing), a data widget for the catalog's fields, a configuration data widget that shows the register and schema counts, the publication features and the staff access line, the Feed consumers widget for administrators and an audit sidebar tab. ID, Created and Updated are on the Metadata item of the Actions menu.
- Back and View publications become header links; Edit becomes an administrator-only header action that opens the same catalog modal as before.
- The Feed consumers panel is mounted as a registered widget (`catalog-feed-consumers`) that reads the catalog from the page's object context.
- `CatalogDetailPage.vue`, its route registration and its specs are removed.

## Out of scope
- Renaming catalog fields or changing who may edit a catalog: the Edit action stays administrator-only, and the server keeps its own check.
