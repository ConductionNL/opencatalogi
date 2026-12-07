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

## What is left

Success paths with body assertions for the writes (create a catalog, a
publication, a Woo request and walk them through their lifecycle), which
need seeded objects per resource. The feature collections beside these two
cover some of that already.
