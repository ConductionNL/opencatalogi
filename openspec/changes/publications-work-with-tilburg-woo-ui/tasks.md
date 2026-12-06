# Tasks: publications-work-with-tilburg-woo-ui

Carried forward from `publications` task 13 (archived as `openspec/changes/archive/2026-12-06-publications`). Not a lane task: decision 2026-12-06T10:12:29Z.

## 1. Test with tilburg-woo-ui

- [ ] 1.1 Start a local OpenCatalogi, point tilburg-woo-ui at it, and confirm: the publication list loads with pagination and facets; a `?schemas[or]=...` request answers without error (the scope is the catalog's own since PUB-013, so the list is the catalog's); a single publication page loads with its attached files; `/uses` and `/used` return the expected objects; no CORS error in the browser console. File any regression as its own bug. Verify: the five checks and their outcome in the PR body. (needs a person, BLOCKED-EXTERNAL.md)
