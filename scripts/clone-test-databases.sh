#!/bin/sh
# One database per ParaTest worker, each a copy of the prepared test database.
#
# ParaTest starts every worker with TEST_TOKEN=1..N, and
# backend/config/packages/doctrine.yaml appends that token to the database
# name in the test environment. A worker therefore opens synaplan_test1,
# synaplan_test2, ... and never shares rows, locks or a DDL statement with
# another worker.
#
# Runs INSIDE the MariaDB container, where the client tools and the root
# password already are, so no credential crosses the command line:
#
#   docker compose exec -T db sh -s -- 4 < scripts/clone-test-databases.sh
#
# The copies are dropped and rebuilt on every call. The source database is
# only read.
set -eu

count="${1:-4}"
source_db="${2:-synaplan_test}"

case "$count" in
  '' | *[!0-9]*)
    echo "clone-test-databases: worker count must be a number, got '$count'" >&2
    exit 2
    ;;
esac
case "$source_db" in
  '' | *[!A-Za-z0-9_]*)
    echo "clone-test-databases: invalid database name '$source_db'" >&2
    exit 2
    ;;
esac

root_password="${MARIADB_ROOT_PASSWORD:-${MYSQL_ROOT_PASSWORD:-}}"
app_user="${MARIADB_USER:-${MYSQL_USER:-}}"
if [ -z "$root_password" ] || [ -z "$app_user" ]; then
  echo "clone-test-databases: run this inside the MariaDB container (root password and user come from its environment)" >&2
  exit 2
fi
case "$app_user" in
  *[!A-Za-z0-9_]*)
    echo "clone-test-databases: unexpected database user name" >&2
    exit 2
    ;;
esac

# The password goes through the environment, not through argv.
export MYSQL_PWD="$root_password"

if ! mariadb -uroot -N -e "SELECT 1 FROM information_schema.schemata WHERE schema_name = '${source_db}'" | grep -q 1; then
  echo "clone-test-databases: source database '${source_db}' does not exist; prepare it first (migrations, fixtures, seed)" >&2
  exit 1
fi

clone() {
  target="${source_db}$1"
  mariadb -uroot -e "
    DROP DATABASE IF EXISTS \`${target}\`;
    CREATE DATABASE \`${target}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    GRANT ALL PRIVILEGES ON \`${target}\`.* TO '${app_user}'@'%';
  "
  mariadb-dump -uroot --single-transaction --routines --triggers "$source_db" \
    | mariadb -uroot "$target"
}

pids=""
i=1
while [ "$i" -le "$count" ]; do
  clone "$i" &
  pids="$pids $!"
  i=$((i + 1))
done

failed=0
for pid in $pids; do
  wait "$pid" || failed=1
done
if [ "$failed" -ne 0 ]; then
  echo "clone-test-databases: at least one copy failed" >&2
  exit 1
fi

echo "clone-test-databases: ${count} copies of ${source_db} ready"
