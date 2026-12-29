#!/usr/bin/env bash
# Advisory gate for one package-lock.json. Run it in the folder that holds
# the lockfile: frontend/, or a Node sidecar.
#
# It fails on a high or critical advisory in a production dependency
# (--omit=dev). Dev tooling and lower severities do not ship, and would block
# a pull request that has no fix to offer.
#
# The npm advisory API answers 503 or times out often enough to fail a job
# before lint or tests run (run 33849302560 used all three attempts on
# registry 503s). Only that transport failure is tried again. When the last
# attempt still cannot reach the API, the gate warns and passes, so an outage
# at npm does not fail a required check. A real finding fails at once.
#
# An outage is read from npm's own lines only, and never from a run that
# brought a report: an advisory may carry "ECONNRESET" in its title.
set -u

max_attempts=3
pause="${NPM_AUDIT_RETRY_PAUSE_SECONDS:-15}"
export npm_config_fetch_retries="${npm_config_fetch_retries:-1}"
export npm_config_fetch_retry_maxtimeout="${npm_config_fetch_retry_maxtimeout:-10000}"

if [ ! -f package-lock.json ]; then
  echo "npm-audit-gate: no package-lock.json in $(pwd)" >&2
  exit 2
fi

# npm reached the advisory API and printed what it found.
has_report() {
  printf '%s\n' "$1" | grep -Eq '^# npm audit report$|^(found )?[0-9]+ ([a-z]+ )?(severity )?vulnerabilit(y|ies)'
}

is_registry_outage() {
  printf '%s\n' "$1" | grep -E '^npm (error|ERR!|warn|WARN)( |$)' \
    | grep -Eq 'audit endpoint returned an error|503 Service Unavailable|network timeout|ECONNRESET|ETIMEDOUT'
}

attempt=1
while [ "$attempt" -le "$max_attempts" ]; do
  output="$(npm audit --omit=dev --audit-level=high 2>&1)"
  status=$?
  printf '%s\n' "$output"
  if [ "$status" -eq 0 ]; then
    exit 0
  fi
  if ! has_report "$output" && is_registry_outage "$output"; then
    if [ "$attempt" -lt "$max_attempts" ]; then
      echo "npm audit registry unavailable (attempt ${attempt}/${max_attempts}), retrying..."
      sleep "$pause"
      attempt=$((attempt + 1))
      continue
    fi
    echo "::warning::npm audit registry unavailable after ${max_attempts} attempts; skipping the advisory gate for this run"
    exit 0
  fi
  exit "$status"
done
exit 1
