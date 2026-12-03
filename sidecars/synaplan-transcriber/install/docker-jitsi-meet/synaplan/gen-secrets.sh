#!/usr/bin/env bash
# Fills SYNASCRIBER_SECRET and SYNASCRIBER_TRANSCRIBER_TOKEN in .env when they
# are empty, like docker-jitsi-meet's gen-passwords.sh. A value already there
# stays. Run it in your docker-jitsi-meet folder.
set -euo pipefail

ENV_FILE=${1:-.env}
[ -f "$ENV_FILE" ] || { echo "No $ENV_FILE here. Run this in your docker-jitsi-meet folder." >&2; exit 1; }

secret() {
  openssl rand -hex 24
}

for name in SYNASCRIBER_SECRET SYNASCRIBER_TRANSCRIBER_TOKEN; do
  if grep -q "^${name}=..*" "$ENV_FILE"; then
    echo "$name is already set, kept."
  elif grep -q "^${name}=$" "$ENV_FILE"; then
    sed -i.bak "s|^${name}=\$|${name}=$(secret)|" "$ENV_FILE" && rm -f "$ENV_FILE.bak"
    echo "$name filled."
  else
    echo "${name}=$(secret)" >>"$ENV_FILE"
    echo "$name added."
  fi
done

echo
echo "Type SYNASCRIBER_SECRET into Synaplan: Admin → Meeting notes → Jitsi → \"Shared secret with Jitsi\"."
echo "Show it with: grep ^SYNASCRIBER_SECRET= $ENV_FILE"
