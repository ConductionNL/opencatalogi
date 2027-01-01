# Declarative pages: the catalog detail page

## Why
`CatalogDetail` on `/catalogi/:id` is a hand-written Vue view (`CatalogDetailPageView`, about 320 lines) that wraps `CnDetailPage` with a bespoke header, five widgets and a sidebar. Its metadata, configuration, description and raw-data cards are all expressible with shared widgets, and the other detail pages of this app (`OrganizationDetail`, `ThemeDetail`) already run that way. The page becomes manifest configuration, so it shares the fleet's header, actions, tabs and cards.

## What changes
- `CatalogDetail` in `src/manifest.json` is `type: "detail"` (register and schema resolved for the catalog schema, `idParam` from the route, `permissions: true`) with a `data` widget, a `stats-block` for the registers and schemas it lists, and a declared audit tab in the sidebar.
- The Feed consumers panel, today mounted only for administrators, becomes an app-registered widget (`catalog-feed-consumers`) that reads the catalog's slug from the record and renders nothing for a non-administrator, registered in `src/registry.js` like `theme-preview`.
- Edit is the shared detail Edit, gated by `permissions: true` (the record's `@self.can`) instead of `useIsAdmin`.
- The "View Publications" shortcut moves to the page's declared actions if the shared detail page can declare a route action; if it cannot, a gap story is opened in nextcloud-vue and this change stays blocked on it (see tasks).
- `CatalogDetailPage.vue`, its two specs and `catalogMetadata.js` rows that only it used are removed.

## Out of scope
- The Publications index and the Catalogs index stay as they are.
