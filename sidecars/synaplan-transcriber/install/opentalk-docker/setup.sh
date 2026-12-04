#!/usr/bin/env bash
# Sets up Synaplan's subtitles service for OpenTalk in this folder:
#
#   OPENTALK_CONTROLLER_URL=https://controller.opentalk.example.com \
#   OPENTALK_SERVICE_KEY=controller:<one of the controller's service_api_keys> \
#     ./setup.sh synaplan-setup.txt
#
# synaplan-setup.txt is the text Synaplan's administrator copied for you
# (Admin → Meeting notes → OpenTalk → "Setup for your OpenTalk
# administrator"). Its SYNAPLAN_ lines are read; every other line is
# skipped. The same names set in the environment win, and so do
# OPENTALK_CONTROLLER_URL, OPENTALK_SERVICE_KEY, OPENTALK_LIVEKIT_URL and
# SYNAPLAN_TRANSCRIBER_PORT.
#
# It writes synaplan.env (from synaplan.env.example the first time), makes up
# the key OpenTalk calls this service with, and writes controller-section.toml:
# the part to paste into OpenTalk's controller.toml. The first time, it takes
# port 8095, or the next free one when something on this machine already
# listens there (the Jitsi kit, for one). Run it again at any time: a value
# already in synaplan.env stays unless a new one is given.
set -euo pipefail

cd "$(dirname "$0")"
ENV_FILE=synaplan.env
SECTION=controller-section.toml
FROM_TEXT='SYNAPLAN_URL SYNAPLAN_TRANSCRIBER_SECRET SYNAPLAN_TRANSCRIBER_IMAGE'
FROM_ENV="$FROM_TEXT OPENTALK_CONTROLLER_URL OPENTALK_SERVICE_KEY OPENTALK_LIVEKIT_URL SYNAPLAN_TRANSCRIBER_PORT"

fail() {
  echo "setup.sh: $*" >&2
  exit 1
}

# put() rewrites the file through a temporary copy that only its owner can
# read (mktemp makes it 0600); an interrupted run removes it.
TMP=''
trap '[ -z "$TMP" ] || rm -f -- "$TMP"' EXIT

# The SYNAPLAN_ lines of the setup text. A value in <angle brackets> is a
# placeholder the other administrator still has to send.
if [ -n "${1:-}" ]; then
  setup_text=$1
  case "$setup_text" in /*) ;; *) setup_text=$OLDPWD/$setup_text ;; esac
  [ -r "$setup_text" ] || fail "cannot read $1"
  while IFS= read -r line || [ -n "$line" ]; do
    line=${line%$'\r'}
    [[ "$line" =~ ^(SYNAPLAN_[A-Z_]+)=(.*)$ ]] || continue
    name=${BASH_REMATCH[1]}
    value=${BASH_REMATCH[2]}
    [[ " $FROM_TEXT " == *" $name "* ]] || continue
    [[ "$value" == \<*\> ]] && continue
    [ -n "${!name+x}" ] || printf -v "$name" '%s' "$value"
  done <"$setup_text"
fi

fresh=''
if [ ! -f "$ENV_FILE" ]; then
  (umask 077 && cp synaplan.env.example "$ENV_FILE")
  echo "Wrote $ENV_FILE from synaplan.env.example."
  fresh=yes
fi
chmod 0600 "$ENV_FILE"

# The value of NAME in synaplan.env (the last line wins), without quotes.
current() {
  sed -n "s/^$1=//p" "$ENV_FILE" | tail -n1 | sed -e "s/^'\(.*\)'\$/\1/" -e 's/^"\(.*\)"$/\1/'
}

# Sets NAME in synaplan.env: replaces its line, or adds one. Compose reads a
# value in single quotes as written, so a secret with $ or # arrives as typed.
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

for name in $FROM_ENV; do
  if [ -n "${!name:-}" ]; then put "$name" "${!name}"; fi
done

# A new service takes 8095, or the next port nobody on this machine listens
# on: the service runs on the host network.
listening() {
  command -v ss >/dev/null 2>&1 && ss -ltn "sport = :$1" 2>/dev/null | tail -n +2 | grep -q .
}
if [ -n "$fresh" ] && [ -z "$(current SYNAPLAN_TRANSCRIBER_PORT)" ]; then
  port=8095
  while [ "$port" -lt 8105 ] && listening "$port"; do port=$((port + 1)); done
  if [ "$port" != 8095 ]; then
    put SYNAPLAN_TRANSCRIBER_PORT "$port"
    echo "Port 8095 is in use on this machine; the service takes $port."
  fi
fi

# The key OpenTalk calls this service with, made up once.
init_key=$(current OPENTALK_INIT_KEY)
if [ -z "${init_key#*:}" ]; then
  init_key="transcription:$(openssl rand -hex 24)"
  put OPENTALK_INIT_KEY "$init_key"
  echo "Made up OPENTALK_INIT_KEY."
fi

# The section for the controller, with that key. TOML strings escape \ and ".
toml() {
  local value=${1//\\/\\\\}
  printf '%s' "${value//\"/\\\"}"
}
port=$(current SYNAPLAN_TRANSCRIBER_PORT)
port=${port:-8095}
(
  umask 077
  cat >"$SECTION" <<EOF
# Paste this into OpenTalk's controller.toml and restart the controller. It
# goes into the controller's file even when the RoomServer runs elsewhere: the
# controller hands it to each room. One RoomServer has one transcription
# service, so replace a [roomserver.modules.transcription] that is already there.
# url is this machine as the RoomServer reaches it: 127.0.0.1 when it runs here
# on the host network, else this machine's name or address.
[roomserver.modules.transcription]
url = "http://127.0.0.1:$port"
api_key = { id = "$(toml "${init_key%%:*}")", secret = "$(toml "${init_key#*:}")" }
EOF
)

missing=()
for name in SYNAPLAN_URL SYNAPLAN_TRANSCRIBER_SECRET OPENTALK_CONTROLLER_URL; do
  value=$(current "$name")
  if [ -z "$value" ] || [[ "$value" == *example.com* ]]; then missing+=("$name"); fi
done
service_key=$(current OPENTALK_SERVICE_KEY)
if [ -z "${service_key#*:}" ] || [ "$service_key" = controller:the-controller-secret ]; then missing+=(OPENTALK_SERVICE_KEY); fi

echo
if [ "${#missing[@]}" -gt 0 ]; then
  echo "Still missing in $ENV_FILE: ${missing[*]}. Fill them in there, or run ./setup.sh again"
  echo "with them in the environment, then start the service."
  echo
fi
cat <<EOF
Start the service:
  docker compose -f compose.yml --env-file $ENV_FILE up -d

In OpenTalk: paste $SECTION into the controller's controller.toml, then restart the controller.
127.0.0.1 in its url works only when OpenTalk's RoomServer runs on this machine's host network.
Otherwise (another machine, or a container on a Docker network) change it to an address of
this machine that the RoomServer reaches.
  cat $SECTION

Check the connection to Synaplan (this service listens on port $port):
  curl -s http://127.0.0.1:$port/check
EOF
