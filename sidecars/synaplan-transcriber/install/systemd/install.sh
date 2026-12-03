#!/usr/bin/env bash
# Installs Synaplan's subtitles service without Docker, as a systemd service.
#
#   sudo OPENTALK_CONTROLLER_URL=https://controller.opentalk.example.com \
#        OPENTALK_SERVICE_KEY='controller:<one of its service_api_keys>' \
#        install/systemd/install.sh opentalk --from synaplan-setup.txt
#
# synaplan-setup.txt is the text Synaplan's administrator copied for you
# (Admin → Meeting notes); its SYNAPLAN_URL and SYNAPLAN_TRANSCRIBER_SECRET
# are read. For Jitsi installed from packages, use
# install/debian-jitsi-meet/install.sh: it runs this script.
#
# Run it from a copy of sidecars/synaplan-transcriber at the version of your
# Synaplan. Needs Node.js 22 or newer and npm. Running it again updates the
# program, restarts the services that run when the program changed, and keeps
# the settings in /etc/synaplan-transcriber/.
#
# These come from the setup text or the environment, which wins, and replace
# what the settings file holds; otherwise you fill them in afterwards:
# SYNAPLAN_URL, SYNAPLAN_TRANSCRIBER_SECRET, and for OpenTalk
# OPENTALK_CONTROLLER_URL, OPENTALK_SERVICE_KEY (id:secret) and
# OPENTALK_LIVEKIT_URL. With every value in place the service starts. For OpenTalk the script also writes
# /etc/synaplan-transcriber/opentalk-controller.toml, the section to paste
# into the controller's controller.toml.
set -euo pipefail

APP=/opt/synaplan-transcriber
ETC=/etc/synaplan-transcriber
UNIT=/etc/systemd/system/synaplan-transcriber@.service
USER_NAME=synaplan-transcriber
SOURCE=$(cd "$(dirname "$0")/../.." && pwd)
INSTANCE=${1:-}
FROM_TEXT='SYNAPLAN_URL SYNAPLAN_TRANSCRIBER_SECRET'

fail() {
  echo "install.sh: $*" >&2
  exit 1
}

case "$INSTANCE" in
  jitsi | opentalk) shift ;;
  *) fail "say which meeting app: install.sh jitsi, or install.sh opentalk" ;;
esac

# The SYNAPLAN_ lines of the setup text from Synaplan's admin page; every
# other line is skipped, and so is a value in <angle brackets>, a placeholder
# still to be sent. A name set in the environment wins.
read_setup_text() {
  local line name value
  [ -r "$1" ] || fail "cannot read $1"
  while IFS= read -r line || [ -n "$line" ]; do
    line=${line%$'\r'}
    [[ "$line" =~ ^(SYNAPLAN_[A-Z_]+)=(.*)$ ]] || continue
    name=${BASH_REMATCH[1]}
    value=${BASH_REMATCH[2]}
    [[ " $FROM_TEXT " == *" $name "* ]] || continue
    [[ "$value" == \<*\> ]] && continue
    if [ -z "${!name+x}" ]; then
      printf -v "$name" '%s' "$value"
      export "${name?}"
    fi
  done <"$1"
}

while [ $# -gt 0 ]; do
  case "$1" in
    --from)
      [ -n "${2:-}" ] || fail "--from needs the file with the setup text"
      read_setup_text "$2"
      shift
      ;;
    *) fail "unknown argument '$1': use install.sh $INSTANCE [--from synaplan-setup.txt]" ;;
  esac
  shift
done
[ "$(id -u)" = 0 ] || fail "run it as root (sudo)"
if [ ! -f "$SOURCE/src/index.js" ] || [ ! -f "$SOURCE/package-lock.json" ]; then
  fail "$SOURCE is not a copy of sidecars/synaplan-transcriber"
fi
if ! command -v node >/dev/null || ! command -v npm >/dev/null; then
  fail "Node.js 22 or newer and npm are needed (https://nodejs.org/en/download)"
fi
major=$(node -p 'process.versions.node.split(".")[0]')
[ "$major" -ge 22 ] || fail "Node.js $(node -v) is too old: 22 or newer is needed"

# 1. The program, owned by root, read by the service user. A new version is
# built next to the installed one and takes its place only when it is
# complete, so a failed npm ci leaves the running services as they were.
id "$USER_NAME" >/dev/null 2>&1 || useradd --system --no-create-home --home-dir "$APP" --shell /usr/sbin/nologin "$USER_NAME"
installed() {
  [ -d "$APP/node_modules" ] &&
    diff -rq "$SOURCE/src" "$APP/src" >/dev/null 2>&1 &&
    diff -rq "$SOURCE/prosody" "$APP/prosody" >/dev/null 2>&1 &&
    cmp -s "$SOURCE/package-lock.json" "$APP/package-lock.json"
}
UPDATED=''
if installed; then
  echo "The program in $APP is up to date."
else
  NEXT=$APP.next
  rm -rf "$NEXT"
  trap 'rm -rf "$NEXT"' EXIT
  install -d -m 0755 "$NEXT"
  cp -R "$SOURCE/src" "$SOURCE/prosody" "$SOURCE/package.json" "$SOURCE/package-lock.json" "$NEXT/"
  if ! (cd "$NEXT" && npm ci --omit=dev --no-audit --no-fund --no-update-notifier --loglevel=error); then
    fail "npm ci failed. $APP and the running services stay as they were."
  fi
  chmod -R a+rX "$NEXT"
  rm -rf "$APP.old"
  if [ -d "$APP" ]; then mv "$APP" "$APP.old"; fi
  mv "$NEXT" "$APP"
  rm -rf "$APP.old"
  trap - EXIT
  UPDATED=yes
fi

# 2. The settings, readable by the service only. An existing file is kept.
install -d -m 0750 -g "$USER_NAME" "$ETC"
env_file="$ETC/$INSTANCE.env"
synaplan_url=${SYNAPLAN_URL:-https://synaplan.example.com}
transcriber_secret=${SYNAPLAN_TRANSCRIBER_SECRET:-}
case "$synaplan_url$transcriber_secret" in
  *$'\n'*) fail "SYNAPLAN_URL and SYNAPLAN_TRANSCRIBER_SECRET are one line each" ;;
esac
# systemd reads a value in double quotes with \ " $ and ` escaped exactly as
# written, so a secret with any of these arrives as it was typed.
quoted() {
  local value=$1
  value=${value//\\/\\\\}
  value=${value//\"/\\\"}
  value=${value//\$/\\\$}
  value=${value//\`/\\\`}
  printf '"%s"' "$value"
}
synaplan_url=$(quoted "$synaplan_url")
if [ -n "$transcriber_secret" ]; then transcriber_secret=$(quoted "$transcriber_secret"); fi
opentalk_controller=${OPENTALK_CONTROLLER_URL:-https://controller.opentalk.example.com}
opentalk_service_key=${OPENTALK_SERVICE_KEY:-controller:}
opentalk_livekit=${OPENTALK_LIVEKIT_URL:-http://127.0.0.1:7880}
case "$opentalk_controller$opentalk_service_key$opentalk_livekit" in
  *$'\n'*) fail "the OPENTALK_ settings are one line each" ;;
esac
# Both meeting apps can have a service on this machine, and a Docker kit can
# hold 8095 too: a new settings file takes the first port nobody uses yet.
if [ "$INSTANCE" = jitsi ]; then other=$ETC/opentalk.env; else other=$ETC/jitsi.env; fi
port_taken() {
  if [ -f "$other" ] && sed -n 's/^TRANSCRIBER_PORT=//p' "$other" | tr -d '"' | grep -qx "$1"; then return 0; fi
  command -v ss >/dev/null 2>&1 && ss -ltn "sport = :$1" 2>/dev/null | tail -n +2 | grep -q .
}
port=8095
while [ "$port" -lt 8105 ] && port_taken "$port"; do port=$((port + 1)); done
if [ ! -f "$env_file" ]; then
  umask 077
  if [ "$INSTANCE" = jitsi ]; then
    cat >"$env_file" <<EOF
TRANSCRIBER_MODE=jitsi
# Jitsi's bridge on this machine connects here; keep it on loopback unless the bridge runs elsewhere.
TRANSCRIBER_HOST=127.0.0.1
TRANSCRIBER_PORT=$port
# Synaplan's address, as this machine reaches it.
SYNAPLAN_URL=$synaplan_url
# From Synaplan: Admin → Meeting notes → Speech → "Shared secret with the transcriber".
SYNAPLAN_TRANSCRIBER_SECRET=$transcriber_secret
# What Jicofo sends as "Authorization: Bearer ...". install/debian-jitsi-meet/install.sh reads it from here.
TRANSCRIBER_AUTH_TOKEN=$(openssl rand -hex 24)
TRANSCRIBER_LANGUAGE=auto
EOF
  else
    cat >"$env_file" <<EOF
TRANSCRIBER_MODE=opentalk
# OpenTalk's RoomServer calls /v1/init here.
TRANSCRIBER_HOST=0.0.0.0
TRANSCRIBER_PORT=$port
# Synaplan's address, as this machine reaches it.
SYNAPLAN_URL=$synaplan_url
# From Synaplan: Admin → Meeting notes → Speech → "Shared secret with the transcriber".
SYNAPLAN_TRANSCRIBER_SECRET=$transcriber_secret
# OpenTalk's controller, and one of its [http] service_api_keys as id:secret.
OPENTALK_CONTROLLER_URL=$(quoted "$opentalk_controller")
OPENTALK_SERVICE_KEY=$(quoted "$opentalk_service_key")
# LiveKit's address, as this machine reaches it.
OPENTALK_LIVEKIT_URL=$(quoted "$opentalk_livekit")
# The key OpenTalk calls this service with. The same id and secret go into the
# controller's [roomserver.modules.transcription] api_key; see opentalk-controller.toml.
OPENTALK_INIT_KEY=transcription:$(openssl rand -hex 24)
EOF
  fi
  umask 022
  echo "Wrote $env_file."
else
  echo "Kept $env_file."
fi
chown "root:$USER_NAME" "$env_file"
chmod 0640 "$env_file"

# Values given now replace their lines in an existing file.
SETTINGS_CHANGED=''
given='SYNAPLAN_URL SYNAPLAN_TRANSCRIBER_SECRET'
[ "$INSTANCE" = jitsi ] || given+=' OPENTALK_CONTROLLER_URL OPENTALK_SERVICE_KEY OPENTALK_LIVEKIT_URL'
for name in $given; do
  [ -n "${!name:-}" ] || continue
  want="$name=$(quoted "${!name}")"
  [ "$(grep "^$name=" "$env_file" | tail -n1)" != "$want" ] || continue
  if grep -q "^$name=" "$env_file"; then
    LINE=$want NAME=$name awk 'BEGIN { n = ENVIRON["NAME"] "=" } index($0, n) == 1 { print ENVIRON["LINE"]; next } { print }' "$env_file" >"$env_file.next"
    cat "$env_file.next" >"$env_file"
    rm -f "$env_file.next"
  else
    printf '%s\n' "$want" >>"$env_file"
  fi
  echo "Set $name in $env_file."
  SETTINGS_CHANGED=yes
done

# One value of the settings file, without the quotes systemd reads.
setting() {
  local value
  value=$(sed -n "s/^$1=//p" "$env_file" | tail -n1)
  value=${value#\"}
  printf '%s' "${value%\"}"
}
port=$(setting TRANSCRIBER_PORT)
port=${port:-8095}

# 3. The unit. Services that run take a new program version now.
install -m 0644 "$SOURCE/install/systemd/synaplan-transcriber@.service" "$UNIT"
SYSTEMD=''
if [ -d /run/systemd/system ]; then
  SYSTEMD=yes
  systemctl daemon-reload
  mapfile -t running < <(systemctl list-units --state=active --plain --no-legend 'synaplan-transcriber@*.service' | awk '{print $1}')
  if [ -n "$UPDATED" ] && [ "${#running[@]}" -gt 0 ]; then
    echo "Restarting ${running[*]} with the new version: subtitles in meetings that run right now stop."
    systemctl restart "${running[@]}"
  elif [ -n "$SETTINGS_CHANGED" ] && systemctl is-active --quiet "synaplan-transcriber@$INSTANCE"; then
    echo "Restarting synaplan-transcriber@$INSTANCE with the new settings."
    systemctl restart "synaplan-transcriber@$INSTANCE"
  fi
else
  echo "systemd is not running here: start the service on the real host."
fi

# 4. OpenTalk: the section for the controller, with this service's key.
if [ "$INSTANCE" = opentalk ]; then
  toml() {
    local value=${1//\\/\\\\}
    printf '%s' "${value//\"/\\\"}"
  }
  init_key=$(setting OPENTALK_INIT_KEY)
  section=$ETC/opentalk-controller.toml
  umask 077
  cat >"$section" <<EOF
# Paste this into OpenTalk's controller.toml and restart the controller. It
# goes into the controller's file even when the RoomServer runs elsewhere: the
# controller hands it to each room. One RoomServer has one transcription
# service, so replace a [roomserver.modules.transcription] that is already there.
# url is this machine as the RoomServer reaches it: 127.0.0.1 only when the
# RoomServer runs on this machine's host network, else an address of this
# machine that the RoomServer reaches.
[roomserver.modules.transcription]
url = "http://127.0.0.1:$port"
api_key = { id = "$(toml "${init_key%%:*}")", secret = "$(toml "${init_key#*:}")" }
EOF
  umask 022
fi

# 5. What is still missing. With nothing missing, the service starts.
missing=()
grep -q '^SYNAPLAN_TRANSCRIBER_SECRET=.' "$env_file" || missing+=(SYNAPLAN_TRANSCRIBER_SECRET)
if grep -q '^SYNAPLAN_URL=.*example\.com' "$env_file"; then missing+=(SYNAPLAN_URL); fi
if [ "$INSTANCE" = opentalk ]; then
  if grep -q '^OPENTALK_CONTROLLER_URL=.*example\.com' "$env_file"; then missing+=(OPENTALK_CONTROLLER_URL); fi
  if grep -Eq '^OPENTALK_SERVICE_KEY="?[^:"]*:?"?$' "$env_file"; then missing+=(OPENTALK_SERVICE_KEY); fi
fi
if [ "${#missing[@]}" -eq 0 ] && [ -n "$SYSTEMD" ]; then
  systemctl enable --quiet --now "synaplan-transcriber@$INSTANCE"
fi

# install/debian-jitsi-meet/install.sh prints its own next steps.
[ -z "${SYNAPLAN_KIT:-}" ] || exit 0
echo
if [ "${#missing[@]}" -gt 0 ]; then
  echo "Fill in ${missing[*]} in $env_file, then start the service:"
  echo "  systemctl enable --now synaplan-transcriber@$INSTANCE"
elif [ -n "$SYSTEMD" ]; then
  echo "synaplan-transcriber@$INSTANCE runs. After you change $env_file:"
  echo "  systemctl restart synaplan-transcriber@$INSTANCE"
fi
if [ "$INSTANCE" = opentalk ]; then
  echo "In OpenTalk: paste $section into the controller's controller.toml and restart the controller."
  echo "127.0.0.1 in its url works only when OpenTalk's RoomServer runs on this machine's host network."
  echo "Otherwise (another machine, or a container on a Docker network) change it to an address of"
  echo "this machine that the RoomServer reaches."
  echo "  cat $section"
fi
echo "Check the connection to Synaplan (this service listens on port $port):"
echo "  curl -s http://127.0.0.1:$port/check"
