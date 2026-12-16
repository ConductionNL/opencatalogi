# generic-object-modals

## ADDED Requirements

### Requirement: The object dialog locks while it saves (GOM-006)

While the publication dialog saves an object, and after a saved edit until the dialog has closed, the dialog MUST NOT
accept changes: its body SHALL be inert, so no property, file action or selection can be changed or focused, and it
SHALL be shown dimmed. The footer's Add File, Publish, Depublish, Delete and Save buttons SHALL be disabled. Close
SHALL stay available. A failed save SHALL unlock the dialog so the user can correct it.

#### Scenario: Fields are locked during a save

- **GIVEN** an editor has changed a property in the publication dialog
- **WHEN** they press Save and the request is still running
- **THEN** no property can be changed and the footer actions other than Close are disabled

> @e2e exclude The lock lasts only as long as the save request; asserted by Jest in ViewObject.spec.js with a held request.

#### Scenario: A saved edit stays locked until the dialog closes

- **GIVEN** an editor has saved an edit
- **WHEN** the dialog waits to close
- **THEN** it stays locked until it has closed

> @e2e exclude Timing of the close delay; asserted by Jest in ViewObject.spec.js.

#### Scenario: A failed save unlocks the dialog

- **GIVEN** an editor presses Save
- **WHEN** the request fails
- **THEN** the dialog is editable again

> @e2e exclude Needs a failing backend; asserted by Jest in ViewObject.spec.js.
