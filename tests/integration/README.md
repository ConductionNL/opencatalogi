# tests/integration: the collections CI runs

The Code Quality caller runs every `*.postman_collection.json` in this folder
(`enable-newman: true`, default `newman-collection-path`). `newman-seed-command`
runs `tests/e2e/ci-seed.sh` with `CI_SEED_API_ONLY=1` first, so the publication
register and its schemas exist. Nothing here depends on demo data.

## opencatalogi-api-read and opencatalogi-api-write-guards

Together they call all 292 API routes in `appinfo/routes.php` (measured
7 Dec 2026; the `/api/v1/...` aliases answer the same routes). `00 setup`
creates the non-admin user `newman-reach-user` and an app password per user
(app passwords keep every request under the ADR-124 budget); `99 teardown`
revokes them.

`opencatalogi-api-read`, every GET and OPTIONS route:

- the admin call: status and body shape. Routes with an id, slug or token are
  called with a made-up one (`00000000-0000-4000-8000-000000000000`,
  `newman-missing-catalog`, `999999999`), so they assert the error path.
- a non-admin call: 403 on the admin-only routes.
- an anonymous call: refused with 401/403 unless the route is public.
- per OPTIONS route, the CORS preflight.

`opencatalogi-api-write-guards`, every POST, PUT and DELETE route. It never
calls an admin write that could succeed:

- an anonymous call with an empty JSON body: refused with 401/403 unless the
  route is public (then the empty body takes the 400/404 error path);
- a non-admin call with an empty body: refused with 403 on admin-only routes;
- where the route takes an id or slug: the admin call with a made-up one,
  asserting the error path.

`POST /api/publications/{id}/error-reports` is rate limited: a fresh instance
answers 404, a second run on the same instance 429. Both are accepted.

Every answer was recorded twice on a clean Nextcloud 34 + PostgreSQL 16 with
OpenRegister main and asserted as seen; no route answered 500.

## opencatalogi-api-flows: seeded success paths

Where the two collections above assert refusals and error paths, this one
creates real objects and walks them through their lifecycle, asserting the
stored state after every write and the refusals on the real object:

- `10` a catalogue of its own (published in the past, so anonymous readers
  see it in `/api/catalogi`), looked up by slug;
- `20` a listing: create (the field allow-list drops `lastError`), read,
  update (`catalogusId` is not updatable), list, delete, 404 after;
- `30` a harvest feed on that catalogue: the 422s for a missing catalogue or
  schema, create, list, status, rename, delete, 404 after;
- `40` a feed consumer on that catalogue: create, issue a key (the secret is
  shown once, never stored in the answer), signed-in readers on, revoke the
  key, disable;
- `50` a draft publication: visibility for admin and non-admin, publish
  refused (`no-documents`), unlist and list again, withdraw refused
  (`reason-missing`, `wrong-state`), purge the draft, 404 after;
- `60` a theme and a glossary term served to anonymous readers, gone after
  their delete;
- `70` the retention defaults read and written back unchanged;
- `90` the catalogue removed.

Every object carries a per-run suffix, so the collection runs again on the
same instance. Measured 7 Dec 2026 on Nextcloud 34 + PostgreSQL 16 with
OpenRegister main: 76 requests, 136 assertions, green 3 times with the
300 ms budget injected (dated exceptions in `tests/performance/budget.json`).

## Feature catalogs seeded by ci-seed.sh

In Newman mode (`CI_SEED_API_ONLY=1`) `ci-seed.sh` also creates, once per
instance, the catalogs three feature collections name, plus one published
publication in the shared publication register:

- `woo-besluiten` (`hasWooSitemap`): diwoo-tooi-vocabulary-binding's sitemap
  and validator answer 200;
- `hva-onderwijs` (`hasOoapi`): ooapi-catalog-publication's course, program
  and organization lists and its validator answer 200, and the directory
  advertises its `ooapiEndpoint`;
- `open-data`: the catalog structured-data-discoverability names for SDD-003;
- `Newman seeded publication`, published without a document
  (`confirmNoDocuments`); structured-data-discoverability looks it up and
  SDD-001 serves it as JSON-LD.

So opencatalogi-api-flows no longer asserts an empty listing for its own
catalogue: it asserts every listed publication is published.

## What is left

- SDD-003 (an elected `schema:Dataset` publication) stays on its 404 path:
  `SchemaOrgService::isDatasetElected()` reads `schemaOrgDataset` from the
  catalog, but the catalog schema does not declare it, so OpenRegister drops
  it on save; and a `distribution` needs an uploaded file (above).
- The seeded OOAPI catalog lists no courses, so the single-course and
  offering requests stay on their 404 paths.
- A Woo publication (with `wooCategory`) cannot be published on a clean
  instance: the DiWoo completeness check wants a publisher, which needs an
  organisation with a TOOI identifier. The Woo sitemap therefore answers 200
  with no entries.
- Publishing and withdrawing a publication that has a document, and the
  file withdraw/republish moves: OpenRegister refuses uploads until
  `files_antivirus` has a working scanner (503 `malware-scan-unavailable`),
  so they cannot be seeded on a clean instance.
- The portal collections and saved searches act for a signed-in portal
  reader (DigiD session), not a Nextcloud account; they answer 401 here.
- Deleting a listing that was already deleted answers 200 "Listing removed"
  again (the made-up id answers 404).

## A pm.test must throw to fail

Newman fails a `pm.test` only when its callback throws. `pm.test('200 or 404', () => [200, 404].includes(pm.response.code))`
returns a boolean that is ignored, so it passes on any status. Write `pm.expect(...)` (or `pm.response.to...`) inside the
callback. On 12 Dec 2026 106 such tests in six collections were rewritten and 13 of them turned out to be failing all along
(the OOAPI collection had no credentials, the schema.org collection called a malformed URL). Check with
`cov/tools/newman-vacuous/vacuous.py` on the `sig-pipeline/state` branch of openregister.

The DIWOO sitemap requests target a catalog that is not a Woo catalog in CI (no Woo catalog is seeded), so they assert the
documented `400 Invalid Woo catalog`; seed one to exercise the 200 path.
