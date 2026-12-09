#!/usr/bin/env bash
# Runs the part of the local gate a change needs.
#
#   scripts/local-gate.sh ci     # make ci-local
#   scripts/local-gate.sh e2e    # make test-e2e-scope
#
# scripts/local-gate-scope.mjs decides from the changed paths. Anything that
# keeps it from deciding (no Node on the host, no git data, an error) runs
# everything.
#
# SCOPE overrides the decision for `ci`: `all`, `none`, `backend`, `frontend`
# or `backend,frontend`. It is for a copy of the checkout that has no git data
# to compare with; pass what the script printed where the git data is.
#
# CI_LOCAL_JOBS=1 runs the two sides one after the other.
set -euo pipefail

cd "$(dirname "$0")/.."
MAKE="${MAKE:-make}"

field() { printf '%s\n' "$2" | sed -n "s/^$1=//p" | head -n 1; }

scope=""
if command -v node >/dev/null 2>&1; then
  scope="$(node scripts/local-gate-scope.mjs)" || scope=""
fi

run_ci() {
  local backend=true frontend=true reason="could not classify the change; running both sides"
  if [ -n "$scope" ]; then
    backend="$(field backend "$scope")"
    frontend="$(field frontend "$scope")"
    reason="$(field reason "$scope")"
  fi
  case "${SCOPE:-auto}" in
    auto) ;;
    all) backend=true frontend=true reason="SCOPE=all" ;;
    none) backend=false frontend=false reason="SCOPE=none" ;;
    backend) backend=true frontend=false reason="SCOPE=backend" ;;
    frontend) backend=false frontend=true reason="SCOPE=frontend" ;;
    backend,frontend | frontend,backend) backend=true frontend=true reason="SCOPE=$SCOPE" ;;
    *) echo "local-gate: unknown SCOPE '$SCOPE'" >&2; exit 2 ;;
  esac
  echo "local gate: $reason"

  if command -v node >/dev/null 2>&1; then
    "$MAKE" ci-local-root
  else
    echo "local gate: no Node on this host, skipping the root tests (CI runs them)"
  fi

  if [ "$backend" = true ] && [ "$frontend" = true ] && [ "${CI_LOCAL_JOBS:-2}" != 1 ]; then
    run_both_sides
    return
  fi
  if [ "$backend" = true ]; then "$MAKE" ci-local-backend; fi
  if [ "$frontend" = true ]; then "$MAKE" ci-local-frontend; fi
}

# The two sides run in different containers, so they can run side by side.
# Each writes to its own log, printed whole when the side ends, so the output
# of one never cuts through the other's.
run_both_sides() {
  local logs backend_pid frontend_pid backend_status=0 frontend_status=0
  logs="$(mktemp -d)"
  "$MAKE" ci-local-backend >"$logs/backend.log" 2>&1 </dev/null &
  backend_pid=$!
  "$MAKE" ci-local-frontend >"$logs/frontend.log" 2>&1 </dev/null &
  frontend_pid=$!
  echo "local gate: backend and frontend side by side (CI_LOCAL_JOBS=1 for one after the other)"

  wait "$backend_pid" || backend_status=$?
  wait "$frontend_pid" || frontend_status=$?
  for side in backend frontend; do
    echo
    echo "===== $side ====="
    cat "$logs/$side.log"
  done
  rm -rf "$logs"
  echo
  echo "local gate: backend exit $backend_status, frontend exit $frontend_status"
  if [ "$backend_status" -ne 0 ] || [ "$frontend_status" -ne 0 ]; then exit 1; fi
}

run_e2e() {
  local mode=full grep="" reason="could not classify the change; running the full suite"
  if [ -n "$scope" ]; then
    mode="$(field e2e "$scope")"
    grep="$(field e2e_grep "$scope")"
    reason="$(field reason "$scope")"
  fi
  echo "local gate: $reason"
  case "$mode" in
    none) echo "local gate: nothing in this change reaches the browser; no Playwright run" ;;
    specs | targeted)
      if [ -z "$grep" ]; then "$MAKE" test-e2e; else "$MAKE" test-e2e E2E_GREP="$grep"; fi
      ;;
    *) "$MAKE" test-e2e ;;
  esac
}

case "${1:-}" in
  ci) run_ci ;;
  e2e) run_e2e ;;
  *) echo "usage: scripts/local-gate.sh ci|e2e" >&2; exit 2 ;;
esac
