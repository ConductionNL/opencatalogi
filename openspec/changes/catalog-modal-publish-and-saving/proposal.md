---
kind: code
depends_on: []
---

# Proposal: catalog-modal-publish-and-saving

## Why

The catalog schema lets the public read a catalog only from its `published` date on, so a Woo site shows a catalog
only once it is published. The catalog dialog offered no way to publish, and every save from it cleared the date: the
`Catalogi` entity left `published` out, and the store replaces the whole object.

Saving also gave no feedback. The dialog waited for the store's loading flag under `catalog`, but the store keeps it
under `catalog_<id>` for an edit and `catalog_create` for a new catalog, so the fields stayed editable and the buttons
active while the request ran. And the Catalogs list's row menu could hand the dialog a copy of the row from before the
last write, so a reopened dialog showed the old values.

## What changes

- The `Catalogi` entity keeps `published`, so a save no longer clears it.
- Editing a catalog shows Publish, or Depublish when the catalog is published. Each changes only the stored
  catalog's `published` with a PATCH, through a new `objectStore.patchObject`, and leaves the dialog open with its
  form editable; only Save and the pressed button are disabled meanwhile. The button turns into the other one once the
  date is stored.
- While a save runs, every field is disabled, Save shows a loading icon in place of its own, Publish is disabled, and
  the dialog cannot be closed: Close is disabled and the dialog's own close button and Escape do nothing. A failed save
  unlocks the dialog and shows the store's error. The "Catalog is being edited/added..." line is gone.
- Edit in the Catalogs list opens the dialog on the catalog as the list holds it now.
- The Registers and Schemas selects grow with their chips instead of stopping at 100px, which hid the fifth schema of
  the WOO catalog under the next field, and the fields are spaced so their raised labels clear the field above.
