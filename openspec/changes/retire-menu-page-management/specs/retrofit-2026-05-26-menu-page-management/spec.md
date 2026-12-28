## REMOVED Requirements

### Requirement: Menu view/edit modal (REQ-MENU-001)

**Reason**: The menu modal and the delete-menu-item modal were removed from the app. Menus are created, listed and extended through `lib/Tool/CMSTool.php`.

**Migration**: `openspec/specs/cms-tool/spec.md`, requirements CMS-T-004, CMS-T-005 and CMS-T-006.

### Requirement: Menu item form (REQ-MENU-002)

**Reason**: The menu item form with its icon, group and value-mode handling is not in the app any more. Adding an item is the CMS tool's `cms_add_menu_item`.

**Migration**: `openspec/specs/cms-tool/spec.md`, requirement CMS-T-006.

### Requirement: Page view/edit modal (REQ-MENU-003)

**Reason**: The page modal was removed. Pages are created and listed through the CMS tool and the object store.

**Migration**: `openspec/specs/cms-tool/spec.md`, requirements CMS-T-002 and CMS-T-003.

### Requirement: Page content form (REQ-MENU-004)

**Reason**: The page content form and the delete-page-content dialog were removed with the page modal.

**Migration**: `openspec/specs/cms-tool/spec.md`, requirements CMS-T-002 and CMS-T-003.

### Requirement: Copy menu (REQ-MENU-005)

**Reason**: The copy-menu dialog was removed. A menu is duplicated by creating one with the CMS tool.

**Migration**: `openspec/specs/cms-tool/spec.md`, requirement CMS-T-004.
