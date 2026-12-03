#!/bin/sh
# Writes Synaplan's part of the docker-jitsi-meet config. Runs as the one-shot
# service synaplan-files on every start (synaplan/compose.yml), so the Prosody
# module always comes from the subtitles image in use.
#
# Only the lines between the two marker lines are ours. Whatever else is in
# custom-jicofo.conf and custom-config.js stays as it is.
set -eu

BEGIN='>>> synaplan meeting notes (written by synaplan/files.sh)'
END='<<< synaplan meeting notes'

fail() {
  echo "synaplan-files: $*" >&2
  exit 1
}

# A value that goes into JavaScript and nginx: a plain http(s) address.
address() {
  case "$2" in
    http://* | https://*) ;;
    *) fail "$1 must start with http:// or https:// (now: '$2')" ;;
  esac
  if printf '%s' "$2" | grep -q "[^A-Za-z0-9._~:/?#@!\$&()*+,;=%-]"; then
    fail "$1 contains characters an address does not have"
  fi
  printf '%s' "${2%/}"
}

SYNAPLAN=$(address SYNAPLAN_URL "${SYNAPLAN_URL:-}")
ISSUER=$(address SYNAPLAN_OIDC_ISSUER "${SYNAPLAN_OIDC_ISSUER:-}")
BOSH=$(address XMPP_BOSH_URL_BASE "${XMPP_BOSH_URL_BASE:-http://xmpp.meet.jitsi:5280}")
CLIENT_ID=${SYNAPLAN_OIDC_CLIENT_ID:-synascriber}
DOMAIN=${XMPP_DOMAIN:-meet.jitsi}
printf '%s' "$CLIENT_ID" | grep -qx '[A-Za-z0-9._-]\{1,64\}' || fail "SYNAPLAN_OIDC_CLIENT_ID may hold letters, digits, dot, dash and underscore"
printf '%s' "$DOMAIN" | grep -qx '[A-Za-z0-9.-]\{1,253\}' || fail "XMPP_DOMAIN is not a host name"

# Gives a file we wrote the owner of its folder. docker-jitsi-meet runs as
# uid 1000 and its folders belong to that user; this service runs as root.
owned() {
  chown "$(stat -c '%u:%g' "$(dirname "$1")")" "$1"
}

# Replaces our block in $1 (comment marker $2) with the text on stdin.
managed() {
  file=$1
  mark=$2
  block=$(cat)
  mkdir -p "$(dirname "$file")"
  touch "$file"
  awk -v b="$mark $BEGIN" -v e="$mark $END" '$0 == b { skip = 1; next } $0 == e { skip = 0; next } !skip' "$file" >"$file.synaplan"
  {
    cat "$file.synaplan"
    printf '%s\n%s\n%s\n' "$mark $BEGIN" "$block" "$mark $END"
  } >"$file"
  rm -f "$file.synaplan"
  owned "$file"
}

# 1. Prosody: the module that lets Synaplan switch transcription on and off.
cp /app/prosody/mod_synascriber.lua /out/prosody-plugins-custom/mod_synascriber.lua
chmod 0644 /out/prosody-plugins-custom/mod_synascriber.lua
owned /out/prosody-plugins-custom/mod_synascriber.lua

# 2. Jicofo: the bridge streams each speaker to the subtitles service.
managed /out/jicofo/custom-jicofo.conf '#' <<'EOF'
jicofo {
  transcription {
    url-template = "ws://synaplan-transcriber:8095/transcribe?sessionId={{MEETING_ID}}"
    http-headers {
      "Authorization" = "Bearer "${?SYNASCRIBER_TRANSCRIBER_TOKEN}
    }
  }
}
EOF

# 3. The web page: loads the Meeting notes button from Synaplan. Jitsi's
#    mobile apps read config.js too and have no document: they skip this.
managed /out/web/custom-config.js '//' <<EOF
;(function () {
  if (typeof document === 'undefined' || !document.head) return
  var s = document.createElement('script')
  s.src = '$SYNAPLAN/api/v1/plugins/synascriber/assets/jitsi/loader.js'
  s.setAttribute('data-synaplan', '$SYNAPLAN')
  s.setAttribute('data-issuer', '$ISSUER')
  s.setAttribute('data-client-id', '$CLIENT_ID')
  document.head.appendChild(s)
})()
EOF

# 4. nginx: Synaplan reaches the Prosody module at https://<jitsi>/synascriber/.
#    Every route but /synascriber/health needs the shared secret.
ALLOW=''
for ip in $(printf '%s' "${SYNAPLAN_ALLOW_FROM:-}" | tr ',' ' '); do
  printf '%s' "$ip" | grep -qx '[0-9A-Fa-f.:/]\{2,64\}' || fail "SYNAPLAN_ALLOW_FROM holds '$ip', which is not an address"
  ALLOW="$ALLOW    allow $ip;
"
done
[ -z "$ALLOW" ] || ALLOW="$ALLOW    deny all;
"
mkdir -p /out/web/nginx-custom
owned /out/web/nginx-custom
cat >/out/web/nginx-custom/synaplan-meeting-notes.conf <<EOF
# Written by synaplan/files.sh. Synaplan's meeting notes call Prosody here.
location ^~ /synascriber/ {
$ALLOW    proxy_set_header Host $DOMAIN;
    proxy_set_header X-Forwarded-For \$remote_addr;
    proxy_pass $BOSH/synascriber/;
}
EOF
owned /out/web/nginx-custom/synaplan-meeting-notes.conf

echo "synaplan-files: Prosody module, Jicofo, web and nginx config written for $SYNAPLAN"
