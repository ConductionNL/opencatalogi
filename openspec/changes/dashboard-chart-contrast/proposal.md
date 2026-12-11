---
kind: code
---

# Proposal: dashboard-chart-contrast

## Why

The dashboard's charts and status icons used Nextcloud's `--color-success`, `--color-warning`, `--color-error` and
`--color-info`. Those are pale background tints, about 1.2:1 on the page, far under the 3:1 WCAG 1.4.11 asks of
graphics. The donut's slices were hard to tell from the page, and from each other once hovered, because ApexCharts
lightens a hovered slice. The donut's centre label took the slice's colour, so its text fell under 4.5:1 (1.4.3). The
Activity chart set no colours, so ApexCharts' defaults applied, among them a pale green and yellow. The list widgets'
header icons and the depublished icon used the same tints, and the error message was written in one.

## What changes

- `useCategoricalChartColors()` gives five categorical colours, each read from `--color-chart-<n>` so a theme can set
  it, with fallbacks checked against the light and the dark page: every one 3:1 or more, adjacent ones apart for
  colour-blind readers. A category does not borrow a status colour.
- The donut sorts its slices largest first and folds the ones past the fifth into "Other", in the muted text colour.
  Slices are parted by a 2px gap in the page colour, a hovered slice keeps its colour, the centre label and legend are
  in the main text colour, and the legend names each slice's count, so no slice is told by colour alone.
- The Activity chart takes the categorical colours, and its legend the main text colour.
- The list widgets' header icons and the depublished icon use `--color-element-*`, the status colours meant for
  graphics; the error message uses `--color-error-text`.
