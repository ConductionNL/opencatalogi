#!/usr/bin/env bash
#
# SPDX-FileCopyrightText: 2026 OpenCatalogi Contributors
# SPDX-License-Identifier: EUPL-1.2
#
# Provision OpenCatalogi's OpenRegister register + schemas on a freshly
# installed Nextcloud, for the shared `E2E Tests (Playwright)` CI job.
#
# Wired up as the workflow's `playwright-seed-command`. That step runs AFTER
# `php -S` is up and with cwd set to the Nextcloud server root, so this is
# invoked as:
#
#     playwright-seed-command: 'bash apps/opencatalogi/tests/e2e/ci-seed.sh'
#
# The Newman job runs it as `CI_SEED_API_ONLY=1`, which stops after the register check.
#
# WHY THIS IS NEEDED
# ------------------
# `occ app:enable opencatalogi` runs the `InitializeSettings` post-migration
# repair step, which is supposed to import `lib/Settings/publication_register.json`
# into OpenRegister. Two things make that unreliable as the sole fresh-install
# path, and BOTH fail silently:
#
#   1. An IRepairStep runs with NO user session. OpenRegister's RBAC evaluates
#      the acting user, so the import can be denied outright — and
#      `InitializeSettings::run()` catches `\Exception` and downgrades it to
#      `$output->warning(...)`, explicitly "Non-fatal". `occ app:enable` still
#      exits 0.
#   2. It calls `loadSettings(force: false)`. The non-forced path is
#      version-guarded: it can advance the recorded configuration version
#      WITHOUT applying the register, so a second run then sees "already
#      current" and does nothing either.
#
# Either way the app enables cleanly, the SPA boots, and the register simply
# is not there. The e2e suite's failure mode in that state is a wall of
# `create 14/55 failed: 404` and `seeding a catalog must succeed` — messages
# that point at the fixtures, not at the missing import.
#
# So this script does the import EXPLICITLY through the admin HTTP API (which
# has a real session and passes RBAC), with `force: true` to defeat the
# version guard, and then VERIFIES the register and schemas actually exist.
# A failed provision becomes one loud step failure here instead of ~14
# misleading spec failures later.
#
# It is idempotent: the import is idempotent server-side, and re-running only
# re-verifies.

set -euo pipefail

# ── Target resolution ────────────────────────────────────────────────────────
# The shared workflow's "Seed test data" step declares no `env:` block, so
# BASE_URL / ADMIN_USER / ADMIN_PASSWORD are NOT exported to it (unlike the
# "Run Playwright tests" step). Accept them if a caller does set them, and fall
# back to the CI runner's own `php -S 0.0.0.0:8080` otherwise.
#
# That fallback is gated on actually being in CI. On a developer box
# `localhost:8080` is the SHARED dev container, and this script performs
# ADMIN WRITES — it must never silently import a register into someone else's
# environment. Off CI, an unset target is a hard error.
BASE="${PLAYWRIGHT_BASE_URL:-${BASE_URL:-${NEXTCLOUD_URL:-}}}"
if [ -z "$BASE" ]; then
	if [ "${GITHUB_ACTIONS:-}" = "true" ] || [ "${CI:-}" = "true" ]; then
		BASE="http://localhost:8080"
	else
		echo "ERROR: no base URL set. Export PLAYWRIGHT_BASE_URL or BASE_URL." >&2
		echo "       Refusing to default to http://localhost:8080 outside CI —" >&2
		echo "       that is the SHARED dev container and this script writes to it." >&2
		exit 1
	fi
fi
BASE="${BASE%/}"

USER_NAME="${ADMIN_USER:-${NC_ADMIN_USER:-admin}}"
USER_PASS="${ADMIN_PASSWORD:-${NC_ADMIN_PASS:-admin}}"

echo "[ci-seed] target: ${BASE}"

# ── 1. Import the OpenCatalogi configuration ─────────────────────────────────
# `settings#manualImport` is admin-only (no @NoAdminRequired) and
# @NoCSRFRequired, so basic auth is sufficient. `force` is compared with `===
# true`, so it must arrive as a JSON boolean — a form-encoded "true" is the
# string "true" and would be ignored, silently giving us the version-guarded
# path this script exists to bypass.
IMPORT_URL="${BASE}/index.php/apps/opencatalogi/api/settings/import"
echo "[ci-seed] POST ${IMPORT_URL} (force: true)"

IMPORT_BODY="$(mktemp)"
IMPORT_CODE="$(
	curl -sS -o "$IMPORT_BODY" -w '%{http_code}' \
		-u "${USER_NAME}:${USER_PASS}" \
		-X POST \
		-H 'Content-Type: application/json' \
		-H 'OCS-APIRequest: true' \
		--data '{"force":true}' \
		"$IMPORT_URL" || echo 000
)"

echo "[ci-seed] import HTTP ${IMPORT_CODE}"
head -c 2000 "$IMPORT_BODY"; echo

if [ "$IMPORT_CODE" != "200" ]; then
	echo "::error::OpenCatalogi configuration import failed (HTTP ${IMPORT_CODE}). The e2e suite cannot seed catalogs or publications without it."
	exit 1
fi

# ── 2. Verify the register and schemas are actually there ────────────────────
# The import reporting success is not the same as the register existing —
# verify against OpenRegister directly, using the same slugs the e2e fixtures
# resolve by (tests/e2e/workflows/_fixtures.ts).
verify() {
	python3 - "$1" "$2" <<'PY'
import json, sys
path, kind = sys.argv[1], sys.argv[2]
required = {
    'registers': ['publication'],
    'schemas': ['publication', 'catalog', 'usageCounter'],
}[kind]
with open(path) as fh:
    raw = fh.read()
try:
    body = json.loads(raw)
except json.JSONDecodeError:
    print(f'::error::{kind} endpoint did not return JSON. First 500 bytes:')
    print(raw[:500])
    sys.exit(1)
items = body if isinstance(body, list) else body.get('results', [])
slugs = {i.get('slug') for i in items if isinstance(i, dict)}
missing = [s for s in required if s not in slugs]

# A PAGE IS NOT THE SET. This asked for one page and treated it as everything,
# which is true on a CI instance running one app and false on any instance
# running the fleet. Measured: 1,876 schemas on an instance with 19 apps
# installed, a page of 1,000, and this reporting `publication`, `catalog` and
# `usageCounter` missing while all three sat in the database. A verification
# step that fails on a healthy instance is worse than no verification, because
# the next person learns to ignore it.
#
# So distinguish "not there" from "not on this page" and say which.
total = None
if isinstance(body, dict):
    total = body.get('total')
truncated = (total is not None and isinstance(total, int) and total > len(items))

print(f'[ci-seed] {kind}: {len(items)} returned'
      + (f' of {total} total' if total is not None else ''))
if missing and truncated:
    print(f'::error::OpenCatalogi {kind} not found in the FIRST PAGE: {missing}')
    print(f'::error::The endpoint reports {total} {kind} and returned {len(items)}, so this'
          ' says nothing about whether they exist. Raise the page size in ci-seed.sh.')
    sys.exit(1)
if missing:
    print(f'[ci-seed] {kind} present: {sorted(s for s in slugs if s)}')
    print(f'::error::OpenCatalogi {kind} missing after import: {missing}')
    sys.exit(1)
print(f'[ci-seed] {kind} OK ({len(required)} required slugs present)')
PY
}

REG_BODY="$(mktemp)"
curl -sS -u "${USER_NAME}:${USER_PASS}" -H 'OCS-APIRequest: true' \
	"${BASE}/index.php/apps/openregister/api/registers?_limit=300" -o "$REG_BODY"
verify "$REG_BODY" registers

SCH_BODY="$(mktemp)"
curl -sS -u "${USER_NAME}:${USER_PASS}" -H 'OCS-APIRequest: true' \
	"${BASE}/index.php/apps/openregister/api/schemas?_limit=10000" -o "$SCH_BODY"
verify "$SCH_BODY" schemas

echo "[ci-seed] OpenCatalogi register + schemas provisioned."

# API-only mode (the Newman job): no frontend is built there, and the collections need only the register.
# So the setup wizard, the warm-up and the bundle gate below are skipped.
if [ "${CI_SEED_API_ONLY:-}" = "1" ]; then
	echo "[ci-seed] CI_SEED_API_ONLY=1: register verified, skipping setup, warm-up and bundle gate."

	# ── 2a. Feature catalogs the Newman collections name ──────────────────────
	# Without these, diwoo-tooi-vocabulary-binding, ooapi-catalog-publication and
	# structured-data-discoverability only ever reach their 400/404 paths:
	#   - `woo-besluiten`  hasWooSitemap: the DIWOO sitemap and its validator answer 200;
	#   - `hva-onderwijs`  hasOoapi: the OOAPI v5 lists answer 200 for the allow-listed
	#                      admin and the directory advertises its ooapiEndpoint;
	#   - `open-data`      the slug structured-data-discoverability names for SDD-003;
	#   - one published publication in their shared scope, for SDD-001.
	# The publication has no document: a clean instance refuses uploads without a
	# working virus scanner, so it is published with `confirmNoDocuments`. It is not
	# a Woo publication (wooCategory unset), because a Woo one needs a publisher
	# with a TOOI identifier, which a clean instance has none of.
	# Idempotent: an existing slug or a published seed publication is left alone.
	python3 - "$BASE" "$USER_NAME" "$USER_PASS" <<'PY'
import base64, json, sys, urllib.error, urllib.parse, urllib.request

base, user, password = sys.argv[1], sys.argv[2], sys.argv[3]
auth = 'Basic ' + base64.b64encode(f'{user}:{password}'.encode()).decode()
objects = f'{base}/index.php/apps/openregister/api/objects/publication'


def call(method, url, body=None):
    data = None if body is None else json.dumps(body).encode()
    req = urllib.request.Request(url, data=data, method=method, headers={
        'Authorization': auth, 'OCS-APIRequest': 'true', 'Content-Type': 'application/json'})
    try:
        with urllib.request.urlopen(req) as res:
            return res.status, json.loads(res.read() or b'null')
    except urllib.error.HTTPError as err:
        return err.code, err.read()[:500]


def items(url):
    status, body = call('GET', url)
    if status != 200:
        sys.exit(f'::error::[ci-seed] GET {url} answered {status}: {body}')
    return body if isinstance(body, list) else body.get('results', [])


def by_slug(rows, slug):
    return next(r['id'] for r in rows if r.get('slug') == slug)


register = by_slug(items(f'{base}/index.php/apps/openregister/api/registers?_limit=300'), 'publication')
schema = by_slug(items(f'{base}/index.php/apps/openregister/api/schemas?_limit=10000'), 'publication')

catalogs = {
    'woo-besluiten': {'title': 'Woo besluiten', 'hasWooSitemap': True},
    'hva-onderwijs': {'title': 'HvA onderwijs', 'hasOoapi': True},
    'open-data': {'title': 'Open data'},
}
for slug, extra in catalogs.items():
    found = items(f'{objects}/catalog?slug={urllib.parse.quote(slug)}&_limit=5')
    if any(c.get('slug') == slug for c in found):
        print(f'[ci-seed] catalog {slug} present')
        continue
    body = {'slug': slug, 'summary': 'Seeded by ci-seed.sh for the Newman collections',
            'registers': [str(register)], 'schemas': [str(schema)], 'listed': True,
            'published': '2026-01-01T00:00:00+00:00', **extra}
    status, answer = call('POST', f'{objects}/catalog', body)
    if status not in (200, 201):
        sys.exit(f'::error::[ci-seed] creating catalog {slug} answered {status}: {answer}')
    print(f'[ci-seed] catalog {slug} created')

title = 'Newman seeded publication'
seeded = [p for p in items(f'{objects}/publication?title={urllib.parse.quote(title)}&_limit=20') if p.get('title') == title]
if any(p.get('status') == 'published' for p in seeded):
    print('[ci-seed] published publication present')
    sys.exit(0)
if seeded:
    pub = seeded[0]['id']
else:
    status, answer = call('POST', f'{objects}/publication', {
        'title': title, 'summary': 'Seeded by ci-seed.sh',
        'description': 'A published publication without documents, for the Newman collections'})
    if status not in (200, 201):
        sys.exit(f'::error::[ci-seed] creating the publication answered {status}: {answer}')
    pub = answer['id']
# The lifecycle: draft -> in_review -> approved, then the publish move.
for state in ('in_review', 'approved'):
    status, answer = call('PATCH', f'{objects}/publication/{pub}', {'status': state})
    if status != 200:
        sys.exit(f'::error::[ci-seed] moving the publication to {state} answered {status}: {answer}')
status, answer = call('POST', f'{base}/index.php/apps/opencatalogi/api/publications/{pub}/publish', {'confirmNoDocuments': True})
if status != 200:
    sys.exit(f'::error::[ci-seed] publishing the publication answered {status}: {answer}')
print(f'[ci-seed] publication {pub} published')
PY

	echo "[ci-seed] done."
	exit 0
fi

# ── 2b. Complete first-time setup, because this script has just performed it ─
#
# 🔴 THIS IS WHAT THE BUNDLE GATE BELOW CANNOT SEE. That gate exists because a
# shell that never mounts produces "a wall of selector timeouts with a
# misleading cause" — and on 2026-08-16 exactly that happened, from a cause the
# gate is blind to: the bundle was fine and the shell still never rendered.
#
# `feat(setup): enable the first-time-setup wizard by default (ADR-042)` flipped
# `manifest.setup.enabled` to true. CnAppRoot gates the shell behind a SETUP
# PHASE and renders CnSetupWizard INSTEAD of CnAppNav until setup is complete.
# That is correct product behaviour, and a fresh CI instance is by definition
# first-run — so every UI spec began timing out on `[data-testid="cn-nav"]`
# while the API-only specs (OOAPI, openapi-document) kept passing. 86 failed,
# 21 passed, and the Playwright report's page snapshot named it outright:
# `dialog "Set up this app"` exactly where the nav should be.
#
# ⚠️ COMPLETION IS COMPUTED FROM REAL STATE, NOT FROM A FLAG. The first version
# of this block set `onboarding_completed_version` and called it done. Reading
# `SetupController::status()` shows that would not have worked:
#
#     $completed = ($registersWired && $scopeChosen && $catalogReady);
#
# and `status()` never consults that key. It is only one of two ways to satisfy
# `catalogReady`, while `default_catalog_scope` is a separate gate that nothing
# sets automatically — so the wizard would have opened anyway and the "fix"
# would have shipped, looked plausible, and changed nothing.
#
# So drive the app's OWN setup contract — the same two calls the wizard makes —
# and then GUARD ON `status().completed`, which is the value CnAppRoot actually
# reads. Asserting on the thing the code consults is the whole difference
# between this working and the first attempt.
#
# This is not muting a dialog: the register and its schemas are provisioned and
# verified above, so "setup is complete" is a true statement about the instance.
# Teaching every spec to click through seven wizard steps would be the dishonest
# fix, and would make each spec measure the wizard instead of its own subject.
SETUP_ENABLED="$(python3 - "$(dirname "$0")/../../src/manifest.json" <<'PY'
import json, sys
try:
    with open(sys.argv[1], encoding='utf-8') as fh:
        setup = json.load(fh).get('setup') or {}
except (OSError, json.JSONDecodeError):
    setup = {}
print('yes' if setup.get('enabled') is True else '')
PY
)"

setup_completed () {
	curl -sS -u "${USER_NAME}:${USER_PASS}" -H 'OCS-APIRequest: true' \
		"${BASE}/index.php/apps/opencatalogi/api/setup/status" \
		| python3 -c 'import json,sys
try:
    print("yes" if json.load(sys.stdin).get("completed") is True else "no")
except Exception:
    print("unreadable")' 2>/dev/null || echo "unreadable"
}

if [ -n "$SETUP_ENABLED" ]; then
	# Step "catalog-scope": a `choice` step persisting one whitelisted key.
	curl -sS -X POST -u "${USER_NAME}:${USER_PASS}" -H 'OCS-APIRequest: true' \
		-d 'default_catalog_scope=organisation' \
		"${BASE}/index.php/apps/opencatalogi/api/setup/config" -o /dev/null || true

	# Step "create-catalog": the privileged action. It also records
	# `onboarding_completed_version`, which is what keeps the gate closed if the
	# catalog is later removed.
	curl -sS -X POST -u "${USER_NAME}:${USER_PASS}" -H 'OCS-APIRequest: true' \
		"${BASE}/index.php/apps/opencatalogi/api/setup/action/create-first-catalog" -o /dev/null || true

	COMPLETED="$(setup_completed)"
	if [ "$COMPLETED" = "yes" ]; then
		echo "[ci-seed] first-time setup completed via the app's own contract."
	else
		# `unreadable` is deliberately a DIFFERENT value from `no`, and both
		# fail. A status endpoint that cannot be parsed tells us nothing about
		# the wizard, and treating "I could not tell" as "fine" is how a broken
		# instance reaches the specs looking healthy.
		echo "::error::First-time setup did not complete (status.completed=${COMPLETED})."
		echo "::error::CnAppRoot renders CnSetupWizard instead of the app shell while setup is"
		echo "::error::incomplete, so every UI spec will time out on [data-testid=\"cn-nav\"]"
		echo "::error::and the page snapshot will show a 'Set up this app' dialog."
		echo "::error::Check GET /index.php/apps/opencatalogi/api/setup/status — completion needs"
		echo "::error::registers wired AND default_catalog_scope set AND a catalog present."
		exit 1
	fi
else
	echo "[ci-seed] manifest declares no enabled setup wizard — nothing to complete."
fi

# ── 2c. One record of every non-public kind (REQ-WAB-002) ────────────────────
# woo-access-boundary-hardening task 2.1. `tests/e2e/public-boundary.spec.ts`
# calls every public route anonymously and fails when a response carries one of
# these records' ids or titles. It finds them by their fixed `Boundary fixture:`
# title through the admin API, so nothing has to be handed over from here.
# Idempotent: a fixture that already exists (by title) is left as it is.
#
#   publication  draft      no publicationDate
#   publication  scheduled  publicationDate a year ahead
#   publication  withdrawn  depublicationDate in the past
#   publication  archived   status archived, published in the past
#   wooAssessment, wooBatch, depublication, wooRequest (admin-only schemas)
#   a file that is not shared, on a publication that is public
#
# The publication schema has no "unlisted" property, so there is no such kind.
seed_boundary_fixture () {
	# $1 schema slug, $2 JSON body (must carry the title field named in $3)
	local schema="$1" body="$2" field="$3" title found
	title="$(printf '%s' "$body" | python3 -c "import json,sys; print(json.load(sys.stdin)['$field'])")"
	# Full-text search, then the exact field: a translatable string is stored as a
	# language map, so an exact `field=` filter never finds it and every run would
	# add another copy.
	found="$(curl -sS -G -u "${USER_NAME}:${USER_PASS}" -H 'OCS-APIRequest: true' \
		--data-urlencode "_search=${title}" --data-urlencode '_limit=50' \
		"${BASE}/index.php/apps/openregister/api/objects/publication/${schema}" \
		| FIELD="$field" TITLE="$title" python3 -c 'import json,os,sys
try:
    d=json.load(sys.stdin); rows=d.get("results", d if isinstance(d,list) else [])
    rows=[r for r in rows if r.get(os.environ["FIELD"]) == os.environ["TITLE"]]
    print((rows[0].get("id") or rows[0].get("@self",{}).get("id") or "") if rows else "")
except Exception:
    print("")' 2>/dev/null || true)"
	BOUNDARY_CREATED=0
	if [ -n "$found" ]; then
		echo "[ci-seed] boundary fixture ${schema} '${title}' -> ${found} (already there)"
		BOUNDARY_LAST_ID="$found"
		return 0
	fi
	BOUNDARY_LAST_ID="$(curl -sS -X POST -u "${USER_NAME}:${USER_PASS}" -H 'OCS-APIRequest: true' \
		-H 'Content-Type: application/json' --data "$body" \
		"${BASE}/index.php/apps/openregister/api/objects/publication/${schema}" \
		| python3 -c 'import json,sys
try:
    d=json.load(sys.stdin); print(d.get("id") or d.get("@self",{}).get("id") or "")
except Exception:
    print("")' 2>/dev/null || true)"
	if [ -z "$BOUNDARY_LAST_ID" ]; then
		echo "::error::Could not create the boundary fixture ${schema} '${title}'; public-boundary.spec.ts needs it."
		exit 1
	fi
	BOUNDARY_CREATED=1
	echo "[ci-seed] boundary fixture ${schema} '${title}' -> ${BOUNDARY_LAST_ID}"
}

# A publication starts in draft (OpenRegister refuses any other initial state), so a
# fixture that must be published or archived is walked there through the lifecycle's
# own transition route, as an editor would. Only a fixture made in this run is walked.
# $1 object id, $2 transition, $3 optional JSON `data` (the transition's inputs).
boundary_transition () {
	local id="$1" action="$2" data="${3:-{\}}" code
	code="$(curl -sS -o /dev/null -w '%{http_code}' -X POST -u "${USER_NAME}:${USER_PASS}" \
		-H 'OCS-APIRequest: true' -H 'Content-Type: application/json' \
		--data "{\"action\":\"${action}\",\"data\":${data}}" \
		"${BASE}/index.php/apps/openregister/api/objects/${id}/transition" || echo 000)"
	case "$code" in
		2??) echo "[ci-seed] boundary fixture ${id}: ${action} -> HTTP ${code}" ;;
		*)
			echo "::error::The boundary fixture ${id} could not take '${action}' (HTTP ${code}); public-boundary.spec.ts needs it."
			exit 1
			;;
	esac
}

# Draft -> submit -> approve -> publish with the given date.
# $1 object id, $2 publication date.
boundary_publish () {
	boundary_transition "$1" submit
	boundary_transition "$1" approve
	boundary_transition "$1" publish "{\"publicationDate\":\"$2\"}"
}

PAST="$(date -u -d '-30 days' +%Y-%m-%dT%H:%M:%SZ)"
LONG_PAST="$(date -u -d '-60 days' +%Y-%m-%dT%H:%M:%SZ)"
FUTURE="$(date -u -d '+365 days' +%Y-%m-%dT%H:%M:%SZ)"

seed_boundary_fixture publication '{"title":"Boundary fixture: draft publication","summary":"Not published yet."}' title
seed_boundary_fixture publication "{\"title\":\"Boundary fixture: scheduled publication\",\"publicationDate\":\"${FUTURE}\"}" title
seed_boundary_fixture publication "{\"title\":\"Boundary fixture: withdrawn publication\",\"publicationDate\":\"${LONG_PAST}\",\"depublicationDate\":\"${PAST}\"}" title
WITHDRAWN_ID="$BOUNDARY_LAST_ID"
# The archived fixture is walked through review, so it carries what the publication schema
# requires from in_review on (publication-required-at-publish: summary and description;
# OpenRegister fills organization from the admin's active organisation).
seed_boundary_fixture publication '{"title":"Boundary fixture: archived publication","summary":"Archived boundary fixture.","description":"Walked to archived by the CI seed so public-boundary.spec.ts can prove an archived publication is never public.","audience":"public"}' title
if [ "$BOUNDARY_CREATED" = 1 ]; then
	boundary_publish "$BOUNDARY_LAST_ID" "$LONG_PAST"
	boundary_transition "$BOUNDARY_LAST_ID" archive
fi
seed_boundary_fixture wooAssessment '{"documentReference":"Boundary fixture: woo assessment","assessment":"niet_openbaar"}' documentReference
seed_boundary_fixture wooBatch '{"caseReference":"Boundary fixture: woo batch","status":"in_progress"}' caseReference
seed_boundary_fixture wooRequest "{\"reference\":\"Boundary fixture: woo request\",\"receivedAt\":\"${PAST}\",\"requestedInformation\":\"Boundary fixture: what was asked\",\"status\":\"received\"}" reference
# officer-accessibility.spec.ts opens every manifest detail page on an object
# the instance holds; nothing else seeds a glossary term. A glossary term is
# public, so its title stays clear of the `Boundary fixture:` prefix the
# public-boundary check looks for.
seed_boundary_fixture glossary '{"title":"Accessibility fixture: glossary term","summary":"A term the accessibility check opens."}' title
seed_boundary_fixture publication '{"title":"Boundary fixture: public publication with a withdrawn file","summary":"Public boundary fixture with a withdrawn file.","description":"Published by the CI seed so public-boundary.spec.ts can prove a withdrawn file stays private on a public publication.","audience":"public"}' title
PUBLIC_WITH_FILE="$BOUNDARY_LAST_ID"
if [ "$BOUNDARY_CREATED" = 1 ]; then
	boundary_publish "$PUBLIC_WITH_FILE" "$LONG_PAST"
fi
seed_boundary_fixture depublication "{\"publication\":\"${WITHDRAWN_ID}\",\"reason\":\"Boundary fixture: depublication\",\"depublishedBy\":\"admin\",\"depublishedAt\":\"${PAST}\"}" reason

# OpenRegister refuses every upload with 503 until files_antivirus is enabled
# with a working scanner (no scan, no upload). A CI rig has no virus engine, so
# the rig installs files_antivirus from its release and points it at a stand-in
# executable that reads the bytes and answers clean (exit 0). This is test-rig
# only: it runs here, never in the app, and only when files_antivirus is absent.
# An instance that already has files_antivirus keeps its own scanner.
AV_VERSION="${CI_FILES_ANTIVIRUS_VERSION:-v6.5.1}"
if [ -f ./occ ] && ! php occ app:list --enabled --output=json 2>/dev/null | grep -q '"files_antivirus"'; then
	if [ ! -f apps/files_antivirus/appinfo/info.xml ]; then
		AV_TGZ="$(mktemp)"
		if ! curl -sSfL -o "$AV_TGZ" "https://github.com/nextcloud-releases/files_antivirus/releases/download/${AV_VERSION}/files_antivirus-${AV_VERSION}.tar.gz" \
			|| ! tar -xzf "$AV_TGZ" -C apps; then
			echo "::error::Could not install files_antivirus ${AV_VERSION}; OpenRegister refuses uploads without it and public-boundary.spec.ts needs a file."
			exit 1
		fi
		rm -f "$AV_TGZ"
	fi
	AV_ENGINE="$(mktemp --suffix=.sh)"
	printf '#!/bin/sh\n# CI stand-in engine: reads the upload, answers clean.\ncat >/dev/null\nexit 0\n' > "$AV_ENGINE"
	chmod 755 "$AV_ENGINE"
	# Each occ call keeps its output: under `set -e` a quiet failure here ended the
	# seed with no message (nightly 12 and 13 Dec, right after the depublication).
	for AV_ARGS in "app:enable files_antivirus" "config:app:set files_antivirus av_mode --value=executable" "config:app:set files_antivirus av_path --value=${AV_ENGINE}"; do
		# shellcheck disable=SC2086 # word splitting of the occ arguments is intended
		if ! AV_OUT="$(php occ $AV_ARGS 2>&1)"; then
			echo "::error::php occ ${AV_ARGS} failed; OpenRegister refuses uploads without files_antivirus and public-boundary.spec.ts needs a file. occ said:"
			printf '%s\n' "$AV_OUT" | head -n 20
			exit 1
		fi
	done
	echo "[ci-seed] files_antivirus ${AV_VERSION} enabled with the CI stand-in engine ${AV_ENGINE}"
fi

# The file is added unshared (`share: false`), which is how a withdrawn file
# stands: on the object, never on a public link. Re-runs see it and skip.
FILE_NAME='boundary-fixture-withdrawn-file.txt'
FILES_URL="${BASE}/index.php/apps/openregister/api/objects/publication/publication/${PUBLIC_WITH_FILE}/files"
if curl -sS -u "${USER_NAME}:${USER_PASS}" -H 'OCS-APIRequest: true' "$FILES_URL" | grep -q "$FILE_NAME"; then
	echo "[ci-seed] boundary fixture file '${FILE_NAME}' (already there)"
else
	FILE_CODE="$(curl -sS -o /dev/null -w '%{http_code}' -X POST -u "${USER_NAME}:${USER_PASS}" \
		-H 'OCS-APIRequest: true' -H 'Content-Type: application/json' \
		--data "{\"name\":\"${FILE_NAME}\",\"content\":\"Boundary fixture: withdrawn file\",\"share\":false}" \
		"$FILES_URL" || echo 000)"
	echo "[ci-seed] boundary fixture file '${FILE_NAME}' -> HTTP ${FILE_CODE}"
	case "$FILE_CODE" in
		2??) ;;
		*) echo "::error::Could not add the withdrawn file fixture; public-boundary.spec.ts needs it."; exit 1 ;;
	esac
fi

# One harvest feed, so officer-accessibility.spec.ts can open the HarvestFeed
# page (/settings/harvest/:sourceId) on a real source. It is never run: sync is
# off and it has no schedule, so no flow fires. It targets the first catalogue
# and that catalogue's first schema. Re-runs find it by its title and skip.
FEED_TITLE='Accessibility fixture: harvest feed'
FEEDS_URL="${BASE}/index.php/apps/opencatalogi/api/harvest/feeds"
if curl -sS -u "${USER_NAME}:${USER_PASS}" -H 'OCS-APIRequest: true' "$FEEDS_URL" | grep -q "$FEED_TITLE"; then
	echo "[ci-seed] accessibility fixture '${FEED_TITLE}' (already there)"
else
	FEED_BODY="$(curl -sS -u "${USER_NAME}:${USER_PASS}" -H 'OCS-APIRequest: true' \
		"${BASE}/index.php/apps/openregister/api/objects/publication/catalog?_limit=1" \
		| TITLE="$FEED_TITLE" python3 -c 'import json,os,sys
try:
    row=json.load(sys.stdin)["results"][0]
    schemas=row.get("schemas") or []
    print(json.dumps({"title":os.environ["TITLE"],"syncEnabled":False,"targetSchema":str(schemas[0]),"config":{"sourceUrl":"https://raw.githubusercontent.com/ConductionNL/opencatalogi/development/tests/fixtures/harvest/dcat-catalog.jsonld","targetCatalog":str(row["id"])}}) if schemas else "")
except Exception:
    print("")' 2>/dev/null || true)"
	if [ -z "$FEED_BODY" ]; then
		echo "::error::No catalogue with a schema to point the harvest feed fixture at; officer-accessibility.spec.ts needs one."
		exit 1
	fi
	FEED_CODE="$(curl -sS -o /dev/null -w '%{http_code}' -X POST -u "${USER_NAME}:${USER_PASS}" \
		-H 'OCS-APIRequest: true' -H 'Content-Type: application/json' \
		--data "$FEED_BODY" "$FEEDS_URL" || echo 000)"
	echo "[ci-seed] accessibility fixture '${FEED_TITLE}' -> HTTP ${FEED_CODE}"
	case "$FEED_CODE" in
		2??) ;;
		*) echo "::error::Could not add the harvest feed fixture; officer-accessibility.spec.ts needs it."; exit 1 ;;
	esac
fi

# ── 3. Warm the SPA so the first spec doesn't pay the cold start ─────────────
# The shared workflow serves Nextcloud with `php -S 0.0.0.0:8080` and does not
# set PHP_CLI_SERVER_WORKERS, so the built-in server runs ONE worker: every
# request the SPA fires on boot is serialised behind the one before it. On top
# of that the first hit pays a cold opcache and the first parse of the webpack
# bundle.
#
# The measured effect is confined to whichever spec happens to run first —
# `catalog-detail-page.spec.ts` blew its 60s test timeout waiting for
# `[data-testid="cn-index-page"]` on attempt 1 and then passed in 9.1s on
# retry, while every later spec ran in 4-7s. Nothing about the assertion was
# wrong; it was measuring server warm-up.
#
# So warm it here, in the environment-preparation step where it belongs. The
# alternative — raising that spec's timeout — would hide the cold start inside
# the assertion instead of removing it, and would keep drifting upward.
# Failures are ignored on purpose: this is a warm-up, not a gate. The real
# checks are above.
for path in \
	"/index.php/apps/opencatalogi/" \
	"/index.php/apps/opencatalogi/api/settings" \
	"/index.php/apps/opencatalogi/api/catalogi" \
	"/index.php/apps/openregister/api/registers?_limit=1"
do
	code="$(curl -sS -o /dev/null -w '%{http_code}' -u "${USER_NAME}:${USER_PASS}" \
		-H 'OCS-APIRequest: true' "${BASE}${path}" || echo 000)"
	echo "[ci-seed] warm ${path} -> ${code}"
done

# Pull the main webpack bundle once so it is in the page cache.
#
# Do NOT hardcode the URL. Nextcloud serves an app's assets from whichever apps
# directory it was installed into — `/apps/<app>/js/...` on the CI runner,
# `/custom_apps/<app>/js/...` in the docker dev images — and asking for the
# wrong one does not 404. It returns **HTTP 200 with `text/html`**: the NC error
# page, served through index.php. A status-code check therefore reports success
# while fetching a 40 KB HTML page instead of a 7 MB bundle, so the warm-up
# silently warms nothing.
#
# Read the real src out of the rendered app page instead, and verify the
# response is actually JavaScript.
APP_HTML="$(mktemp)"
curl -sS -u "${USER_NAME}:${USER_PASS}" -H 'OCS-APIRequest: true' \
	"${BASE}/index.php/apps/opencatalogi/" -o "$APP_HTML" || true

# `|| true` is load-bearing: grep exits 1 when it matches nothing, and under
# `set -euo pipefail` that aborts the script right here — so the case the gate
# below exists to explain (no bundle) would die with a bare non-zero exit and
# none of the diagnosis. Let it fall through to the gate instead.
BUNDLE_SRC="$(grep -oE 'src="[^"]*opencatalogi-main[^"]*"' "$APP_HTML" \
	| head -1 | sed 's/^src="//; s/"$//' || true)"

if [ -n "$BUNDLE_SRC" ]; then
	BUNDLE_INFO="$(curl -sS -o /dev/null \
		-w '%{http_code} %{content_type} %{size_download}' \
		-u "${USER_NAME}:${USER_PASS}" "${BASE}${BUNDLE_SRC}" || echo '000 - 0')"
	echo "[ci-seed] warm bundle ${BUNDLE_SRC} -> ${BUNDLE_INFO}"
else
	echo "[ci-seed] could not locate the bundle src in the rendered app page."
	BUNDLE_INFO=""
fi

# On CI this is a GATE, not a warm-up.
#
# The single most likely way this job "succeeds" dishonestly is by passing
# without ever loading the app — and the environment hides it well: when the
# bundle is absent, Nextcloud does not 404. It serves its HTML error page with
# **HTTP 200 and Content-Type text/html**, so `npm run build` producing nothing
# looks, to every status-code check in the pipeline, exactly like success.
#
# Verified against a live instance: with the bundle moved aside, the asset URL
# still returned `200 text/html` (40 KB) — while 10 of 10 UI specs failed.
# The specs are the honest signal; this check just makes the cause loud and
# immediate instead of arriving as a wall of selector timeouts.
if [ "${GITHUB_ACTIONS:-}" = "true" ] || [ "${CI:-}" = "true" ]; then
	case "$BUNDLE_INFO" in
		*javascript*)
			echo "[ci-seed] bundle verified as JavaScript."
			;;
		*)
			echo "::error::The OpenCatalogi frontend bundle did not serve as JavaScript (got: ${BUNDLE_INFO:-<not found>})."
			echo "::error::The SPA cannot mount, so every UI spec would fail on a selector timeout with a misleading cause."
			echo "::error::Check the 'Build app frontend' step — a missing bundle returns HTTP 200 text/html, not 404."
			exit 1
			;;
	esac
fi

# ── Fill the TOOI value lists once, as the first cron run would ─────────────
# The 18 Woo information categories, the documenthandelingen, documentsoorten and
# talen are read from OpenRegister's vocabulary register, and the daily
# TooiSchemeRefresh job is what downloads them into it. On a fresh instance that
# job has not run yet: the category list then holds one member instead of 18 and
# woo-category, value-lists and value-list-curation fail on an empty list, not on
# what they test. Measured live 29 Nov 2026 (NC 34 + MariaDB): 1 member before the
# job ran, 18 after, and those specs green once it had.
#
# Runs the job through occ (this script's cwd is the server root). Tolerant: a rig
# without a local occ, or a source host the network refuses, only warns.
TOOI_JOB_CLASS='OCA\OpenCatalogi\BackgroundJob\TooiSchemeRefresh'
# The lookup must not end the script: under `set -euo pipefail` a failing occ
# (for one, "Console has to be executed with the user that owns the file
# config/config.php" on a rig where the seed runs as another user) fails the
# assignment, and errexit then stopped the seed silently after the bundle check,
# so Playwright never ran (Code Quality on development, 1 Dec 2026, run
# 46567372674: "Seed command failed with exit 1" with no message after
# "bundle verified as JavaScript.").
if [ -f ./occ ]; then
	TOOI_LIST_ERR="$(mktemp)"
	TOOI_LIST_JSON="$(php occ background-job:list --class="$TOOI_JOB_CLASS" --output=json 2>"$TOOI_LIST_ERR")" || {
		echo "::warning::occ background-job:list failed: $(head -c 300 "$TOOI_LIST_ERR") ${TOOI_LIST_JSON:0:300}"
		TOOI_LIST_JSON=''
	}
	rm -f "$TOOI_LIST_ERR"
	TOOI_JOB_ID="$(printf '%s' "$TOOI_LIST_JSON" \
		| php -r '$j = json_decode(stream_get_contents(STDIN), true); echo is_array($j) && isset($j[0]["id"]) ? $j[0]["id"] : "";' || true)"
	if [ -n "$TOOI_JOB_ID" ]; then
		if php occ background-job:execute --force-execute "$TOOI_JOB_ID" >/dev/null 2>&1; then
			echo "[ci-seed] TooiSchemeRefresh ran (job ${TOOI_JOB_ID})."
		else
			echo "::warning::TooiSchemeRefresh (job ${TOOI_JOB_ID}) failed; the Woo category specs will read an empty value list."
		fi
	else
		echo "::warning::No TooiSchemeRefresh job is registered; the Woo category specs will read an empty value list."
	fi
else
	echo "::warning::No ./occ in $(pwd); TooiSchemeRefresh not run, so the Woo category specs depend on cron having run it."
fi

# ── Give the suite's one admin room for its notifications ───────────────────
# OpenRegister limits notifications to 10 per recipient per minute (a shared
# per-recipient token bucket, refilled one per 60 s), and the limiter only
# runs where Nextcloud has a distributed cache. The suite signs in as ONE
# admin who imports, publishes and is named on almost everything, so on a rig
# with Redis the admin's budget runs out within minutes and the notifications
# that data-file-import-failure-alert and woo-national-output-assurance wait
# for are dropped ("[NotificationRateLimiter] dropped rule=table-import-failed
# recipient=admin by the shared per-recipient budget bucket=10"). Measured
# live 30 Nov 2026 (NC 34 + MariaDB + Redis): green twice, then red on every
# repeat; green again with the limiter off and nothing else changed. Without a
# distributed cache the limiter fails open, which is why the php -S CI job never
# saw it. This raises the default bucket on the test rig only; the limiter
# itself stays on. Tolerant: a rig without a local occ only warns.
# The refill goes to one token per second as well: a bucket the admin already
# drained (an earlier run, the seed's own imports) keeps its empty state in the
# distributed cache, and a bigger size alone does not fill it, so at one token
# per 60 s the next table-import-failed notification was still held
# ('rate-limited' in openregister_notification_history; live 30 Nov 2026,
# NC 34 + MariaDB + Redis, red 2/2 alone, green 2/2 with the faster refill).
if [ -f ./occ ]; then
	if php occ config:app:set openregister notification_rate_limit_default_bucket_size --value=10000 --type=integer >/dev/null 2>&1 \
		&& php occ config:app:set openregister notification_rate_limit_default_refill_seconds --value=1 --type=integer >/dev/null 2>&1; then
		echo "[ci-seed] OpenRegister notification budget per recipient raised to 10000 for the suite, refilled one per second."
	else
		echo "::warning::Could not raise OpenRegister's notification budget; notification specs may lose messages on a rig with a distributed cache."
	fi
else
	echo "::warning::No ./occ in $(pwd); OpenRegister's notification budget left at its default."
fi

# ── Settle the demo-data decision ────────────────────────────────────────────
# 🔴 OR THE SETUP WIZARD MASKS EVERY CLICK. ADR-111 added an OPTIONAL
# `demo-data` step, and CnAppRoot opens the non-gating wizard as a full modal
# mask while ANY optional step that is not info/summary is reported not-done —
# in every fresh browser context, so once per spec.
#
# Measured on shillinq's development at 38931fc65: 58 specs failed, every one a
# 60s timeout whose call log reads "locator resolved to <button ...> -
# attempting click action". The element was found; the click never landed.
#
# SKIPPED, not installed: recording the decision is what closes the wizard.
# Installing would push the app's whole demo dataset into every list the suite
# asserts on. `demo-data-setup-step.spec.ts` exercises the install deliberately.
#
# Tolerant on purpose: an app whose wizard has no demo-data step answers 400
# here, and that is not a seeding failure.
DEMO_CODE="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 300 \
	-u "${USER_NAME}:${USER_PASS}" -X POST \
	-H 'Content-Type: application/json' -H 'OCS-APIRequest: true' --data '{}' \
	"${BASE}/index.php/apps/opencatalogi/api/setup/action/skip-demo-data" || echo 000)"
echo "[ci-seed] POST setup/action/skip-demo-data -> HTTP ${DEMO_CODE}"
if [ "$DEMO_CODE" != "200" ]; then
	echo "::warning::skip-demo-data returned HTTP ${DEMO_CODE}; if this app declares a demo-data step, the setup wizard will cover the SPA in every spec."
fi

echo "[ci-seed] done."
