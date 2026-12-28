# Retire the menu and page management spec

## Why

The spec `retrofit-2026-05-26-menu-page-management` describes five modals: the menu modal, the menu item form, the page modal, the page content form and the copy-menu dialog. None of them exists under `src/` any more. They were removed on purpose: menus and pages are managed through `lib/Tool/CMSTool.php` and the object store. A spec that names components that are gone cannot have passing tests, so it blocks "every scenario has a passing test".

## What changes

- The five requirements of the spec are removed, and the capability folder with them.
- The parity map (`openspec/parity/capabilities.json`) stops listing the capability.

## Impact

No code changes. Menu and page management stays where it is: `lib/Tool/CMSTool.php`.

Refs ConductionNL/opencatalogi#3946
