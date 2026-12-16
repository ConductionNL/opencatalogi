# Tasks: catalog-modal-publish-and-saving

- [x] **T01**: Keep `published` on the `Catalogi` entity (type, hydrate, validation) so a save no longer clears it (CMP-001). Verify: Jest in `catalogi.spec.ts`.
- [x] **T02**: Add `objectStore.patchObject` and, in `CatalogModal.vue`, Publish/Depublish for an edited catalog that sets or clears only `published` with it, leaves the form editable and the dialog open, disables Save and the pressed button meanwhile, and reports a failure (CMP-001). Verify: Jest in `CatalogModal.spec.js` for publish, depublish, a held and a failed request; a browser run that publishes, reopens, depublishes and reopens.
- [x] **T03**: In `CatalogModal.vue`, track the save in the dialog itself: disable every field, Save, Publish and Close, show a loading icon on Save and set the modal's `noClose` while it runs; unlock on a failed save (CMP-002). Verify: Jest in `CatalogModal.spec.js` with a held and a failed request.
- [x] **T04**: In `CatalogModal.vue`, lift the 100px cap on the multiple selects so every chosen register and schema shows, and space the fields so a raised label clears the field above it. Verify: a screenshot of the WOO catalog's dialog with five schemas.
- [x] **T05**: In `CatalogiIndex.vue`, open Edit on the catalog as the list holds it now, not the row menu's copy (CMP-001). Verify: the browser run of T02.
