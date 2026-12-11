# Tasks: dialogs-move-to-cndialog

- [ ] **T01**: After the release freeze, render each dialog listed in the proposal through `CnDialog`, `CnConfirmDialog` or `CnWizardDialog`, and remove its `@dialog-shell exclude` comment. Verify: hydra gate 125 reports no exclusions for opencatalogi; each dialog checked in a browser (title, close, focus, footer actions).
