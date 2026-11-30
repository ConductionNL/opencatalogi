---
kind: code
depends_on: []
---

# Proposal: dcat-sparql-endpoint

## Summary

A read-only SPARQL 1.1 query endpoint serves the published DCAT graph. Split off from `dcat-catalogue-completion` (its tasks 3.2 and 3.3), which archived with the licence list, the data.overheid.nl registration and the dereferencing IRIs.

- Rows: 8.8 ("A linked data or SPARQL endpoint serves the catalogue"). The linked-data half (dereferencing IRIs, REQ-DCC-003) is built; the query half is this change.
- Status: on hold. Decision 28 Nov 2026 (coordinator, delegated by Ruben; FINISH-ORDER.md DECISIONS, opencatalogi#3301), option (c): row 8.8 stays on the roadmap until OpenRegister offers a query endpoint. No GPL dependency. Revisit option (a) when ARC2 ships its SQLite store.
- Build rules: openspec/woo-build-rules.md

## Why

The DCAT feed and the dereferencing IRIs let a harvester download the catalogue, but not query it. A SPARQL endpoint lets a client ask, for example, which datasets carry a given data theme, without harvesting everything first.

## Why it is on hold

Recorded in `dcat-catalogue-completion` task 3.2 (29 Nov 2026) and opencatalogi#3301: no maintained, permissively licenced PHP SPARQL engine over an in-memory graph qualifies today.

- `semsol/arc2` 3.1.0 (the latest release) parses SPARQL but executes it only in its MySQL store; its SQLite store exists only on the unreleased main branch, which requires PHP ^8.4 (this app supports 8.3).
- `sweetrdf/in-memory-store-sqlite` 2.0.0 runs SPARQL over an in-memory SQLite graph, but is GPL-2.0.

The proposal of `dcat-catalogue-completion` said: if none qualifies, stop and report; do not write a SPARQL parser. That stands.

## What changes (once unblocked)

- `GET` and `POST /api/sparql` (public, CORS) answer SPARQL 1.1 `SELECT`, `ASK`, `CONSTRUCT` and `DESCRIBE` over the published DCAT graph, delegating to OpenRegister's query endpoint when it exists, or to a qualifying library.

## Fail closed

- The endpoint answers only from the published graph, built from the same anonymous public read as `/api/dcat`.
- SPARQL Update, `SERVICE` and `LOAD` are refused with 400; a result is capped at 10,000 rows and a query at 10 seconds, with the cap said in the response; a query it cannot parse answers 400.

## Out of scope

- A general SPARQL endpoint over every OpenRegister register (that is OpenRegister's).

## Dependencies

- OpenRegister offers a query endpoint over a register's graph, or a permissively licenced PHP SPARQL engine over an in-memory graph is released (ARC2 with its SQLite store and a PHP floor this app meets).
