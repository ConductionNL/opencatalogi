# Tasks

- [x] Check that `@conduction/nextcloud-vue` in `package.json` is a release carrying the widgets this page needs; bump it if not.
- [x] Check that nextcloud-vue `development` has a manifest per-column render component, a `visibleIf` header notice and a custom row-action slot on type:index; if one is missing, open a gap story in ConductionNL/nextcloud-vue, link it as a blocker here and set `status:blocked`, instead of building a custom page.
- [x] `Catalogs`: declare as type:index (schema catalog) with per-column render components, conditional below-header notice for non-admins, custom row actions.
- [x] Delete the component and any CSS that is no longer used, and update or remove its specs.
- [x] Write the OpenSpec change `openspec/changes/declarative-pages-catalogs/` (proposal, a spec delta with this story's Given/When/Then as scenarios, tasks.md equal to this checklist), laid out like `openspec/changes/declarative-pages/` on main; then the tests.
