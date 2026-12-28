# The import-failure notification opens the Tables section

## Why

The "Open publication" link of a failed table import opened the publication page at the top, while "Import failed" shows in the Tables section further down. On 27 Dec 2026 the team decided to link to the top until OpenRegister's link dialect could name a section. OpenRegister now can (openregister#19028, openregister#20105), and the shared detail page scrolls to the widget a link names (nextcloud-vue#3736).

## What changes

- The `table-import-failed` rule's action target names `"section": "pub-tables"`, the Tables widget of the publication page.
- With OpenRegister's section support, the link carries `section=pub-tables`, and the publication page scrolls to the Tables widget once it has rendered.

## Impact

- Only the rule's declaration changes. An OpenRegister without section support ignores the field and opens the page at the top, as before.
