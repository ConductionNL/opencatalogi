# Declarative pages: the dashboard

## Why
The dashboard page was a custom Vue view. Its tiles, activity chart and newest-per-status lists are all expressible with the shared dashboard widgets, so the page becomes manifest configuration.

## What changes
- The `Dashboard` page in `src/manifest.json` is `type: "dashboard"` with stat, chart and object-table widgets.
- The custom `DashboardView`, its specs and the helpers only it used are removed.
- The publications-by-category donut is not part of the page until a widget can group by schema; that gap is tracked as its own story.
