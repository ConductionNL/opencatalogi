---
kind: code
depends_on: []
---

# Proposal: dialogs-move-to-cndialog

## Why

Hydra gate 125 (dialog-shell) requires every dialog to render through the library's `CnDialog` (or
`CnConfirmDialog` / `CnWizardDialog`), so dialogs share one shell: title, close button, focus handling and footer.
OpenCatalogi still has 38 dialogs and modals that mount `NcDialog` or `NcModal` themselves. Moving them is a change
to every dialog of the app, and too large to make during the release freeze.

## What changes

- For now each of these files carries `@dialog-shell exclude`, naming this change, so gate 125 passes while the debt
  stays listed in one place.
- After the freeze, each dialog moves to `CnDialog` and loses its exclusion (T01). Gate 125 then holds every dialog of
  the app to the shared shell.

The dialogs:

- `src/dialogs/attachment/DeleteAttachmentDialog.vue`
- `src/dialogs/attachment/MassAttachmentModal.vue`
- `src/dialogs/caseType/CaseTypeResyncDialog.vue`
- `src/dialogs/category/DeleteCategoryDialog.vue`
- `src/dialogs/category/DeleteMultipleCategoriesDialog.vue`
- `src/dialogs/generic/CopyObjectDialog.vue`
- `src/dialogs/generic/DeleteObjectDialog.vue`
- `src/dialogs/listing/DeleteListingDialog.vue`
- `src/dialogs/logs/ViewLogDialog.vue`
- `src/dialogs/publication/PublishPublicationDialog.vue`
- `src/dialogs/publication/WithdrawPublicationDialog.vue`
- `src/dialogs/retention/RetentionDecisionDialog.vue`
- `src/dialogs/theme/DeleteMultipleThemesDialog.vue`
- `src/modals/attachment/EditAttachmentModal.vue`
- `src/modals/catalog/CatalogModal.vue`
- `src/modals/catalog/ViewCatalogi.vue`
- `src/modals/directory/AddDirectoryModal.vue`
- `src/modals/directory/FederationAddDirectoryModal.vue`
- `src/modals/directory/FederationDeleteListingModal.vue`
- `src/modals/directory/FederationEditListingModal.vue`
- `src/modals/directory/ViewDirectoryModal.vue`
- `src/modals/generic/UploadFiles.vue`
- `src/modals/glossary/ViewGlossaryModal.vue`
- `src/modals/object/DownloadObject.vue`
- `src/modals/object/LockObject.vue`
- `src/modals/object/MassDeleteObject.vue`
- `src/modals/object/MassDepublishObjects.vue`
- `src/modals/object/MassLockObjects.vue`
- `src/modals/object/MassPublishObjects.vue`
- `src/modals/object/MassUnlockObjects.vue`
- `src/modals/object/MassValidateObjects.vue`
- `src/modals/object/MergeObject.vue`
- `src/modals/object/MigrationObject.vue`
- `src/modals/object/ObjectModal.vue`
- `src/modals/object/UploadObject.vue`
- `src/modals/object/ViewObject.vue`
- `src/modals/theme/AddPublicationThemeModal.vue`
- `src/modals/theme/ViewThemeModal.vue`
