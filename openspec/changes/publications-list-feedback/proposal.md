---
kind: code
depends_on: [publications-cards-follow-columns]
---

# Proposal: publications-list-feedback

## Why

Sorting a catalog's publications, or going to another page, showed nothing until the new rows arrived. The library
shows its spinner only while a list has no rows yet; after that it keeps the old rows on screen, unchanged, while it
fetches, so a click on a column header seemed to do nothing for as long as the server took.

The selection bar drew Publish and Depublish as labels only, next to Copy selected and Delete selected with their
icons, although the manifest gives both an icon. The library draws a declared bulk action's icon only under its More
menu.

## What changes

- While the list fetches over the rows on screen (a sort, another page, a filter, a search), the collection is
  `aria-busy` and its rows, cards or list items are dimmed and cannot be clicked. The dimming starts after 200 ms, so a
  quick answer does not flicker, and ends at once when the rows are in. The table's header stays as it was, so the
  column being sorted on stays readable.
- A bulk action in the selection bar shows the icon it declares, as Copy selected and Delete selected do.
- Each option of the Status filter shows the icon and colour its rows show, so the filter reads as the table.

The library side of each is a fix to `@conduction/nextcloud-vue` 2.129.0, made as a local patch (webpack.config.js `libraryPatches`)
during the release freeze, and dropped once the library carries it.
