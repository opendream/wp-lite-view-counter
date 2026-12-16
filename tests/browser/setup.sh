#!/bin/sh
# Starts the browser-test site (C17): WordPress + Cache Enabler page cache + this plugin, pretty permalinks.
set -eu
cd "$(dirname "$0")/../.."

docker compose up -d --wait mysql
docker compose exec -T mysql mysql -uroot -proot -e 'CREATE DATABASE IF NOT EXISTS wordpress_e2e' 2>/dev/null
docker compose --profile browser up -d --wait wordpress

wp() { docker compose --profile browser run --rm -T wpcli wp "$@"; }

i=0
until [ "$(curl -s -o /dev/null -w '%{http_code}' http://localhost:8089/wp-login.php)" -lt 500 ] 2>/dev/null; do
	i=$((i + 1))
	[ "$i" -gt 60 ] && { echo "WordPress did not start" >&2; exit 1; }
	sleep 1
done

if ! wp core is-installed 2>/dev/null; then
	wp core install --url=http://localhost:8089 --title=lvc-e2e --admin_user=admin --admin_email=admin@example.com --skip-email >/dev/null
fi
wp rewrite structure '/%postname%/' --hard >/dev/null
wp plugin is-installed cache-enabler || wp plugin install cache-enabler >/dev/null
wp plugin activate cache-enabler wp-lite-view-counter >/dev/null
wp option delete lvc_e2e_ajax >/dev/null 2>&1 || true # REST mode unless ajax.spec.js turns it on
echo "e2e site ready at http://localhost:8089"
