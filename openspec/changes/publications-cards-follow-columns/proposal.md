---
kind: code
depends_on: [publication-list-status-icons, publications-sidebar-columns-per-schema]
---

# Proposal: publications-cards-follow-columns

## Why

The Cards view of a catalog's publications drew every card from the page's own schema, the publication schema, while
the list holds rows of every schema the catalog covers. A card took its title from that schema's name field and its
facts from that schema's first four properties. On a catalog whose rows use other field names, such as the Woo schemas'
`titel`, every card was titled with the publication's id and every fact read "—". On the WOO catalog, whose schemas
share their Dutch fields, the cards showed four fixed facts (Kenmerk, Categorie, Thema, Samenvatting) and none of what
the table shows: no status date, no file count, no update time. The Columns tab changed the table only.

## What changes

- A card shows what the table shows: the title column's value (Name, `@self.name`) as its title, and every other
  column the table shows as a fact, in the table's order, under the column's name.
- A fact reads as its table cell: the status line ("Published on 9-3-2026"), the file count, the update time, and
  any other column through the cell renderer, with the row's own schema property.
- The Columns tab picks the facts, since it picks the columns: a column added there shows on every card, one
  removed there leaves them.
- The summary line under a card's title goes, since no column shows it; a summary column chosen in the Columns tab
  shows it as a fact.
- A card selects, opens its menu and keeps its status accent as before.

The page draws the card through CnIndexPage's `#card` slot, with the library's CnObjectCard, so no library change is
needed.
