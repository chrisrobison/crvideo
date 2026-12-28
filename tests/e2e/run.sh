#!/usr/bin/env bash
# Browser smoke test against a throwaway database. THE DATABASE IS EMPTIED.
#   CRVIDEO_TEST_DB_DSN, CRVIDEO_TEST_DB_USER, CRVIDEO_TEST_DB_PASSWORD   (database name must end in _test)
# Needs php, ffmpeg, node and a resolvable 'playwright' package with Chromium.
set -euo pipefail
cd "$(dirname "$0")/../.."
[[ "${CRVIDEO_TEST_DB_DSN:?}" =~ dbname=[A-Za-z0-9_]+_test($|\;) ]] || { echo "Refusing: database name must end in _test" >&2; exit 1; }

port=${CRVIDEO_E2E_PORT:-8860}
work=$(mktemp -d)
export CRVIDEO_DB_DSN="$CRVIDEO_TEST_DB_DSN" CRVIDEO_DB_USER="${CRVIDEO_TEST_DB_USER:-}" CRVIDEO_DB_PASSWORD="${CRVIDEO_TEST_DB_PASSWORD:-}"
export CRVIDEO_DATA_DIR="$work/data" CRVIDEO_BASE_URL="http://127.0.0.1:$port"
server=
cleanup() { [[ -n $server ]] && kill "$server" 2>/dev/null; rm -rf "$work" cache/e2e-test.webm; }
trap cleanup EXIT

php -r '$p = new PDO(getenv("CRVIDEO_DB_DSN"), getenv("CRVIDEO_DB_USER"), getenv("CRVIDEO_DB_PASSWORD"));
  $p->exec("SET FOREIGN_KEY_CHECKS=0");
  foreach ($p->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN) as $t) { $p->exec("DROP TABLE `$t`"); }'
php server/tools/migrate.php >/dev/null
CRVIDEO_ADMIN_PASSWORD='admin password here' php server/tools/admin.php create-admin admin@example.test >/dev/null
mkdir -p cache
ffmpeg -y -loglevel error -f lavfi -i testsrc=size=640x360:rate=24 -f lavfi -i sine -t 60 -c:v libvpx -b:v 300k -c:a libvorbis cache/e2e-test.webm
PHP_CLI_SERVER_WORKERS=8 php -S "127.0.0.1:$port" router.php >"$work/server.log" 2>&1 &
server=$!
sleep 1
node tests/e2e/smoke.js "$work"
