---
status: done
---

# retrofit-2026-05-26-generic-dialogs Specification

## Purpose
Provides the shared confirmation and action dialogs used across OpenCatalogi. Destructive delete dialogs for objects, attachments, categories, listings, and themes require explicit confirmation before deleting the targeted entity or selection and refresh the affected list, while the copy-object dialog duplicates an object and the publish-publication dialog publishes a targeted publication.

## Requirements
### Requirement: Destructive confirmation dialogs (REQ-DLG-001)
Each delete dialog (object, attachment, category, multiple categories, listing, multiple themes) MUST require explicit confirmation, MUST perform the deletion of the targeted entity or selection, and MUST refresh the affected list and close on completion.

#### Scenario: Delete requires confirmation
- **GIVEN** a delete dialog is open
- **WHEN** the user confirms
- **THEN** the targeted entity (or selection) MUST be deleted and the list refreshed
- @e2e exclude covered by src/dialogs/generic/DeleteObjectDialog.spec.js::DeleteObjectDialog.deleteObject, one object works (jest)

### Requirement: Copy object dialog (REQ-DLG-002)
The copy-object dialog MUST duplicate the targeted object and close on completion.

#### Scenario: Object copied
- **GIVEN** the copy-object dialog is open for an object
- **WHEN** the copy is confirmed
- **THEN** a duplicate object MUST be created and the dialog closed
- @e2e exclude covered by src/dialogs/generic/CopyObjectDialog.spec.js::copies, refreshes the list, then clears the state and closes after two seconds (jest)

### Requirement: Publish publication dialog (REQ-DLG-003)
The publish-publication dialog MUST publish the targeted publication and close on completion.

#### Scenario: Publication published
@e2e exclude the publish goes to OpenRegister's publish route, which the test stack does not drive from a browser; covered by src/dialogs/publication/PublishPublicationDialog.spec.js::PublishPublicationDialog publishes an unpublished publication and shows the success note (jest), and the dialog's Close button is covered by ::closes through the navigation store (it calls setDialog(false); the dialog stays open on its success note until then).

- **GIVEN** the publish dialog is open for a publication
- **WHEN** the publish is confirmed
- **THEN** the publication MUST be published and the dialog closed

