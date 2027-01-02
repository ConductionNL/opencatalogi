# Tasks

- [x] Check that `@conduction/nextcloud-vue` in `package.json` is a release carrying the widgets this page needs; bump it if not.
- [x] Check that nextcloud-vue `development` resolves a detail header component and declared sidebar tabs from the manifest (the open issue ConductionNL/nextcloud-vue#275 asks for this); if not, open or reuse a gap story there, link it as a blocker here and set `status:blocked`, instead of building a custom page.
- [x] `CatalogDetail`: declare as type:detail (schema catalog) with a header stats strip and declared sidebar tabs.
- [x] Delete the component and any CSS that is no longer used, and update or remove its specs.
- [x] Write the OpenSpec change `openspec/changes/declarative-pages-catalog-detail/` (proposal, a spec delta with this story's Given/When/Then as scenarios, tasks.md equal to this checklist), laid out like `openspec/changes/declarative-pages/` on main; then the tests.
- [x] Show the register and schema counts on the page (the `catalogCount` formatter on the configuration widget).
- [x] Staff access is a configuration row; ID, Created and Updated stay on the Metadata item of the Actions menu, and the spec says so.
- [x] Align the spec and proposal text with the built page.
- [x] Remove the unused `catalogMetadata.js` rows and their specs.
- [x] Move the `catalog-feed-consumers` registration above the publication-visibility comment.
