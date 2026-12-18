---
kind: config
depends_on: []
---

# Proposal: publications-work-with-tilburg-woo-ui

## Summary

The one task left of the `publications` change (its task 13), carried forward when that change archived on 6 Dec 2026, so it is not dropped. Decision 2026-12-06T10:12:29Z (coordinator, delegated by Ruben; COORDINATOR-QUEUE.md): the task stays open, no lane runs it, the rest of `publications` archives. Listed in BLOCKED-EXTERNAL.md under Ruben.

## Why

tilburg-woo-ui is an external front end that reads the public publications API (`/api/{catalogSlug}` and its five sub-routes). The API contract is covered by unit tests and a live CORS run (`openspec/changes/archive/2026-12-06-publications`), but nobody has pointed that front end at a current instance.

## What changes

Nothing in code. A person points tilburg-woo-ui at a local OpenCatalogi and records what they saw; a regression becomes its own bug.

## Who

Ruben or the repo owner. Lanes do not run it (it belongs to the Softwarecatalogus front-end family, which lanes never touch).
