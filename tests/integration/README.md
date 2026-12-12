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

## What is left

- Publishing and withdrawing a publication that has a document, and the
  file withdraw/republish moves: OpenRegister refuses uploads until
  `files_antivirus` has a working scanner (503 `malware-scan-unavailable`),
  so they cannot be seeded on a clean instance.
- The portal collections and saved searches act for a signed-in portal
  reader (DigiD session), not a Nextcloud account; they answer 401 here.
- Deleting a listing that was already deleted answers 200 "Listing removed"
  again (the made-up id answers 404).

## Feature collections that seed their own catalogue

`structured-data-discoverability`, `diwoo-tooi-vocabulary-binding` and `ooapi-catalog-publication` used to call
catalogues CI never creates (`woo-besluiten`, `hva-onderwijs`, `open-data`), so every request took its "or 404 / or 400"
branch and no success path ran. Since 12 Dec 2026 each seeds what it reads (setup and teardown as in
`opencatalogi-api-flows`, a per-run suffix on every slug) and removes it again:

- **structured-data-discoverability**: a catalogue and a draft publication. The publication renders as a schema.org
  `CreativeWork` (Accept header and `?format=schema`) for the admin; an anonymous reader gets 404, and the catalogue's
  anonymous `DataCatalog` does not list the draft. Unknown publication and unknown catalogue answer 404.
- **diwoo-tooi-vocabulary-binding**: a catalogue with `hasWooSitemap`, a plain catalogue and a draft. The DIWOO sitemap
  answers an XML urlset without the draft; the validator answers the admin a report and refuses a non-admin (403) and an
  anonymous caller (401); an unknown category code, the plain catalogue and an unknown catalogue each answer 400.
- **ooapi-catalog-publication**: a catalogue with `hasOoapi`, a plain catalogue and one course. The course is listed and
  read in its OOAPI shape by the admin and by a non-admin consumer, an anonymous caller gets 401, a page size of 1000 is
  clamped to 250, unknown course and organisation ids answer 404, the plain and unknown catalogues answer 404, the
  directory advertises the endpoint of the OOAPI catalogue only, and the validator refuses non-admin and anonymous calls.
  Seeding the course found that no OOAPI list had ever shown one: OpenRegister dropped the schemas' `x-ooapi`
  annotation (fixed in openregister `TopLevelAnnotationFold`, read from `configuration` here).

Not seeded, so not asserted: the elected `Dataset` shape with a `DataDownload` (SDD-003) and a sitemap entry for a
published publication both need a publication with a file, which a clean instance cannot upload (see above); the
`organizations` resource stays an empty page because the catalogue owner lives in OpenRegister's
`directory/nc-organisation` schema, which carries no `x-ooapi` annotation. Measured against an unknown course id,
`GET .../courses/{id}/offerings` answers 200 with an empty page instead of 404 (not asserted). Generator:
`cov/tools/newman-flows/gen_oc_seeded.py` on the `sig-pipeline/state` branch of openregister.

## A pm.test must throw to fail

Newman fails a `pm.test` only when its callback throws. `pm.test('200 or 404', () => [200, 404].includes(pm.response.code))`
returns a boolean that is ignored, so it passes on any status. Write `pm.expect(...)` (or `pm.response.to...`) inside the
callback. On 12 Dec 2026 106 such tests in six collections were rewritten and 13 of them turned out to be failing all along
(the OOAPI collection had no credentials, the schema.org collection called a malformed URL). Check with
`cov/tools/newman-vacuous/vacuous.py` on the `sig-pipeline/state` branch of openregister.
