#!/usr/bin/env bash

set -Eeuo pipefail
# shellcheck source=lib.sh
source "$(dirname "$0")/lib.sh"

# Documented as directly runnable, and every probe below is a Compose call.
ensure_deployment_secrets

assert_healthy() {
    assert_service_healthy "$1"
}

compose exec -T backend curl -fsS -o /dev/null http://localhost/api/health
printf 'ok: api health\n'
compose exec -T backend curl -fsS -o /dev/null http://localhost/
printf 'ok: web ui\n'
# `GET /` only proves the static SPA shell is served. The runtime config is the
# one API route the app fetches at boot to learn its apiBaseUrl; if it fails the
# shell still loads but the app stays blank. Probe it so a deploy misconfig here
# is caught instead of surfacing as a "white screen" for users.
compose exec -T backend curl -fsS -o /dev/null http://localhost/api/v1/config/runtime
printf 'ok: runtime config\n'

assert_healthy backend
assert_healthy worker
assert_healthy scheduler

[[ "$(compose exec -T redis redis-cli ping)" == "PONG" ]] || {
    echo "redis did not answer PING with PONG" >&2
    exit 1
}
printf 'ok: redis\n'

app_tool "curl -fsS http://qdrant:6333/readyz >/dev/null"
printf 'ok: qdrant\n'
app_tool "curl -fsS http://tika:9998/version >/dev/null"
printf 'ok: tika\n'
app_tool "curl -fsS http://centrifugo:8000/health >/dev/null"
printf 'ok: centrifugo\n'

echo "Synaplan smoke test passed."
