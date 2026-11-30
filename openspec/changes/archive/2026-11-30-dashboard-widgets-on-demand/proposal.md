# Proposal: dashboard-widgets-on-demand

## Why

Nextcloud's Dashboard runs `load()` of every enabled widget on every Dashboard
page, whether the user shows the widget or not. Each of OpenCatalogi's five
widgets added the shared vendor chunk (210 KB), the shared nextcloud-vue chunk
(2.8 MB), the library stylesheet (css/nextcloud-vue.css) and its own entry
(176-545 KB, 1.7 MB for the five), so every core Dashboard load of every user
on an install with OpenCatalogi enabled paid for about 4.7 MB of JavaScript and
the library stylesheet, even with no OpenCatalogi widget on the layout.

## What

- The five widget entries become one `dashboardWidgets` entry that only
  registers the five widget ids with `OCA.Dashboard` and imports nothing from
  Vue or the library.
- The widgets (`dashboardWidgetsApp.js`: the same five components, mounted as
  before with the Dashboard's title and the l10n helpers) load as an async chunk
  on the first OpenCatalogi widget the Dashboard draws, and link the library
  stylesheet then, once.
- Each PHP widget's `load()` adds only that registrar and the widgets' own
  stylesheet (Nextcloud queues the shared script once).

Same lever as dossiq#7480, pipelinq#4408 and stackiq#2383.
