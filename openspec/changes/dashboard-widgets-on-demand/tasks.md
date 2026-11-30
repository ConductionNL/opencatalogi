# Tasks: dashboard-widgets-on-demand

- [x] 1.1 One dashboardWidgets entry registers the five ids only and loads `dashboardWidgetsApp.js` on the first drawn widget (`src/dashboardWidgets.js`, `src/dashboardWidgetIds.js`, `src/dashboardWidgetsApp.js`, `webpack.config.js`)
- [x] 1.2 Each `lib/Dashboard/*Widget::load()` adds only the registrar and `css/dashboardWidgets.css`
- [x] 1.3 Tests (`tests/vitest/dashboardWidgetEntries.spec.js`, `tests/Unit/Dashboard/RetentionWidgetTest.php`, `tests/Unit/Dashboard/MostViewedPublicationsWidgetTest.php`)
- [ ] 2.1 Live: core Dashboard before/after on the sandbox reference stack, and every OpenCatalogi widget renders
