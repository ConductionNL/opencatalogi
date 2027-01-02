---
kind: code
depends_on: []
---

# Proposal: harvest-conflict-endpoint

## Summary

One route, `GET /api/harvest/conflicts`, lists the harvest conflicts of every source together with the publication each collides with. The Harvest review page can then be a manifest index over that route (`entitySource: "endpoint"`) instead of a hand-written view.

## Why

Today `src/services/harvestReview.js` calls OpenRegister once per source (`fetchConflicts`) and once per conflict for the local object (`fetchLocalObject`) in the browser. An index page reads one route, so the join moves to the server first.

## What changes

- A read-only route `GET /api/harvest/conflicts` with `_limit` (default 50) and `_offset`, answering `{results, total, limit, offset, failed}`. `failed` names a source (`sourceId`, `feed`); the reason goes to the server log.
- A row has the shape `reviewRows()` builds in the browser: `key`, `sourceId`, `recordId`, `feed`, `title`, `dataset`, `route`, `reason`, `since`, so the page reads it unchanged.
- Only conflicts on publications the caller may update are listed, through OpenRegister's own filter. The app stores no queue.
- A source whose sync records cannot be read is named in `failed` and does not empty the list.

## Out of scope

- The bulk resolve route (its own story).
- Changing how one conflict is resolved (REQ-HCP-004).
