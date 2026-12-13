# dashboard-widgets-on-demand

## ADDED Requirements

### Requirement: A Dashboard without OpenCatalogi widgets loads none of their code

OpenCatalogi's Nextcloud Dashboard widgets SHALL load their components, Vue,
the shared nextcloud-vue chunk and the library stylesheet only when the
Dashboard draws an OpenCatalogi widget. The script every Dashboard loads for
them SHALL only register the widget ids with `OCA.Dashboard`.

#### Scenario: No OpenCatalogi widget on the layout

- **GIVEN** a user whose Dashboard layout holds no OpenCatalogi widget
- **WHEN** the Dashboard loads
- **THEN** opencatalogi-shared-nc-vue.js, opencatalogi-shared-vendor.js and css/nextcloud-vue.css of opencatalogi are not requested

#### Scenario: An OpenCatalogi widget on the layout

- **GIVEN** a user whose Dashboard layout holds the catalogs widget
- **WHEN** the Dashboard draws it
- **THEN** the widgets module loads, the library stylesheet is linked once, and the widget renders as before
