#!/usr/bin/env bash
# Connect Kilo Code to Synaplan on macOS.
set -euo pipefail
DIR="$(cd "$(dirname "$0")" && pwd)"
exec "$DIR/install.sh" "$@"
