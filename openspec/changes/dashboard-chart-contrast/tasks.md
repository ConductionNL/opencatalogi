# Tasks: dashboard-chart-contrast

- [x] **T01**: Give `useCategoricalChartColors()` five `--color-chart-<n>` slots with fallbacks checked by the dataviz palette validator against #ffffff and #171717, and add `useOtherChartColor()` and `useChartInk()` (DCC-001). Verify: Jest in `src/composables/useChartColors.spec.js`.
- [x] **T02**: In `Dashboard.vue`, sort the donut's slices, fold the ones past the fifth into "Other", part them by a 2px gap, keep a hovered slice's colour, put the centre label and legend in the main text colour with counts in the legend, and give the Activity chart the categorical colours (DCC-001). Verify: Jest in `DashboardChartContrast.spec.js`; in a browser, the hovered slice and the centre label measured against the page.
- [x] **T03**: Move the list widgets' header icons and the depublished icon to `--color-element-*`, and the error message to `--color-error-text` (DCC-001). Verify: contrast measured in a browser; axe-core (WCAG 2.2 AA) on the dashboard.
