---
kind: code
depends_on: []
---

# Proposal: navigation-advanced-foldout

## Why

ADR-126 moves the app chrome entries out of the navigation's footer into its Advanced foldout and takes the Restart
tutorial entry out of the menu, since the tour can be replayed from the Personal settings dialog. OpenCatalogi still
had Store and Features & roadmap in the footer and Restart tutorial in the menu.

## What changes

- Store, Reports, Features & roadmap and Flows sit in the Advanced foldout, in that order (ADR-126).
- Restart tutorial leaves the menu. The tour stays reachable from the Personal settings dialog, whose Walkthrough
  section offers "Take the guided tour of this app again." (`CnAppRoot` in `@conduction/nextcloud-vue` 2.129.0).
- Documentation sits in the foldout as well, first, for this release. This deviates from ADR-126 Decision 2, which
  keeps Documentation in the footer, while the documentation site is being corrected; it moves back afterwards.

Hydra gate-107 still checks ADR-114, which puts these entries in the footer, so it reports the three entries until
the gate follows ADR-126 and Documentation is back in the footer.
