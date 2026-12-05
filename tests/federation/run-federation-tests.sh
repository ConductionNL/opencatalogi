#!/bin/bash
# =============================================================================
# OpenCatalogi Federation Integration Tests
# =============================================================================
#
# Spins up two isolated Nextcloud instances, installs OpenRegister + OpenCatalogi
# on both, runs the Newman federation test collection, then tears everything down.
#
# Usage:
#   bash tests/federation/run-federation-tests.sh
#
# Requirements:
#   - Docker + Docker Compose v2
#   - npm (for npx newman)
#   - Ports 9081 and 9082 available
#
# =============================================================================

set -euo pipefail

# ---- Configuration ----------------------------------------------------------
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(cd "$SCRIPT_DIR/../.." && pwd)"
COMPOSE_FILE="$PROJECT_DIR/docker-compose.federation.yml"
COMPOSE_CMD="docker compose -p federation-test -f $COMPOSE_FILE"
COLLECTION="$SCRIPT_DIR/federation-tests.postman_collection.json"
BROADCAST_COLLECTION="$SCRIPT_DIR/broadcast-delivery.postman_collection.json"

NC1_URL="http://localhost:9081"
NC2_URL="http://localhost:9082"
NC2_INTERNAL="http://nc-fed-2"

NC1_CONTAINER="nc-fed-1"
NC2_CONTAINER="nc-fed-2"
DB_CONTAINER="federation-db"

ADMIN_USER="admin"
ADMIN_PASS="admin"

# Non-admin user for the LST-004/LST-005 negative-auth assertions (4.7/4.8):
# proves ListingsController::update()/destroy()'s #[AuthorizedAdminSetting]
# rejects an authenticated-but-non-admin caller with 403, over a real HTTP
# request through the AppFramework middleware boundary (e2e-verify-listings-admin-gates).
NON_ADMIN_USER="opencatalogi-federation-test-user"
NON_ADMIN_PASS="opencatalogi-federation-test-user"

MAX_WAIT=300  # Max seconds to wait for containers to be healthy
INSTALL_WAIT=30  # Seconds to wait after app install for initialization

# ---- Colors -----------------------------------------------------------------
RED='\033[0;31m'
GREEN='\033[0;32m'
BLUE='\033[0;34m'
YELLOW='\033[1;33m'
NC='\033[0m'

# ---- Helper functions -------------------------------------------------------
log()     { echo -e "${BLUE}[INFO]${NC} $1"; }
success() { echo -e "${GREEN}[PASS]${NC} $1"; }
warn()    { echo -e "${YELLOW}[WARN]${NC} $1"; }
error()   { echo -e "${RED}[FAIL]${NC} $1"; }

# ---- Cleanup (runs on exit) ------------------------------------------------
cleanup() {
    local exit_code=$?
    echo ""
    log "Tearing down federation test environment..."
    cd "$PROJECT_DIR"
    if [ "${FEDERATION_KEEP_STACK:-}" = "1" ]; then
        warn "FEDERATION_KEEP_STACK=1: the stack stays up; tear it down with: $COMPOSE_CMD down -v"
    else
        $COMPOSE_CMD down -v --remove-orphans 2>/dev/null || true
    fi

    if [ $exit_code -eq 0 ]; then
        success "Federation tests completed successfully!"
    else
        error "Federation tests failed (exit code: $exit_code)"
    fi

    exit $exit_code
}
trap cleanup EXIT

# ---- Pre-flight checks -----------------------------------------------------
log "Running pre-flight checks..."

if ! command -v docker &>/dev/null; then
    error "Docker is not installed"
    exit 1
fi

if ! docker compose version &>/dev/null; then
    error "Docker Compose v2 is not available"
    exit 1
fi

if ! command -v npx &>/dev/null; then
    error "npx is not available (install Node.js)"
    exit 1
fi

if ! [ -f "$COMPOSE_FILE" ]; then
    error "docker-compose.federation.yml not found at $COMPOSE_FILE"
    exit 1
fi

if ! [ -f "$COLLECTION" ]; then
    error "Newman collection not found at $COLLECTION"
    exit 1
fi

# Check if ports are available
for port in 9081 9082; do
    if ss -tlnp 2>/dev/null | grep -q ":$port "; then
        error "Port $port is already in use"
        exit 1
    fi
done

success "Pre-flight checks passed"

# ---- Start containers -------------------------------------------------------
echo ""
echo "============================================"
echo "  OpenCatalogi Federation Test Suite"
echo "============================================"
echo ""

log "Starting federation test environment..."
cd "$PROJECT_DIR"

# Clean up any previous run
$COMPOSE_CMD down -v --remove-orphans 2>/dev/null || true

# Start fresh
$COMPOSE_CMD up -d

# ---- Wait for database ------------------------------------------------------
log "Waiting for database to be ready..."
elapsed=0
while ! docker exec "$DB_CONTAINER" pg_isready -U nextcloud -d nc1 &>/dev/null; do
    sleep 2
    elapsed=$((elapsed + 2))
    if [ $elapsed -ge $MAX_WAIT ]; then
        error "Database did not become ready within ${MAX_WAIT}s"
        exit 1
    fi
done
success "Database ready (${elapsed}s)"

# ---- Wait for Nextcloud instances -------------------------------------------
wait_for_nextcloud() {
    local container=$1
    local url=$2
    local name=$3
    local elapsed=0

    log "Waiting for $name ($container) to be ready..."
    while true; do
        # Check if container is still running
        if ! docker ps --format '{{.Names}}' | grep -q "^${container}$"; then
            error "$name container is not running"
            docker logs "$container" 2>&1 | tail -20
            exit 1
        fi

        # Check HTTP status
        if curl -sf "$url/status.php" 2>/dev/null | grep -q '"installed":true'; then
            success "$name is ready (${elapsed}s)"
            return 0
        fi

        sleep 5
        elapsed=$((elapsed + 5))
        if [ $elapsed -ge $MAX_WAIT ]; then
            error "$name did not become ready within ${MAX_WAIT}s"
            docker logs "$container" 2>&1 | tail -30
            exit 1
        fi

        # Progress indicator every 30 seconds
        if [ $((elapsed % 30)) -eq 0 ]; then
            log "  Still waiting for $name... (${elapsed}s)"
        fi
    done
}

wait_for_nextcloud "$NC1_CONTAINER" "$NC1_URL" "Instance 1"
wait_for_nextcloud "$NC2_CONTAINER" "$NC2_URL" "Instance 2"

# ---- Install apps on both instances -----------------------------------------
install_apps() {
    local container=$1
    local name=$2

    log "Installing apps on $name..."

    # Enable OpenRegister
    if docker exec -u www-data "$container" php occ app:enable openregister 2>&1; then
        success "  OpenRegister enabled on $name"
    else
        warn "  OpenRegister may already be enabled on $name"
    fi

    # Enable OpenCatalogi
    if docker exec -u www-data "$container" php occ app:enable opencatalogi 2>&1; then
        success "  OpenCatalogi enabled on $name"
    else
        warn "  OpenCatalogi may already be enabled on $name"
    fi

    # Set trusted domain to allow cross-container requests
    docker exec -u www-data "$container" php occ config:system:set trusted_domains 1 --value="$container" 2>&1
    docker exec -u www-data "$container" php occ config:system:set trusted_domains 2 --value="nc-fed-1" 2>&1
    docker exec -u www-data "$container" php occ config:system:set trusted_domains 3 --value="nc-fed-2" 2>&1

    # Disable brute force protection for test environment
    docker exec -u www-data "$container" php occ config:system:set auth.bruteforce.protection.enabled --type=boolean --value=false 2>&1

    # Allow cross-container federation in this isolated test environment.
    # The opencatalogi/local_federation_hosts allowlist is empty by default,
    # so the SSRF guard in DirectoryService::assertSafeOutboundUrl() rejects
    # the internal docker-bridge addresses of nc-fed-1/nc-fed-2. Opting both
    # hostnames into the dev allowlist here is local-only; production keeps
    # the guard fully active.
    docker exec -u www-data "$container" php occ config:app:set opencatalogi local_federation_hosts --value="nc-fed-1,nc-fed-2" 2>&1

    # A broadcast carries this instance's own directory URL, and BroadcastService
    # refuses to send a local address (http://localhost, the image's default).
    # Advertise the container name the other instance resolves.
    docker exec -u www-data "$container" php occ config:system:set overwrite.cli.url --value="http://$container" 2>&1

    # The seeded publications are published straight from draft (Phase 2);
    # publication review is on by default and would refuse that transition.
    docker exec -u www-data "$container" php occ config:app:set opencatalogi publication_review_required --value=false 2>&1

    success "  Apps installed on $name"
}

# Provision the non-admin test user used by 4.7/4.8's negative-auth requests.
# `admin` group membership is intentionally NOT granted — the whole point of
# the assertion is that this session is authenticated but not an admin.
provision_non_admin_user() {
    local container=$1
    local name=$2

    if docker exec -u www-data -e "OC_PASS=$NON_ADMIN_PASS" "$container" php occ user:add \
        --password-from-env --display-name="OpenCatalogi Federation Test User" \
        "$NON_ADMIN_USER" 2>&1; then
        success "  Non-admin test user provisioned on $name"
    else
        warn "  Non-admin test user may already exist on $name"
    fi
}

install_apps "$NC1_CONTAINER" "Instance 1"
install_apps "$NC2_CONTAINER" "Instance 2"
provision_non_admin_user "$NC1_CONTAINER" "Instance 1"

# Restart Apache to clear OPcache and pick up any code changes
log "Restarting Apache on both instances..."
docker exec "$NC1_CONTAINER" apache2ctl graceful 2>/dev/null || true
docker exec "$NC2_CONTAINER" apache2ctl graceful 2>/dev/null || true

# Wait briefly for repair steps to complete
log "Waiting 10s for initial repair steps..."
sleep 10

# Trigger settings load to initialize schemas and registers
log "Loading OpenCatalogi settings (initializing schemas)..."
for url in "$NC1_URL" "$NC2_URL"; do
    result=$(curl -sf -u "$ADMIN_USER:$ADMIN_PASS" "$url/index.php/apps/opencatalogi/api/settings/load" 2>/dev/null || echo '{}')
    schemas=$(echo "$result" | python3 -c "import sys,json; d=json.load(sys.stdin); print(len(d.get('schemas',[])))" 2>/dev/null || echo "0")
    if [ "$schemas" -gt 0 ]; then
        success "  Loaded $schemas schemas on $url"
    else
        warn "  No schemas loaded on $url (may already exist)"
    fi
done

# Wait for schema initialization to settle
log "Waiting ${INSTALL_WAIT}s for app initialization..."
sleep "$INSTALL_WAIT"

# Verify apps are responding
log "Verifying app endpoints..."
verify_app() {
    local url=$1
    local label=$2
    if curl -sf -u "$ADMIN_USER:$ADMIN_PASS" "$url/index.php/apps/opencatalogi/api/directory" >/dev/null 2>&1; then
        success "  OpenCatalogi responding on $label"
    else
        error "  OpenCatalogi not responding on $label"
        exit 1
    fi
}
verify_app "$NC1_URL" "Instance 1"
verify_app "$NC2_URL" "Instance 2"

# ---- Run Newman tests -------------------------------------------------------
echo ""
echo "============================================"
echo "  Running Newman Federation Tests"
echo "============================================"
echo ""

npx newman run "$COLLECTION" \
    --env-var "nc1Url=$NC1_URL" \
    --env-var "nc2Url=$NC2_URL" \
    --env-var "nc2Internal=$NC2_INTERNAL" \
    --env-var "nonAdminUsername=$NON_ADMIN_USER" \
    --env-var "nonAdminPassword=$NON_ADMIN_PASS" \
    --reporters cli \
    --color on \
    --timeout-request 30000 \
    --delay-request 500 \
    && NEWMAN_EXIT=0 || NEWMAN_EXIT=$?
# Under set -e a red first collection used to end the script here, so the
# broadcast phase below never ran; the exit code is kept and reported at the end.

# ---- Phase 11: broadcast delivery through OpenRegister (FED-OR-002) ----------
# Instance 1 hands its broadcasts to OpenRegister's per-target webhook delivery
# (local_federation_delegate, which counts only on the dev allowlist), so
# OpenRegister delivers, retries and logs them. The broadcast job and the
# delivery jobs run when the rig says so, and the retry window is pulled
# forward in the database instead of waited out (2 + 4 minutes otherwise), so
# the phase stays inside the suite's time budget.
broadcast_newman() {
    npx newman run "$BROADCAST_COLLECTION" --folder "$1" \
        --env-var "nc1Url=$NC1_URL" \
        --env-var "nc2Internal=$NC2_INTERNAL" \
        --env-var "nonAdminUsername=$NON_ADMIN_USER" \
        --env-var "nonAdminPassword=$NON_ADMIN_PASS" \
        --reporters cli --color on --timeout-request 30000
}

nc1_occ() {
    docker exec -u www-data "$NC1_CONTAINER" php occ "$@"
}

# The id of the first background job of a class on Instance 1.
nc1_job_id() {
    nc1_occ background-job:list --class="$1" --output=json 2>/dev/null \
        | python3 -c "import sys,json; jobs=json.load(sys.stdin); print(jobs[0]['id'] if jobs else '')"
}

# Run every queued OpenRegister delivery job on Instance 1 by id. A cron.php
# run straight after the broadcast job skips the jobs that job just queued
# (measured 5 Dec 2026: the next cron.php picks them up), so the rig does not
# leave the first delivery to cron's ordering.
nc1_deliver() {
    local ids id
    ids=$(nc1_occ background-job:list --class='OCA\OpenRegister\BackgroundJob\WebhookDeliveryJob' --output=json 2>/dev/null \
        | python3 -c "import sys,json; print(' '.join(str(j['id']) for j in json.load(sys.stdin)))")
    for id in $ids; do
        nc1_occ background-job:execute "$id" --force-execute >/dev/null || return 1
    done
}

run_broadcast_phase() {
    log "Phase 11: broadcasts delivered, retried and dead-lettered by OpenRegister..."
    nc1_occ config:app:set opencatalogi local_federation_hosts --value="nc-fed-1,nc-fed-2" || return 1
    nc1_occ config:app:set opencatalogi local_federation_delegate --value=true || return 1

    broadcast_newman "Phase 11a: Broadcasts are handed to OpenRegister" || return 1

    local broadcast_job retry_job
    broadcast_job=$(nc1_job_id 'OCA\OpenCatalogi\BackgroundJob\Broadcast')
    retry_job=$(nc1_job_id 'OCA\OpenRegister\BackgroundJob\WebhookRetryJob')
    if [ -z "$broadcast_job" ] || [ -z "$retry_job" ]; then
        error "  Broadcast job ('$broadcast_job') or webhook retry job ('$retry_job') not registered on Instance 1"
        return 1
    fi

    nc1_occ background-job:execute "$broadcast_job" --force-execute || return 1
    nc1_deliver || return 1
    broadcast_newman "Phase 11b: First delivery" || return 1

    # Two retries (attempts 2 and 3 of the row's three): pull each scheduled retry
    # forward, then run OpenRegister's retry job.
    for attempt in 2 3; do
        docker exec "$DB_CONTAINER" psql -U nextcloud -d nc1 -c \
            "UPDATE oc_openregister_webhook_logs SET next_retry_at = NOW() - INTERVAL '1 second' WHERE success = false AND next_retry_at > NOW();" \
            || return 1
        nc1_occ background-job:execute "$retry_job" --force-execute || return 1
        log "  Retry $attempt run"
    done

    broadcast_newman "Phase 11c: Dead letter"
}

# set -e is on: the call sits in an || list, so a failing step returns its code here instead of ending the run.
BROADCAST_EXIT=0
run_broadcast_phase || BROADCAST_EXIT=$?
if [ $BROADCAST_EXIT -ne 0 ] && [ $NEWMAN_EXIT -eq 0 ]; then
    NEWMAN_EXIT=$BROADCAST_EXIT
fi

echo ""
if [ $NEWMAN_EXIT -eq 0 ]; then
    echo "============================================"
    success "All federation tests passed!"
    echo "============================================"
else
    echo "============================================"
    error "Some federation tests failed"
    echo "============================================"
fi

exit $NEWMAN_EXIT
