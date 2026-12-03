#!/usr/bin/env bash
# Chooza AI-Ready Catalog (OSL-3.0).
#
# CI only: bin/magento module:uninstall --remove-data on the CI store (never a real store),
# connected to the stand-in API, and what it leaves behind: nothing of the module's. Run from
# the Magento root, last (the module is gone afterwards):
#
#   bash <module>/Test/Ci/uninstall.sh <site-url> <stub-dir> <mysql-args...>
set -uo pipefail
site="${1%/}"
stub="$2"
shift 2
mysql_args=("$@")
failures=0
sql() { mysql "${mysql_args[@]}" -N -e "$1"; }
count() { sql "$1" | tr -d '[:space:]'; }
ok() { echo "ok   $1"; }
fail() {
  echo "FAIL $1"
  failures=$((failures + 1))
}
expect_zero() {
  local n
  n=$(count "$2")
  if [ "$n" = 0 ]; then ok "$1"; else fail "$1 ($n left)"; fi
}

# What a store has after using the module: settings, saved state, a grid bookmark, queued and
# scheduled jobs, feed files, and a connection to Chooza (left by changes.php).
sql "INSERT INTO ui_bookmark (user_id, namespace, identifier, current, title, config, created_at, updated_at) VALUES (1, 'chooza_arc_report_listing', 'current', 1, NULL, '{}', NOW(), NOW());"
sql "INSERT INTO cron_schedule (job_code, status, created_at, scheduled_at) VALUES ('chooza_arc_scan_daily', 'pending', NOW(), NOW()), ('chooza_arc_feed', 'pending', NOW(), NOW());"
sql "INSERT INTO queue_message (topic_name, body) VALUES ('chooza_arc.scan.step', '\"ci\"');"
bin/magento config:set chooza_arc/feed/seller_name 'CI seller' > /dev/null
bin/magento chooza:arc:feed > /dev/null
echo "Before:"
echo "  tables: $(count "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'chooza\_arc\_%'")"
echo "  settings: $(count "SELECT COUNT(*) FROM core_config_data WHERE path LIKE 'chooza_arc/%'")"
echo "  saved state: $(count "SELECT COUNT(*) FROM flag WHERE flag_code LIKE 'chooza\_arc\_%'")"
echo "  connected: $(count "SELECT COUNT(*) FROM flag WHERE flag_code = 'chooza_arc_connection'")"
echo "  bookmarks: $(count "SELECT COUNT(*) FROM ui_bookmark WHERE namespace = 'chooza_arc_report_listing'")"
echo "  scheduled jobs: $(count "SELECT COUNT(*) FROM cron_schedule WHERE job_code LIKE 'chooza\_arc\_%'")"
echo "  queued messages: $(count "SELECT COUNT(*) FROM queue_message WHERE topic_name = 'chooza_arc.scan.step'")"
ls -d var/chooza_arc pub/media/chooza_arc 2> /dev/null | sed 's/^/  folder: /'
[ -d var/chooza_arc ] || fail "setup: no feed files to remove"
disconnects_before=$(grep -c '"path":"/api/extension/v1/disconnect"' "$stub/requests.jsonl" 2> /dev/null || true)

# module:uninstall runs Setup\Uninstall only for a module registered in setup_module.
if [ "$(count "SELECT COUNT(*) FROM setup_module WHERE module = 'Chooza_AiReadyCatalog'")" = 1 ]; then ok "registered in setup_module (so its uninstall runs)"; else fail "not in setup_module: Magento won't run its uninstall"; fi

# The uninstall, as a merchant runs it (it asks for confirmation).
echo y | bin/magento module:uninstall Chooza_AiReadyCatalog --remove-data 2>&1 | tail -20
bin/magento cache:flush > /dev/null 2>&1

expect_zero "tables removed" "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'chooza\_arc\_%'"
expect_zero "settings removed" "SELECT COUNT(*) FROM core_config_data WHERE path LIKE 'chooza_arc/%'"
expect_zero "saved state removed (scan, feed, connection keys)" "SELECT COUNT(*) FROM flag WHERE flag_code LIKE 'chooza\_arc\_%'"
expect_zero "grid bookmarks removed" "SELECT COUNT(*) FROM ui_bookmark WHERE namespace = 'chooza_arc_report_listing'"
expect_zero "scheduled cron jobs removed" "SELECT COUNT(*) FROM cron_schedule WHERE job_code LIKE 'chooza\_arc\_%'"
expect_zero "queued messages removed" "SELECT COUNT(*) FROM queue_message WHERE topic_name = 'chooza_arc.scan.step'"
expect_zero "its queue removed" "SELECT COUNT(*) FROM queue WHERE name = 'chooza_arc.scan.step'"
expect_zero "module unregistered" "SELECT COUNT(*) FROM setup_module WHERE module = 'Chooza_AiReadyCatalog'"
if [ ! -e var/chooza_arc ] && [ ! -e pub/media/chooza_arc ]; then ok "feed files removed (var and media)"; else fail "feed files left: $(ls -d var/chooza_arc pub/media/chooza_arc 2> /dev/null | tr '\n' ' ')"; fi
if [ ! -e vendor/chooza/module-ai-ready-catalog ] && ! grep -q 'Chooza_AiReadyCatalog' app/etc/config.php; then ok "code removed"; else fail "code left"; fi
disconnects_after=$(grep -c '"path":"/api/extension/v1/disconnect"' "$stub/requests.jsonl" 2> /dev/null || true)
if [ "${disconnects_after:-0}" -gt "${disconnects_before:-0}" ]; then ok "disconnected from Chooza first (best effort)"; else fail "no disconnect sent"; fi
if grep -q '"path":"/api/extension/v1/disconnect".*"signed":true' "$stub/requests.jsonl"; then ok "the disconnect was signed"; else fail "the disconnect was not signed"; fi
if grep -q '"path":"/api/extension/v1/disconnect".*"schemaErrors":\[\]' "$stub/requests.jsonl"; then ok "the disconnect matches the server's schema"; else fail "the disconnect does not match the server's schema"; fi
code=$(curl -s -o /dev/null -w '%{http_code}' "$site/")
if [ "$code" = 200 ]; then ok "the store still works (home page 200)"; else fail "home page: HTTP $code"; fi
code=$(curl -s -o /dev/null -D /tmp/after-headers -w '%{http_code}' "$site/llms.txt")
if ! grep -qi '^x-chooza-llms' /tmp/after-headers; then ok "/llms.txt no longer ours (HTTP $code)"; else fail "/llms.txt still ours"; fi

echo "Uninstall: $failures failed"
exit $((failures > 0 ? 1 : 0))
