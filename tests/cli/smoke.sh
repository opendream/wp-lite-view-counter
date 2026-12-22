#!/bin/sh
# Real WP-CLI check of `wp lvc` (I.cli) on the e2e site. That site runs LVC_BACKEND=direct and its
# wp-cli image has no phpredis, so Redis branches are covered by tests/CliTest.php instead.
set -eu
cd "$(dirname "$0")/../.."

tests/browser/setup.sh >/dev/null

wp() { docker compose --profile browser run --rm -T wpcli wp "$@" 2>&1; }
fail() { echo "FAIL: $*" >&2; exit 1; }
# SQL through $wpdb, not `wp db query`: the image's mysql client rejects the server's self-signed TLS cert.
sql() {
	q=$(printf '%s' "$1" | base64 | tr -d '\n')
	wp eval "global \$wpdb; if ( false === \$wpdb->query( base64_decode( '$q' ) ) ) { WP_CLI::error( \$wpdb->last_error ); }" >/dev/null
}
has() { printf '%s' "$1" | grep -qF -- "$2" || fail "expected '$2' in: $1"; }

out=$(wp help lvc) || fail "wp help lvc: $out"
for sub in flush import status; do has "$out" "$sub"; done

out=$(wp lvc status) || fail "status: $out"
has "$out" 'backend: direct'
has "$out" 'direct reason: LVC_BACKEND is direct'
has "$out" 'table rows: '
has "$out" 'history start: '
has "$out" 'click targets: ' # Not 0: the browser specs click targets on the same e2e site.

out=$(wp lvc flush) || fail "flush on direct must exit 0: $out"
has "$out" 'Success: Nothing to flush: backend is direct (LVC_BACKEND is direct).'

if out=$(wp lvc import csv); then fail "import csv must fail: $out"; fi

sql 'DROP TABLE IF EXISTS wp_post_views'
if out=$(wp lvc import pvc); then fail "import pvc without table must fail: $out"; fi
has "$out" 'Error: Post Views Counter table wp_post_views not found'

post=$(wp post create --post_title=lvc-cli-smoke --post_status=publish --porcelain | tail -n 1)
cleanup() {
	sql 'DROP TABLE IF EXISTS wp_post_views' || true
	sql 'DROP TABLE IF EXISTS wp_old_view_counts' || true
	sql "DELETE FROM wp_lite_view_counts WHERE post_id = $post" || true
	wp post delete "$post" --force >/dev/null || true
}
trap cleanup EXIT

sql "CREATE TABLE wp_post_views (id bigint unsigned NOT NULL, type tinyint(1) unsigned NOT NULL, period varchar(8) NOT NULL, count bigint unsigned NOT NULL, PRIMARY KEY (type, period, id))"
sql "INSERT INTO wp_post_views VALUES ($post, 4, 'total', 33), ($post, 0, '20261216', 5)"

for run in 1 2; do
	out=$(wp lvc import pvc) || fail "import pvc run $run: $out"
	has "$out" 'Success: Imported initial_value for 1 posts from Post Views Counter.'
done

views=$(wp eval "echo lvc_get_post_views($post);" | tail -n 1)
[ "$views" = 33 ] || fail "lvc_get_post_views($post) = $views, want 33"

# Uninstall (V20, I.uninstall): --skip-delete runs uninstall.php but keeps the read-only plugin files.
table_exists() { wp eval "global \$wpdb; echo \$wpdb->get_var( 'SHOW TABLES LIKE \"wp_lite_view_counts$1\"' ) ? 'yes' : 'no';" | tail -n 1; }
all_tables() { echo "$(table_exists ''),$(table_exists _days),$(table_exists _months),$(table_exists _targets),$(table_exists _click_days),$(table_exists _click_months)"; }

wp plugin uninstall wp-lite-view-counter --deactivate --skip-delete >/dev/null || fail "uninstall (keep)"
[ "$(all_tables)" = yes,yes,yes,yes,yes,yes ] || fail "default uninstall dropped a table (counts, _days, _months, _targets, _click_days, _click_months): $(all_tables)"
wp plugin activate wp-lite-view-counter >/dev/null
views=$(wp eval "echo lvc_get_post_views($post);" | tail -n 1)
[ "$views" = 33 ] || fail "after keep-uninstall: lvc_get_post_views($post) = $views, want 33"

# Drop: same site config plus the constant (the image evals WORDPRESS_CONFIG_EXTRA at run time).
extra="define( 'WP_HOME', 'http://localhost:8089' ); define( 'WP_SITEURL', 'http://localhost:8089' ); define( 'WP_CACHE', true ); define( 'LVC_BACKEND', 'direct' ); define( 'LVC_DROP_TABLE_ON_UNINSTALL', true );"
docker compose --profile browser run --rm -T -e WORDPRESS_CONFIG_EXTRA="$extra" wpcli wp plugin uninstall wp-lite-view-counter --deactivate --skip-delete >/dev/null 2>&1 || fail "uninstall (drop)"
[ "$(all_tables)" = no,no,no,no,no,no ] || fail "LVC_DROP_TABLE_ON_UNINSTALL=true kept a table (counts, _days, _months, _targets, _click_days, _click_months): $(all_tables)"
marker=$(wp option get lvc_schema_version 2>&1 || true)
has "$marker" 'Error'

# Reinstall = fresh install with the PVC table still there: table recreated and seeded (V22, acceptance 1).
wp plugin activate wp-lite-view-counter >/dev/null
[ "$(all_tables)" = yes,yes,yes,yes,yes,yes ] || fail "reactivation did not recreate every table (counts, _days, _months, _targets, _click_days, _click_months): $(all_tables)"
views=$(wp eval "echo lvc_get_post_views($post);" | tail -n 1)
[ "$views" = 33 ] || fail "after reinstall: lvc_get_post_views($post) = $views, want 33 (seeded from PVC)"

# Table import (V23, I.cli): real WP-CLI must accept the synopsis (<table>, --id-column, --value-column).
out=$(wp help lvc import) || fail "wp help lvc import: $out"
for opt in '<table>' '--id-column' '--value-column'; do has "$out" "$opt"; done

if out=$(wp lvc import table wp_old_view_counts --value-column=total); then fail "import table without --id-column must fail: $out"; fi
has "$out" 'Error: Usage: wp lvc import table <table> --id-column=<column> --value-column=<column>'

if out=$(wp lvc import table 'wp_old;x' --id-column=post_id --value-column=total); then fail "bad table name must fail: $out"; fi
has "$out" 'Error: Invalid table name "wp_old;x"'

if out=$(wp lvc import table wp_old_view_counts --id-column=post_id --value-column=total); then fail "missing table must fail: $out"; fi
has "$out" 'Error: Table wp_old_view_counts not found'

sql "CREATE TABLE wp_old_view_counts (post_id bigint unsigned NOT NULL PRIMARY KEY, initial_value bigint NOT NULL DEFAULT 0, views bigint NOT NULL DEFAULT 0, total bigint NULL)"
sql "INSERT INTO wp_old_view_counts VALUES ($post, 20, 100, 120)"

for run in 1 2; do
	out=$(wp lvc import table wp_old_view_counts --id-column=post_id --value-column=total) || fail "import table run $run: $out"
	has "$out" 'Success: Imported initial_value for 1 posts from table wp_old_view_counts.'
done

views=$(wp eval "echo lvc_get_post_views($post);" | tail -n 1)
[ "$views" = 120 ] || fail "after table import: lvc_get_post_views($post) = $views, want 120"

echo "cli smoke: ok"
