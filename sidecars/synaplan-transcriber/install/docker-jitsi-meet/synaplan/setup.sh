#!/usr/bin/env bash
# Sets up Synaplan's meeting notes in docker-jitsi-meet's .env. Copy this kit
# into your docker-jitsi-meet folder as `synaplan`, then run it there:
#
#   ./synaplan/setup.sh synaplan-setup.txt
#
# synaplan-setup.txt is the text Synaplan's administrator copied for you
# (Admin → Meeting notes → Jitsi → "Setup for your Jitsi administrator"). Its
# SYNAPLAN_ lines are read; every other line is skipped. The same names set
# in the environment win. Without a file, the environment and .env are used.
#
# It adds the kit's lines to .env when they are missing, puts in the values
# it got, makes up SYNASCRIBER_SECRET and SYNASCRIBER_TRANSCRIBER_TOKEN once,
# adds synascriber to XMPP_MODULES, and prints the next steps. The first time,
# it publishes /check on port 8095, or on the next free one when something on
# this machine already listens there (the OpenTalk kit, for one). Run it again at
# any time: a value already in .env stays unless a new one is given.
set -euo pipefail

KIT=$(cd "$(dirname "$0")" && pwd)
ENV_FILE=.env
KNOWN='SYNAPLAN_URL SYNAPLAN_TRANSCRIBER_SECRET SYNAPLAN_OIDC_ISSUER SYNAPLAN_OIDC_CLIENT_ID SYNAPLAN_TRANSCRIBER_IMAGE SYNAPLAN_ALLOW_FROM'
MARK='# ---- Synaplan meeting notes (synaplan/compose.yml) ----'

fail() {
  echo "setup.sh: $*" >&2
  exit 1
}

# put() rewrites the file through a temporary copy that only its owner can
# read (mktemp makes it 0600); an interrupted run removes it.
TMP=''
trap '[ -z "$TMP" ] || rm -f -- "$TMP"' EXIT

[ -f "$ENV_FILE" ] || fail "no .env here. Run this in your docker-jitsi-meet folder."

# The SYNAPLAN_ lines of the setup text. A value in <angle brackets> is a
# placeholder the other administrator still has to send.
if [ -n "${1:-}" ]; then
  [ -r "$1" ] || fail "cannot read $1"
  while IFS= read -r line || [ -n "$line" ]; do
    line=${line%$'\r'}
    [[ "$line" =~ ^(SYNAPLAN_[A-Z_]+)=(.*)$ ]] || continue
    name=${BASH_REMATCH[1]}
    value=${BASH_REMATCH[2]}
    [[ " $KNOWN " == *" $name "* ]] || continue
    [[ "$value" == \<*\> ]] && continue
    [ -n "${!name+x}" ] || printf -v "$name" '%s' "$value"
  done <"$1"
fi

# The value of NAME in .env (the last line wins), without quotes.
current() {
  sed -n "s/^$1=//p" "$ENV_FILE" | tail -n1 | sed -e "s/^'\(.*\)'\$/\1/" -e 's/^"\(.*\)"$/\1/'
}

# Sets NAME in .env: replaces its line, or adds one. Compose reads a value in
# single quotes as written, so a secret with $ or # arrives as typed.
put() {
  local name=$1 value=$2 line
  case "$value" in
    *$'\n'* | *"'"*) fail "$name cannot hold a line break or a single quote" ;;
  esac
  if [[ "$value" =~ ^[A-Za-z0-9._~:/@+=,%-]*$ ]]; then line="$name=$value"; else line="$name='$value'"; fi
  if grep -q "^$name=" "$ENV_FILE"; then
    TMP=$(mktemp "$ENV_FILE.XXXXXX")
    LINE=$line NAME=$name awk 'BEGIN { n = ENVIRON["NAME"] "=" } index($0, n) == 1 { print ENVIRON["LINE"]; next } { print }' "$ENV_FILE" >"$TMP"
    cat "$TMP" >"$ENV_FILE"
    rm -f -- "$TMP"
    TMP=''
  else
    printf '%s\n' "$line" >>"$ENV_FILE"
  fi
}

# 1. The kit's lines, once. XMPP_MODULES is handled on its own below.
fresh=''
if ! grep -qxF "$MARK" "$ENV_FILE"; then
  { echo; grep -v '^XMPP_MODULES=' "$KIT/env.example"; } >>"$ENV_FILE"
  echo "Added the kit's lines to .env."
  fresh=yes
fi

# 2. Prosody loads the module.
modules=$(current XMPP_MODULES)
case ",$modules," in
  *,synascriber,*) ;;
  ,,) put XMPP_MODULES synascriber ;;
  *) put XMPP_MODULES "$modules,synascriber" ;;
esac

# 3. The values that came with the setup text or the environment.
for name in $KNOWN; do
  if [ -n "${!name:-}" ]; then put "$name" "${!name}"; fi
done

# 4. /check on this machine: 8095, or the next port nobody listens on yet.
listening() {
  command -v ss >/dev/null 2>&1 && ss -ltn "sport = :$1" 2>/dev/null | tail -n +2 | grep -q .
}
if [ -n "$fresh" ] && [ -z "$(current SYNAPLAN_CHECK_PORT)" ]; then
  port=8095
  while [ "$port" -lt 8105 ] && listening "$port"; do port=$((port + 1)); done
  if [ "$port" != 8095 ]; then
    put SYNAPLAN_CHECK_PORT "$port"
    echo "Port 8095 is in use on this machine; /check goes to $port."
  fi
fi

# 5. The two secrets between Jitsi's parts, made up once.
for name in SYNASCRIBER_SECRET SYNASCRIBER_TRANSCRIBER_TOKEN; do
  if [ -z "$(current "$name")" ]; then
    put "$name" "$(openssl rand -hex 24)"
    echo "Made up $name."
  fi
done

# 6. What is still missing, and what comes next.
missing=()
for name in SYNAPLAN_URL SYNAPLAN_TRANSCRIBER_SECRET SYNAPLAN_OIDC_ISSUER; do
  value=$(current "$name")
  if [ -z "$value" ] || [[ "$value" == *example.com* ]]; then missing+=("$name"); fi
done
jitsi=$(current PUBLIC_URL)
jitsi=${jitsi:-https://<your-jitsi>}
port=$(current SYNAPLAN_CHECK_PORT)

echo
if [ "${#missing[@]}" -gt 0 ]; then
  echo "Still missing in .env: ${missing[*]}. Ask Synaplan's administrator for the setup text,"
  echo "then run ./synaplan/setup.sh with it, or fill the lines in .env yourself."
  echo
fi
cat <<EOF
Start Jitsi with the kit (keep both -f files on every docker compose command):
  docker compose -f docker-compose.yml -f synaplan/compose.yml up -d

Send these to Synaplan's administrator (Admin → Meeting notes → Jitsi):
  Jitsi address:               $jitsi
  Jitsi connection (Prosody):  $jitsi
  Shared secret with Jitsi:    the output of: grep ^SYNASCRIBER_SECRET= .env | cut -d= -f2-

Check the connection to Synaplan once Jitsi runs:
  curl -s http://127.0.0.1:${port:-8095}/check
EOF
