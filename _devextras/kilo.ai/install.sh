#!/usr/bin/env bash
# Connect Kilo Code to a Synaplan install on macOS or Linux.
# Usage: ./install.sh [https://your-synaplan-host]
# Default address: SYNAPLAN_URL, else http://localhost:8000

set -euo pipefail

ADDRESS="${1:-${SYNAPLAN_URL:-http://localhost:8000}}"
ADDRESS="${ADDRESS%/}"

say() { printf '%s\n' "$*"; }
fail() { printf 'Error: %s\n' "$*" >&2; exit 1; }

need_cmd() {
  command -v "$1" >/dev/null 2>&1 || fail "$1 is required."
}

find_kilo() {
  if command -v kilo >/dev/null 2>&1; then
    command -v kilo
    return
  fi
  local candidate
  for candidate in \
    "$HOME/.local/bin/kilo" \
    "$HOME/.kilo/bin/kilo" \
    /usr/local/bin/kilo \
    /opt/homebrew/bin/kilo \
    "/Applications/Kilo.app/Contents/Resources/kilo/darwin-arm64/bin/kilo" \
    "/Applications/Kilo.app/Contents/Resources/kilo/darwin-x64/bin/kilo"
  do
    if [[ -x "$candidate" ]]; then
      printf '%s\n' "$candidate"
      return
    fi
  done
  return 1
}

install_kilo() {
  say "Kilo Code is not installed. Installing the CLI from https://kilo.ai/cli/install"
  need_cmd curl
  curl -fsSL https://kilo.ai/cli/install | bash
  hash -r
}

check_discovery() {
  local url body
  url="$ADDRESS/.well-known/opencode"
  need_cmd curl
  body="$(curl -fsSL "$url")" || fail "Could not read $url. Is Synaplan running, and is this the backend address (APP_URL)?"
  if [[ "$body" == *'<!doctype html>'* || "$body" == *'<!DOCTYPE html>'* ]]; then
    fail "$url returned a web page, not the Kilo login document. Restart the Synaplan backend so the reverse proxy passes /.well-known/opencode through, then run this script again."
  fi
  if command -v python3 >/dev/null 2>&1; then
    printf '%s' "$body" | python3 -c 'import json,sys
doc=json.load(sys.stdin)
url=str((doc.get("remote_config") or {}).get("url") or "")
sys.exit(0 if isinstance(doc.get("auth"), dict) and url.endswith("/v1/coding/config") else 1)
' || fail "$url did not return the Kilo login document."
  elif [[ "$body" != *'"auth"'* || ( "$body" != *'/v1/coding/config'* && "$body" != *'\/v1\/coding\/config'* ) ]]; then
    fail "$url did not return the Kilo login document."
  fi
}

warn_about_local_config() {
  local config="$HOME/.config/kilo/kilo.jsonc"
  if [[ -f "$config" ]] && grep -q '"provider"' "$config" && grep -q '"synaplan"' "$config"; then
    say
    say "Note: $config already names a Synaplan provider."
    say "Kilo merges that file on top of what Synaplan sends, so a short model list there hides the rest."
    say "After login, keep permissions and your own model choice in that file, and leave the model list to Synaplan."
  fi
}

need_cmd curl

KILO="$(find_kilo || true)"
if [[ -z "${KILO}" ]]; then
  install_kilo
  KILO="$(find_kilo)" || fail "Kilo Code was installed, but the kilo command is still not on PATH. Open a new terminal and run this script again."
fi

say "Using $($KILO --version 2>/dev/null || echo kilo) at $KILO"
check_discovery
warn_about_local_config

say
say "Connecting Kilo Code to $ADDRESS"
say "A browser page will ask you to allow this computer. Check that the code on the page matches the address, then press Allow."
say

"$KILO" auth login "$ADDRESS"

say
say "Kilo Code is connected. Models, context windows and prices come from Synaplan on every start."
say "The coding default is GLM 5.3 when that model is available on this install."
say
models_file="$(mktemp)"
if "$KILO" models synaplan >"$models_file" 2>/dev/null; then
  say "Models Synaplan offers:"
  sed 's/^/  /' "$models_file"
fi
rm -f "$models_file"
say
say "Next:"
say "  $(printf '%q' "$KILO")                 start in a project"
say "  /models              pick another Synaplan model"
say "  Restart Kilo Desktop, or type /reload in the editor, so the app reads the login."
if ! command -v kilo >/dev/null 2>&1; then
  say "  kilo is not on PATH in this shell. Use the command above, or open a new terminal after the CLI installer has added it."
fi
