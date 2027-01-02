#!/usr/bin/env bash
# Connect Kilo Code to Synaplan on Linux.
set -euo pipefail
DIR="$(cd "$(dirname "$0")" && pwd)"
exec "$DIR/install.sh" "$@"
