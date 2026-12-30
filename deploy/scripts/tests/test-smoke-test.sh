#!/usr/bin/env bash
# Contract for the verdict the smoke test gives on one service. No Docker:
# `compose`, `docker` and `sleep` are replaced, and each case scripts the
# states a container goes through.

set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
# shellcheck source=../lib.sh
source "$SCRIPT_DIR/lib.sh"

fail() {
    printf '%s\n' "$*" >&2
    exit 1
}

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

# One state per line; each inspect consumes one, and the last one repeats.
STATES="$work/states"
PS_ARGUMENTS="$work/ps-arguments"
SLEEPS="$work/sleeps"
HAS_CONTAINER=1

compose() {
    printf '%s\n' "$*" >> "$PS_ARGUMENTS"
    [[ "$HAS_CONTAINER" == 1 ]] && echo "container-of-${*: -1}"
    return 0
}

docker() {
    local state
    state="$(head -n 1 "$STATES")"
    if (($(wc -l < "$STATES") > 1)); then
        tail -n +2 "$STATES" > "$STATES.next"
        mv "$STATES.next" "$STATES"
    fi
    echo "$state"
}

sleep() {
    echo "$1" >> "$SLEEPS"
}

# run <timeout> <state>... -> sets $output and $status
run() {
    local timeout="$1"
    shift
    printf '%s\n' "$@" > "$STATES"
    : > "$PS_ARGUMENTS"
    : > "$SLEEPS"
    status=0
    output="$(assert_service_healthy worker "$timeout" 2>&1)" || status=$?
}

slept() {
    wc -l < "$SLEEPS" | tr -d ' '
}

run 300 healthy
[[ "$status" == 0 && "$output" == "ok: worker" ]] || fail "a healthy service was not accepted: $output"
[[ "$(slept)" == 0 ]] || fail "a healthy service was waited for"

run 300 running
[[ "$status" == 0 ]] || fail "a running service without a healthcheck was not accepted: $output"

# The defect: the worker is created, not started, until the backend is healthy.
run 300 created created starting healthy
[[ "$status" == 0 ]] || fail "a created service was not waited for: $output"
[[ "$output" == *"worker is not started yet"* && "$output" == *"ok: worker"* ]] ||
    fail "the wait for a created service was not explained: $output"
[[ "$(slept)" == 3 ]] || fail "expected three waits for created, created, starting; got $(slept)"
grep -Fxq 'ps -a -q worker' "$PS_ARGUMENTS" ||
    fail "the container is looked up without -a, so a created one is not found: $(cat "$PS_ARGUMENTS")"

run 300 starting healthy
[[ "$status" == 0 && "$output" == *"worker is starting"* ]] || fail "a starting service was not waited for: $output"

# A wait ends: no state is waited for longer than the timeout.
run 10 created
[[ "$status" == 1 && "$output" == *"was not started after 10s"* ]] ||
    fail "a service that is never started did not fail at the timeout: $output"
[[ "$(slept)" == 2 ]] || fail "expected two waits of 5s within a 10s timeout; got $(slept)"

run 10 starting
[[ "$status" == 1 && "$output" == *"still starting after 10s"* ]] ||
    fail "a service that never turns healthy did not fail at the timeout: $output"

# Every real verdict fails at once, with the state in the message.
for state in unhealthy exited restarting dead paused; do
    run 300 "$state"
    [[ "$status" == 1 && "$output" == "worker is $state" ]] || fail "$state was not reported at once: $output"
    [[ "$(slept)" == 0 ]] || fail "$state was waited for"
done

# A service that turns unhealthy while it is waited for fails then.
run 300 created starting unhealthy
[[ "$status" == 1 && "$output" == *"worker is unhealthy" ]] || fail "unhealthy after a wait was not reported: $output"

HAS_CONTAINER=0
run 300 healthy
[[ "$status" == 1 && "$output" == "worker has no container" ]] || fail "a missing container was not reported: $output"
HAS_CONTAINER=1

# The smoke test asks through this function, for the three services whose
# start depends on another one's health.
SMOKE="$SCRIPT_DIR/smoke-test.sh"
grep -Fq 'assert_service_healthy "$1"' "$SMOKE" || fail "smoke-test.sh no longer uses assert_service_healthy"
for service in backend worker scheduler; do
    grep -Fxq "assert_healthy $service" "$SMOKE" || fail "smoke-test.sh no longer checks $service"
done
if grep -Fq 'compose ps -q' "$SMOKE"; then
    fail "smoke-test.sh looks a container up without -a again"
fi

echo "Smoke test verdict contract tests passed."
