# dashboard

## ADDED Requirements

### Requirement: Dashboard charts and icons meet WCAG contrast (DCC-001)

Every chart mark and status icon on the dashboard SHALL have a contrast of at least 3:1 against the page, in the light
and the dark theme (WCAG 1.4.11), and all chart text SHALL be in the theme's text colours (WCAG 1.4.3). Charts SHALL
take categorical colours from `useCategoricalChartColors()`, which reads `--color-chart-1` to `--color-chart-5` and
falls back to a palette checked for both themes; a chart SHALL NOT colour a category with a status colour. The
publications-by-category donut SHALL show at most five slices, largest first, folding the rest into one "Other" slice
in the muted text colour; SHALL part its slices by a 2px gap in the page colour; SHALL keep a hovered slice's colour;
and SHALL name each slice and its count in the legend. Status icons SHALL use `--color-element-success`,
`--color-element-warning`, `--color-element-error` or `--color-primary-element`, never the pale `--color-success`,
`--color-warning`, `--color-error` or `--color-info`.

Nextcloud defines no categorical chart colours, so without an NL Design theme that sets `--color-chart-1` to
`--color-chart-5` the checked fallback palette applies, and it does not follow the instance's primary colour. This is
an exception to THM-001, which takes frontend colours from Nextcloud variables: a theme colour as a chart colour gives
no contrast guarantee, which this requirement exists for. The palette is read when the dashboard loads, so a theme
switch shows after a reload.

#### Scenario: Hovering a donut slice

- **GIVEN** a dashboard with publications in several schemas
- **WHEN** a user hovers a slice of the publications-by-category donut
- **THEN** the slice SHALL keep its colour, at 3:1 or more against the page
- **AND** the centre SHALL show the slice's name and count in the main text colour

> @e2e exclude Contrast is measured on the rendered chart with axe-core and a contrast check in a browser, not in a Playwright flow.

#### Scenario: More schemas than colours

- **GIVEN** publications in seven schemas
- **WHEN** the dashboard draws the donut
- **THEN** it SHALL show the four largest schemas and one "Other" slice holding the other three

> @e2e exclude Asserted by the Dashboard unit test; the seeded catalogue has fewer schemas.

#### Scenario: Status icons

- **GIVEN** the concept, scheduled, published and depublished list widgets
- **WHEN** the dashboard renders them
- **THEN** each header icon SHALL be at 3:1 or more against the page

> @e2e exclude Checked by a contrast measurement in a browser.
