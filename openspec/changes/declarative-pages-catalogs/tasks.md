# Tasks: the Catalogs page is manifest config

- [x] 1. Check that `@conduction/nextcloud-vue` carries the notice and Add conditions (nextcloud-vue#4023, in 2.313.0-dev.106).
- [ ] 2. Check that nextcloud-vue can express "not an administrator" for the notice (see the progress comment on opencatalogi#4225).
- [x] 3. Row-action and Add handlers in `src/services/catalogIndexActions.js`, registered, with tests.
- [ ] 4. `Catalogs`: declare as type:index with the badge, count and organisation columns, the notice and the row actions.
- [ ] 5. Delete `CatalogiIndex.vue`, its CSS and the three specs that mount it; keep the behaviour covered by the handler spec and a manifest assertion.
