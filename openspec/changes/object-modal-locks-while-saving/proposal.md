---
kind: code
depends_on: []
---

# Proposal: object-modal-locks-while-saving

## Why

The publication dialog (`ViewObject.vue`) kept every field editable while it saved. A value changed during the
request was not in the request, and was then lost when a saved edit closed the dialog a second later. The footer
actions (add file, publish, depublish, delete) could also start a second write on the same object mid-save.

## What changes

- While a save runs, and until a saved edit has closed the dialog, the dialog body is `inert`: no property, file
  action or selection can be changed or focused, and it is dimmed. The footer's Add File, Publish, Depublish, Delete
  and Save are disabled. Close stays available.
