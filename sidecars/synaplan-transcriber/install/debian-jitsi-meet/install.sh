#!/usr/bin/env bash
# Adds Synaplan's meeting notes to Jitsi Meet installed from the Debian or
# Ubuntu packages (jitsi-meet, jitsi-meet-prosody, jicofo, nginx).
#
#   sudo install/debian-jitsi-meet/install.sh --from synaplan-setup.txt
#
#   sudo install/debian-jitsi-meet/install.sh remove
#
# synaplan-setup.txt is the text Synaplan's administrator copied for you
# (Admin → Meeting notes → Jitsi → "Setup for your Jitsi administrator"). The
# settings below can also come from the environment, which wins:
#
#   sudo SYNAPLAN_URL=https://synaplan.example.com \
#        SYNAPLAN_OIDC_ISSUER=https://id.example.com/realms/main \
#        install/debian-jitsi-meet/install.sh
#
# Run it from a copy of sidecars/synaplan-transcriber at the version of your
# Synaplan. Running it again updates the Prosody module and the subtitles
# service and keeps your settings. Every line it adds to a Jitsi file carries
# the words "synaplan meeting notes"; "remove" takes exactly those out again.
#
# Settings (environment variables; the values used are kept in
# /etc/synaplan-transcriber/jitsi-meet.conf for the next run):
#   SYNAPLAN_URL              Synaplan's address, as browsers reach it (needed)
#   SYNAPLAN_TRANSCRIBER_SECRET  Synaplan's "Shared secret with the transcriber";
#                             with it the subtitles service starts right away
#   SYNAPLAN_OIDC_ISSUER      the sign-in issuer Synaplan trusts (needed)
#   SYNAPLAN_OIDC_CLIENT_ID   the public sign-in client for Jitsi (synascriber)
#   SYNAPLAN_ALLOW_FROM       addresses that may reach /synascriber/, comma separated
#   JITSI_DOMAIN              the Jitsi host name, when this machine serves more than one
#   SYNASCRIBER_SECRET        the secret Synaplan sends to Prosody (made up when empty)
#   SYNAPLAN_TRANSCRIBER_WS   the subtitles service as Jitsi's bridge reaches it,
#                             when it does not run on this machine; then also
#                             TRANSCRIBER_AUTH_TOKEN, the token that service expects
#                             (a later run reads it back from jicofo.conf)
set -euo pipefail

MARK='synaplan meeting notes'
BEGIN=">>> $MARK (written by synaplan install.sh)"
END="<<< $MARK"
SOURCE=$(cd "$(dirname "$0")/../.." && pwd)
ETC=/etc/synaplan-transcriber
SAVED=$ETC/jitsi-meet.conf
PLUGINS=/usr/share/jitsi-meet/prosody-plugins
SNIPPET=/etc/nginx/snippets/synaplan-meeting-notes.conf
FROM_TEXT='SYNAPLAN_URL SYNAPLAN_TRANSCRIBER_SECRET SYNAPLAN_OIDC_ISSUER SYNAPLAN_OIDC_CLIENT_ID SYNAPLAN_ALLOW_FROM'

fail() {
  echo "install.sh: $*" >&2
  exit 1
}

ACTION=install
SETUP_TEXT=''
while [ $# -gt 0 ]; do
  case "$1" in
    install | remove) ACTION=$1 ;;
    --from)
      SETUP_TEXT=${2:-}
      [ -n "$SETUP_TEXT" ] || fail "--from needs the file with the setup text"
      shift
      ;;
    *) fail "unknown argument '$1': use install.sh [--from synaplan-setup.txt], or install.sh remove" ;;
  esac
  shift
done
[ "$(id -u)" = 0 ] || fail "run it as root (sudo)"

# --- Which Jitsi ------------------------------------------------------------

# Values given now win: the environment, then the setup text. The rest come
# from the last run.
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

if [ -n "$SETUP_TEXT" ]; then read_setup_text "$SETUP_TEXT"; fi
SETTINGS='SYNAPLAN_URL SYNAPLAN_OIDC_ISSUER SYNAPLAN_OIDC_CLIENT_ID SYNAPLAN_ALLOW_FROM JITSI_DOMAIN SYNAPLAN_TRANSCRIBER_WS'
if [ -f "$SAVED" ]; then
  while IFS='=' read -r name value; do
    [[ " $SETTINGS " == *" $name "* ]] || continue
    [ -n "${!name+x}" ] || printf -v "$name" '%s' "$value"
  done <"$SAVED"
fi
if [ -z "${JITSI_DOMAIN:-}" ]; then
  shopt -s nullglob
  found=(/etc/jitsi/meet/*-config.js)
  shopt -u nullglob
  [ "${#found[@]}" = 1 ] || fail "found ${#found[@]} Jitsi sites in /etc/jitsi/meet: set JITSI_DOMAIN"
  JITSI_DOMAIN=$(basename "${found[0]}" -config.js)
fi
DOMAIN=$JITSI_DOMAIN
[[ "$DOMAIN" =~ ^[A-Za-z0-9.-]{1,253}$ ]] || fail "JITSI_DOMAIN '$DOMAIN' is not a host name"

PROSODY_CFG=/etc/prosody/conf.avail/$DOMAIN.cfg.lua
JICOFO_CONF=/etc/jitsi/jicofo/jicofo.conf
CONFIG_JS=/etc/jitsi/meet/$DOMAIN-config.js
NGINX_SITE=/etc/nginx/sites-available/$DOMAIN.conf
for f in "$PROSODY_CFG" "$JICOFO_CONF" "$CONFIG_JS" "$NGINX_SITE"; do
  [ -f "$f" ] || fail "$f is missing: is this a Jitsi Meet installed from the Debian packages?"
done
[ -d "$PLUGINS" ] || fail "$PLUGINS is missing: is jitsi-meet-prosody installed?"

# --- Editing helpers ----------------------------------------------------------

# Removes our block (between the marker lines) and our single marked lines.
strip() {
  awk -v b="$BEGIN" -v e="$END" -v m="$MARK" '
    index($0, b) { skip = 1; next }
    index($0, e) { skip = 0; next }
    skip { next }
    index($0, "-- " m) || index($0, "# " m) { next }
    { print }
  ' "$1"
}

# Puts the text of file $2 into $1 when it differs, keeping owner and mode.
# The run's first copy of each file is kept (or a note that the file is new),
# so a failed check puts everything back.
WORK=$(mktemp -d)
# While EDITING is set, any failure (a check, a missing anchor, a failed
# command) puts every file this run changed back as it was.
EDITING=''
on_exit() {
  local status=$?
  if [ "$status" -ne 0 ] && [ -n "$EDITING" ]; then
    rollback
    echo "install.sh: the Jitsi files are back as they were" >&2
  fi
  rm -rf "$WORK"
}
trap on_exit EXIT
CHANGED=()
put() {
  local file=$1 next=$2 copy
  if [ -f "$file" ] && cmp -s "$next" "$file"; then
    return 0
  fi
  copy=$WORK/before.$(printf '%s' "$file" | tr '/' '_')
  if [ ! -e "$copy" ] && [ ! -e "$copy.new" ]; then
    if [ -f "$file" ]; then cp -p "$file" "$copy"; else : >"$copy.new"; fi
  fi
  [ -f "$file" ] || install -m 0644 /dev/null "$file"
  cat "$next" >"$file"
  CHANGED+=("$file")
}
rollback() {
  local file copy
  for file in "${CHANGED[@]}"; do
    copy=$WORK/before.$(printf '%s' "$file" | tr '/' '_')
    if [ -f "$copy" ]; then cat "$copy" >"$file"; elif [ -f "$copy.new" ]; then rm -f "$file"; fi
  done
}

# True when one of the files was changed by this run.
changed() {
  local f
  for f in "$@"; do
    [[ " ${CHANGED[*]} " == *" $f "* ]] && return 0
  done
  return 1
}

systemd_do() {
  if [ ! -d /run/systemd/system ]; then
    echo "systemd is not running here: run 'systemctl $*' on the real host."
    return
  fi
  systemctl "$@"
}

# --- remove -------------------------------------------------------------------

if [ "$ACTION" = remove ]; then
  EDITING=yes
  for f in "$PROSODY_CFG" "$JICOFO_CONF" "$CONFIG_JS" "$NGINX_SITE"; do
    strip "$f" >"$WORK/next"
    put "$f" "$WORK/next"
  done
  nginx -t -q || fail "nginx refuses its config without Synaplan's lines; see above"
  EDITING=''
  rm -f "$SNIPPET" "$PLUGINS/mod_synascriber.lua"
  changed "$PROSODY_CFG" && systemd_do restart prosody
  changed "$JICOFO_CONF" && systemd_do restart jicofo
  changed "$NGINX_SITE" && systemd_do reload nginx
  echo "Synaplan's meeting notes are out of Jitsi ($DOMAIN). The subtitles service stays:"
  echo "  systemctl disable --now synaplan-transcriber@jitsi"
  exit 0
fi

# --- Settings -----------------------------------------------------------------

address() {
  local name=$1 value=$2
  [[ "$value" =~ ^https?:// ]] || fail "$name must start with http:// or https:// (now: '$value')"
  [[ "$value" =~ ^[A-Za-z0-9._~:/?#@!\$\&()*+,\;=%-]+$ ]] || fail "$name contains characters an address does not have"
  printf '%s' "${value%/}"
}
secret() {
  local name=$1 value=$2
  [[ "$value" =~ ^[A-Za-z0-9._~+/=-]{16,256}$ ]] || fail "$name must be 16 to 256 letters, digits or ._~+/=-"
  printf '%s' "$value"
}

SYNAPLAN=$(address SYNAPLAN_URL "${SYNAPLAN_URL:-}")
ISSUER=$(address SYNAPLAN_OIDC_ISSUER "${SYNAPLAN_OIDC_ISSUER:-}")
CLIENT_ID=${SYNAPLAN_OIDC_CLIENT_ID:-synascriber}
[[ "$CLIENT_ID" =~ ^[A-Za-z0-9._-]{1,64}$ ]] || fail "SYNAPLAN_OIDC_CLIENT_ID may hold letters, digits, dot, dash and underscore"
ALLOW_FROM=${SYNAPLAN_ALLOW_FROM:-}
ALLOW=''
for ip in ${ALLOW_FROM//,/ }; do
  [[ "$ip" =~ ^[0-9A-Fa-f.:/]{2,64}$ ]] || fail "SYNAPLAN_ALLOW_FROM holds '$ip', which is not an address"
  ALLOW+="    allow $ip;"$'\n'
done
[ -z "$ALLOW" ] || ALLOW+="    deny all;"$'\n'

# The Prosody secret: given, else the one already in Prosody's config, else new.
PROSODY_SECRET=${SYNASCRIBER_SECRET:-}
if [ -z "$PROSODY_SECRET" ]; then
  PROSODY_SECRET=$(sed -n "s/^ *synascriber_secret = \"\\([^\"]*\\)\"; -- $MARK\$/\\1/p" "$PROSODY_CFG" | head -n1)
fi
[ -n "$PROSODY_SECRET" ] || PROSODY_SECRET=$(openssl rand -hex 24)
PROSODY_SECRET=$(secret SYNASCRIBER_SECRET "$PROSODY_SECRET")

# The token Jicofo sends, from the block an earlier run wrote into jicofo.conf.
saved_token() {
  [ -f "$JICOFO_CONF" ] || return 0
  awk -v begin="# $BEGIN" -v end="# $END" '
    index($0, begin) { inside = 1 }
    index($0, end) { inside = 0 }
    inside && match($0, /"Bearer [^"]*"/) { print substr($0, RSTART + 8, RLENGTH - 9); exit }
  ' "$JICOFO_CONF"
}

# The subtitles service: on this machine unless SYNAPLAN_TRANSCRIBER_WS says otherwise.
TRANSCRIBER_WS=${SYNAPLAN_TRANSCRIBER_WS:-}
if [ -z "$TRANSCRIBER_WS" ]; then
  SYNAPLAN_KIT=debian-jitsi-meet "$SOURCE/install/systemd/install.sh" jitsi
  env_file=$ETC/jitsi.env
  port=$(sed -n 's/^TRANSCRIBER_PORT=//p' "$env_file" | tail -n1)
  TRANSCRIBER_WS="ws://127.0.0.1:${port:-8095}"
  TOKEN=${TRANSCRIBER_AUTH_TOKEN:-$(sed -n 's/^TRANSCRIBER_AUTH_TOKEN=//p' "$env_file" | tail -n1)}
else
  ws_address='^wss?://[][A-Za-z0-9.:-]+$'
  [[ "$TRANSCRIBER_WS" =~ $ws_address ]] || fail "SYNAPLAN_TRANSCRIBER_WS must look like ws://host:8095"
  TOKEN=${TRANSCRIBER_AUTH_TOKEN:-$(saved_token)}
  [ -n "$TOKEN" ] || fail "with SYNAPLAN_TRANSCRIBER_WS, set TRANSCRIBER_AUTH_TOKEN: the token the subtitles service at $TRANSCRIBER_WS expects"
  install -d -m 0750 "$ETC"
fi
TOKEN=$(secret TRANSCRIBER_AUTH_TOKEN "$TOKEN")

umask 077
{
  echo "# Written by install/debian-jitsi-meet/install.sh; read again on its next run."
  echo "SYNAPLAN_URL=$SYNAPLAN"
  echo "SYNAPLAN_OIDC_ISSUER=$ISSUER"
  echo "SYNAPLAN_OIDC_CLIENT_ID=$CLIENT_ID"
  echo "SYNAPLAN_ALLOW_FROM=$ALLOW_FROM"
  echo "JITSI_DOMAIN=$DOMAIN"
  [ -z "${SYNAPLAN_TRANSCRIBER_WS:-}" ] || echo "SYNAPLAN_TRANSCRIBER_WS=$TRANSCRIBER_WS"
} >"$SAVED"
chmod 0600 "$SAVED"
umask 022

# --- 1. Prosody: the module, loaded on the meeting host ----------------------

EDITING=yes

MODULE=$PLUGINS/mod_synascriber.lua
put "$MODULE" "$SOURCE/prosody/mod_synascriber.lua"

strip "$PROSODY_CFG" | awk -v domain="\"$DOMAIN\"" -v muc="conference.$DOMAIN" \
  -v secret="$PROSODY_SECRET" -v m="$MARK" '
  { print }
  $1 == "VirtualHost" { inside = ($2 == domain) }
  $1 == "Component" { inside = 0 }
  inside && $1 == "VirtualHost" {
    printf "    synascriber_secret = \"%s\"; -- %s\n", secret, m
    printf "    synascriber_muc = \"%s\"; -- %s\n", muc, m
    next
  }
  inside && !done && /^[[:space:]]*modules_enabled[[:space:]]*=[[:space:]]*\{/ {
    printf "        \"synascriber\"; -- %s\n", m
    done = 1
  }
  END { if (!done) exit 3 }
' >"$WORK/next" || fail "found no modules_enabled under VirtualHost \"$DOMAIN\" in $PROSODY_CFG"
put "$PROSODY_CFG" "$WORK/next"
# The file now holds a secret: Prosody reads it, nobody else.
if chgrp prosody "$PROSODY_CFG" 2>/dev/null; then chmod 0640 "$PROSODY_CFG"; fi

# --- 2. Jicofo: the bridge streams each speaker to the subtitles service ------

{
  strip "$JICOFO_CONF"
  cat <<EOF
# $BEGIN
jicofo {
  transcription {
    url-template = "$TRANSCRIBER_WS/transcribe?sessionId={{MEETING_ID}}"
    http-headers {
      "Authorization" = "Bearer $TOKEN"
    }
  }
}
# $END
EOF
} >"$WORK/next"
put "$JICOFO_CONF" "$WORK/next"
# The file now holds the bridge's token as well as Jicofo's own password.
chmod o-rwx "$JICOFO_CONF"

# --- 3. The web page: loads the Meeting notes button from Synaplan -----------
#        Jitsi's mobile apps read config.js too and have no document.

{
  strip "$CONFIG_JS"
  cat <<EOF
// $BEGIN
;(function () {
  if (typeof document === 'undefined' || !document.head) return
  var s = document.createElement('script')
  s.src = '$SYNAPLAN/api/v1/plugins/synascriber/assets/jitsi/loader.js'
  s.setAttribute('data-synaplan', '$SYNAPLAN')
  s.setAttribute('data-issuer', '$ISSUER')
  s.setAttribute('data-client-id', '$CLIENT_ID')
  document.head.appendChild(s)
})()
// $END
EOF
} >"$WORK/next"
put "$CONFIG_JS" "$WORK/next"

# --- 4. nginx: Synaplan reaches the module at https://<jitsi>/synascriber/ ----

install -d -m 0755 "$(dirname "$SNIPPET")"
cat >"$WORK/snippet" <<EOF
# Written by synaplan install.sh. Synaplan's meeting notes call Prosody here;
# every route but /synascriber/health needs the shared secret.
location ^~ /synascriber/ {
$ALLOW    proxy_pass http://127.0.0.1:5280/synascriber/;
    proxy_http_version 1.1;
    proxy_set_header Host $DOMAIN;
    proxy_set_header X-Forwarded-For \$remote_addr;
    proxy_set_header Connection "";
}
EOF
put "$SNIPPET" "$WORK/snippet"

strip "$NGINX_SITE" | awk -v line="    include $SNIPPET; # $MARK" '
  !done && index($0, "include /etc/jitsi/meet/jaas/") { print; print line; done = 1; next }
  !done && /^[[:space:]]*location = \/config\.js/ { print line; done = 1 }
  { print }
  END { if (!done) exit 3 }
' >"$WORK/next" || fail "found no place for the /synascriber/ location in $NGINX_SITE"
put "$NGINX_SITE" "$WORK/next"

# --- Check, then restart what changed -----------------------------------------

if command -v luac >/dev/null && ! luac -p "$PROSODY_CFG"; then
  fail "Prosody's config does not parse after the change"
fi
if ! nginx -t -q; then
  fail "nginx refuses its config after the change"
fi
EDITING=''

if [ "${#CHANGED[@]}" -eq 0 ]; then
  echo "Jitsi's config was already up to date."
else
  echo "Changed: ${CHANGED[*]}"
fi
# Only what changed restarts. Prosody and Jicofo end the meetings running now.
if changed "$MODULE" "$PROSODY_CFG"; then
  echo "Restarting Prosody: meetings that run right now end."
  systemd_do restart prosody
fi
if changed "$JICOFO_CONF"; then
  systemd_do restart jicofo
fi
if changed "$SNIPPET" "$NGINX_SITE"; then
  systemd_do reload nginx
fi
# install/systemd/install.sh started the subtitles service on this machine
# once it had Synaplan's secret, and restarted it when its program changed.
STARTED=''
if [ -z "${SYNAPLAN_TRANSCRIBER_WS:-}" ] && [ -d /run/systemd/system ] && systemctl is-active --quiet synaplan-transcriber@jitsi; then
  STARTED=yes
fi

cat <<EOF

Jitsi ($DOMAIN) is ready for Synaplan's meeting notes. In Synaplan, Admin → Meeting notes → Jitsi:
  Jitsi address:                https://$DOMAIN
  Jitsi connection (Prosody):   https://$DOMAIN
  Shared secret with Jitsi:     sudo sed -n 's/.*synascriber_secret = "\\(.*\\)".*/\\1/p' $PROSODY_CFG
In the sign-in server, the public client "$CLIENT_ID" has
  redirect address:             $SYNAPLAN/api/v1/plugins/synascriber/jitsi/silent
  web origin:                   https://$DOMAIN
and its access tokens name Synaplan as audience (Keycloak: an audience mapper).
EOF
if [ -n "${SYNAPLAN_TRANSCRIBER_WS:-}" ]; then
  echo "Jicofo sends the audio to $TRANSCRIBER_WS."
elif [ -n "$STARTED" ]; then
  cat <<EOF
The subtitles service runs. Its settings are in $ETC/jitsi.env; after a change
there: systemctl restart synaplan-transcriber@jitsi. Check it:
  curl -s http://127.0.0.1:${TRANSCRIBER_WS##*:}/check
EOF
elif grep -q '^SYNAPLAN_TRANSCRIBER_SECRET=.' "$ETC/jitsi.env"; then
  cat <<EOF
Start the subtitles service (settings: $ETC/jitsi.env) and check it:
  systemctl enable --now synaplan-transcriber@jitsi
  curl -s http://127.0.0.1:${TRANSCRIBER_WS##*:}/check
EOF
else
  cat <<EOF
The subtitles service reads $ETC/jitsi.env. Put Synaplan's
"Shared secret with the transcriber" into SYNAPLAN_TRANSCRIBER_SECRET there, then:
  systemctl enable --now synaplan-transcriber@jitsi
  curl -s http://127.0.0.1:${TRANSCRIBER_WS##*:}/check
EOF
fi
