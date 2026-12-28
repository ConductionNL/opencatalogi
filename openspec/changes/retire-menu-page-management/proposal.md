# Proposal: retire-menu-page-management

## Summary

Remove the `retrofit-2026-05-26-menu-page-management` spec. It describes the menu and page modals, the menu item and page content forms and the copy-menu dialog of the catalog front end. None of those components exists under `src/`, `lib/` or `tests/` any more: they were removed on purpose, and menus and pages are now managed through the CMS tool (`lib/Tool/CMSTool.php`, specified in `openspec/specs/cms-tool/spec.md`) and the object store. Its five scenarios each carried an `@e2e exclude spec drift` line because no test can hold code that is gone.

## What replaces it

Creating, listing and adding items to menus and pages is specified by `cms-tool` (CMS-T-002 to CMS-T-006). Nothing is restored.

## Scope

- Remove the five requirements REQ-MENU-001 to REQ-MENU-005 and delete `openspec/specs/retrofit-2026-05-26-menu-page-management/` (`spec.md` and `screens.md`).
- Drop the spec from the parity file `openspec/parity/capabilities.json` (the public-cms capability list and its board mapping).
- No code, register or test changes.

Refs ConductionNL/opencatalogi#3946 and #3982.
