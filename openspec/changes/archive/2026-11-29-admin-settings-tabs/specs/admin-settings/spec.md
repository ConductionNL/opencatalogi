## ADDED Requirements

### Requirement: The admin page splits into tabs
The OpenCatalogi admin page MUST be one `CnAdminSettingsShell` in the board look with an underline tab strip General, Publishing, Harvesting and Federation (board OcCatalogueSettings, hydra admin-settings-tabs). It MUST mount only the open tab's sections, MUST keep the open tab in the URL fragment, and MUST keep every section the page had on one of the tabs: General holds the version card, Data storage, Instance mode and Rights per group; Publishing holds Publishing options and Council documents; Harvesting holds Woo-index harvester readiness, GitHub harvest and Harvest feeds; Federation holds Federation sync.

#### Scenario: An admin opens the Harvesting tab
@e2e exclude Asserted in tests/vitest/settingsTabs.spec.js; the pixel check against board OcCatalogueSettings covers the drawn page.
- **GIVEN** an administrator on /settings/admin/opencatalogi
- **WHEN** they open the Harvesting tab
- **THEN** the address MUST end in `#harvest`
- **AND** the page MUST show Woo-index harvester readiness, GitHub harvest and Harvest feeds
- **AND** the sections of the other tabs MUST NOT be mounted

#### Scenario: A harvested publication links to its feed
@e2e exclude Asserted in src/components/widgets/PublicationVisibilityWidget.harvestedFrom.spec.js.
- **GIVEN** a publication harvested from a feed
- **WHEN** its page shows the "Harvested from" line
- **THEN** the feed's name MUST link to /settings/admin/opencatalogi#harvest
