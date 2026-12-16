# Tasks: object-modal-locks-while-saving

- [x] **T01**: In `ViewObject.vue`, add `isLocked` (saving, or a saved edit closing), make the dialog body `inert` and dimmed while locked, and disable Add File, Publish, Depublish, Delete and Save; reset the lock when the dialog closes (GOM-006). Verify: Jest in `ViewObject.spec.js` for the lock during a held save, after a saved edit, after a failed save, and the inert body.
