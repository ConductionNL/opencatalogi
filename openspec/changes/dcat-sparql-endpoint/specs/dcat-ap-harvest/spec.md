---
status: proposed
---

# DCAT-AP harvest

## ADDED Requirements

### Requirement: A SPARQL endpoint serves the published catalogue (REQ-DSE-001)

`GET` and `POST /api/sparql` (public, CORS) SHALL answer SPARQL 1.1 `SELECT`, `ASK`, `CONSTRUCT` and `DESCRIBE` queries over the published DCAT graph, in SPARQL JSON results or the RDF format asked for. The graph SHALL be built from the same anonymous public read as `/api/dcat` and cached, and the cache SHALL be invalidated when a publication or catalogue changes. Update operations, `SERVICE` and `LOAD` SHALL be refused with 400. A result SHALL be capped at 10,000 rows and a query at 10 seconds, with the cap said in the response. Moved from REQ-DCC-003 of `dcat-catalogue-completion` (decision 28 Nov 2026, option (c)).

#### Scenario: A SPARQL query over the catalogue
<!-- @e2e exclude Public query endpoint; proven by SparqlEndpointTest::testASelectQueryListsTheDatasetsOfATheme, which fails on today's code because the route does not exist. -->

- **GIVEN** three public datasets of which two carry the data theme TRAN, and one draft carrying TRAN
- **WHEN** a client posts `SELECT ?d WHERE { ?d a dcat:Dataset ; dcat:theme <http://publications.europa.eu/resource/authority/data-theme/TRAN> }`
- **THEN** the answer lists exactly the two public datasets

#### Scenario: An update is refused
<!-- @e2e exclude Fail-closed path; proven by SparqlEndpointTest::testAnUpdateIsRefused. -->

- **WHEN** a client posts `INSERT DATA { <x> <y> <z> }`
- **THEN** the answer is 400 and nothing changes
