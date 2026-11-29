#!/usr/bin/env bash
set -euo pipefail

# Run with local WordPress core, an extracted MariaDB/PHP runtime and the approved ZIP.
# No remote traffic is possible in the child namespace. SQL uses a private Unix socket.
if [[ ${1:-} != --local-netns ]]; then
    exec unshare --user --map-root-user --net -- bash "$0" --local-netns "$@"
fi
shift
awk -F: 'NR > 2 { gsub(/[[:space:]]/, "", $1); if ($1 != "lo") exit 1 }' /proc/net/dev
test "$(wc -l </proc/net/route)" -le 1

core=$(realpath "${1:?Path to local WordPress core}")
deps=$(realpath "${2:?Path to extracted MariaDB and PHP dependencies}")
zip=$(realpath "${3:?Path to approved WP Seed Pixel 0.8.0 ZIP}")
repository=$(realpath "${4:?Path to the canonical local Git checkout}")
project=$(cd "$(dirname "$0")/.." && pwd)
candidate=${5:-}
test "$(sha256sum "$zip" | cut -d' ' -f1)" = a9ca63e36c2ae260c5e2c7a6c74abb32ba926d4c07a7e54c274c18ddeb25aa69

root=$(mktemp -d /tmp/pixel-managed.XXXXXXXX)
umask 077
printf 'pixel-managed-local-only\n' >"$root/sandbox.marker"
db_pid=''
cleanup() {
    if [[ -n "$db_pid" ]]; then kill "$db_pid" 2>/dev/null || :; wait "$db_pid" || :; fi
}
trap cleanup EXIT
export PIXEL_MANAGED_LAB="$root" LD_LIBRARY_PATH="$deps/usr/lib/x86_64-linux-gnu"
export TMPDIR="$root/tmp"
mkdir -p "$TMPDIR" "$root/wordpress/wp-content/plugins" "$root/data" "$root/recovery"
cp -a "$core/wp-admin" "$core/wp-includes" "$core/wp-load.php" "$core/wp-settings.php" "$core/index.php" "$root/wordpress/"
find "$core" -maxdepth 1 -type f -name 'wp-*.php' ! -name 'wp-config*' -exec cp -t "$root/wordpress" {} +
cp "$zip" "$root/official.zip"

if [[ -n "$candidate" ]]; then
    cp "$candidate" "$root/candidate.zip"
    cp "${6:?Path to the local managed manifest}" "$root/managed.json"
fi
python3 - "$root" "$project" <<'PY'
import hashlib
import json
from pathlib import Path
import sys
from zipfile import ZIP_DEFLATED, ZipFile

root, project = map(Path, sys.argv[1:])
plugin = root / "wordpress/wp-content/plugins/wp-seed-pixel"
with ZipFile(root / "official.zip") as original:
    original.extractall(plugin.parent)
if (root / "candidate.zip").exists():
    manifest = json.loads((root / "managed.json").read_text())
    assert manifest["version"] == "0.8.1"
    assert hashlib.sha256((root / "candidate.zip").read_bytes()).hexdigest() == manifest["sha256"]
    with ZipFile(root / "candidate.zip") as candidate, ZipFile(root / "future.zip", "w", ZIP_DEFLATED) as future:
        for name in candidate.namelist():
            data = candidate.read(name)
            if name == "wp-seed-pixel/wp-seed-pixel.php":
                assert data.count(b"0.8.1") == 4
                data = data.replace(b"0.8.1", b"0.8.2")
            future.writestr(name, data)
    raise SystemExit(0)
main = plugin / "wp-seed-pixel.php"
main.write_bytes(main.read_bytes().replace(b"0.8.0", b"0.7.0"))
(plugin / "includes/class-updater.php").write_bytes((project / "includes/class-updater.php").read_bytes())
with ZipFile(root / "rollback.zip", "w", ZIP_DEFLATED) as previous:
    for path in sorted(plugin.rglob("*")):
        if path.is_file():
            previous.write(path, path.relative_to(plugin.parent))
PY

cat >"$root/wordpress/wp-config.php" <<EOF
<?php
define('DB_NAME', 'pixel_managed_test');
define('DB_HOST', 'localhost:$root/mysql.sock');
define('DB_USER', 'root');
define('DB_PASSWORD', '');
define('DB_CHARSET', 'utf8mb4');
\$table_prefix = 'pixel_lab_';
define('WP_HOME', 'http://pixel-managed.test');
define('WP_SITEURL', WP_HOME);
define('DISABLE_WP_CRON', true);
define('FS_METHOD', 'direct');
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('WP_SEED_PIXEL_RECOVERY_ROOT', '$root/recovery');
define('WP_TEMP_DIR', '$root/tmp');
define('WP_DEBUG_DISPLAY', false);
define('WP_DISABLE_FATAL_ERROR_HANDLER', true);
require_once __DIR__ . '/wp-settings.php';
EOF

db=("$deps/usr/sbin/mariadbd" --no-defaults --datadir="$root/data" --basedir="$deps/usr"
    --lc-messages-dir="$deps/usr/share/mariadb" --user="$(id -un)")
{
    printf 'CREATE DATABASE mysql;\nUSE mysql;\n'
    cat "$deps/usr/share/mariadb/mariadb_system_tables.sql" "$deps/usr/share/mariadb/mariadb_system_tables_data.sql"
    printf 'CREATE DATABASE pixel_managed_test;\n'
} | "${db[@]}" --bootstrap >"$root/prepare.log" 2>&1
"${db[@]}" --skip-networking --skip-grant-tables --socket="$root/mysql.sock" --pid-file="$root/mysql.pid" >"$root/sql.log" 2>&1 &
db_pid=$!
for _ in {1..40}; do
    [[ -S "$root/mysql.sock" ]] && break
    kill -0 "$db_pid"
    sleep 0.25
done
test -S "$root/mysql.sock"
ext="$deps/usr/lib/php/$(php -i | sed -n 's|^PHP Extension => ||p' | head -n1)"
php=(php -d "extension=$ext/mysqlnd.so" -d "extension=$ext/mysqli.so" -d "extension=$ext/zip.so")
printf 'Local lab retained at %s\n' "$root"
if [[ -n "$candidate" ]]; then
    for phase in seed install managed revoke rollback restored; do
        "${php[@]}" "$project/tests/managed-release.php" "$phase" | tee "$root/release-$phase.json"
    done
    exit
fi
plugin="$root/wordpress/wp-content/plugins/wp-seed-pixel"
for phase in bootstrap legacy consent manual; do
    if [[ "$phase" == legacy ]]; then
        git -C "$repository" show v0.7.0:includes/class-updater.php >"$plugin/includes/class-updater.php"
    fi
    "${php[@]}" "$project/tests/managed-updates.php" "$phase" | tee "$root/$phase.json"
    if [[ "$phase" == legacy ]]; then
        cp "$project/includes/class-updater.php" "$plugin/includes/class-updater.php"
    fi
done
