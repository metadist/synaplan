#!/usr/bin/env bash
# Installs Synaplan's subtitles service without Docker, as a systemd service.
#
#   sudo install/systemd/install.sh jitsi      # or: opentalk
#
# Run it from a copy of sidecars/synaplan-transcriber at the version of your
# Synaplan. Needs Node.js 22 or newer and npm. Running it again updates the
# program and keeps the settings in /etc/synaplan-transcriber/.
#
# A new settings file takes SYNAPLAN_URL and SYNAPLAN_TRANSCRIBER_SECRET from
# the environment when they are set; otherwise you fill them in afterwards.
set -euo pipefail

APP=/opt/synaplan-transcriber
ETC=/etc/synaplan-transcriber
UNIT=/etc/systemd/system/synaplan-transcriber@.service
USER_NAME=synaplan-transcriber
SOURCE=$(cd "$(dirname "$0")/../.." && pwd)
INSTANCE=${1:-}

fail() {
  echo "install.sh: $*" >&2
  exit 1
}

case "$INSTANCE" in
  jitsi | opentalk) ;;
  *) fail "say which meeting app: install.sh jitsi, or install.sh opentalk" ;;
esac
[ "$(id -u)" = 0 ] || fail "run it as root (sudo)"
if [ ! -f "$SOURCE/src/index.js" ] || [ ! -f "$SOURCE/package-lock.json" ]; then
  fail "$SOURCE is not a copy of sidecars/synaplan-transcriber"
fi
if ! command -v node >/dev/null || ! command -v npm >/dev/null; then
  fail "Node.js 22 or newer and npm are needed (https://nodejs.org/en/download)"
fi
major=$(node -p 'process.versions.node.split(".")[0]')
[ "$major" -ge 22 ] || fail "Node.js $(node -v) is too old: 22 or newer is needed"

# 1. The program, owned by root, read by the service user.
id "$USER_NAME" >/dev/null 2>&1 || useradd --system --no-create-home --home-dir "$APP" --shell /usr/sbin/nologin "$USER_NAME"
install -d -m 0755 "$APP"
rm -rf "$APP/src" "$APP/prosody"
cp -R "$SOURCE/src" "$SOURCE/prosody" "$APP/"
cp "$SOURCE/package.json" "$SOURCE/package-lock.json" "$APP/"
(cd "$APP" && npm ci --omit=dev --no-audit --no-fund --no-update-notifier --loglevel=error)
chmod -R a+rX "$APP"

# 2. The settings, readable by the service only. An existing file is kept.
install -d -m 0750 -g "$USER_NAME" "$ETC"
env_file="$ETC/$INSTANCE.env"
synaplan_url=${SYNAPLAN_URL:-https://synaplan.example.com}
transcriber_secret=${SYNAPLAN_TRANSCRIBER_SECRET:-}
case "$synaplan_url$transcriber_secret" in
  *$'\n'*) fail "SYNAPLAN_URL and SYNAPLAN_TRANSCRIBER_SECRET are one line each" ;;
esac
if [ ! -f "$env_file" ]; then
  umask 077
  if [ "$INSTANCE" = jitsi ]; then
    cat >"$env_file" <<EOF
TRANSCRIBER_MODE=jitsi
# Jitsi's bridge on this machine connects here; keep it on loopback unless the bridge runs elsewhere.
TRANSCRIBER_HOST=127.0.0.1
TRANSCRIBER_PORT=8095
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
TRANSCRIBER_PORT=8095
# Synaplan's address, as this machine reaches it.
SYNAPLAN_URL=$synaplan_url
# From Synaplan: Admin → Meeting notes → Speech → "Shared secret with the transcriber".
SYNAPLAN_TRANSCRIBER_SECRET=$transcriber_secret
# OpenTalk's controller, and one of its [http] service_api_keys as id:secret.
OPENTALK_CONTROLLER_URL=https://controller.opentalk.example.com
OPENTALK_SERVICE_KEY=controller:
# LiveKit's address, as this machine reaches it.
OPENTALK_LIVEKIT_URL=http://127.0.0.1:7880
# The key OpenTalk calls this service with. The same id and secret go into the
# controller's [roomserver.modules.transcription] api_key.
OPENTALK_INIT_KEY=transcription:$(openssl rand -hex 24)
EOF
  fi
  umask 022
  echo "Wrote $env_file. Fill in what is still empty or an example, then start the service."
else
  echo "Kept $env_file."
fi
chown "root:$USER_NAME" "$env_file"
chmod 0640 "$env_file"

# 3. The unit.
install -m 0644 "$SOURCE/install/systemd/synaplan-transcriber@.service" "$UNIT"
systemctl daemon-reload 2>/dev/null || echo "systemd is not running here: start the service on the real host."

echo
echo "Next:"
echo "  edit $env_file"
echo "  systemctl enable --now synaplan-transcriber@$INSTANCE"
echo "  curl http://127.0.0.1:\$(grep ^TRANSCRIBER_PORT= $env_file | cut -d= -f2)/check"
