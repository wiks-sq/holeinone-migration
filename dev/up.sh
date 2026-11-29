#!/usr/bin/env bash
# Start a local WordPress site with the plugin (mounted live from the repo).
#
#   dev/up.sh                                the original dev site, http://localhost:8080
#   dev/up.sh empty 8090                     a new empty site "empty" on port 8090
#   dev/up.sh ykkos 8091 path/to/site.tar.gz a copy of a real site: on first run,
#                                            the archive is imported with the plugin
#   dev/up.sh ykkos                          start it again later (port is remembered)
#
# Every site has its own database and files (Compose project holemi-dev-<name>).
# Login: admin / admin. For a copy of a real site that user is created or reset
# after the import; the site's own users stay as they are.
#
# A copy of a real site cannot reach the outside world from WordPress: external
# HTTP requests and WP-Cron are off, and a must-use plugin stops all e-mail
# (each blocked message is logged to wp-content/debug.log).
set -euo pipefail
cd "$(dirname "$0")"
NAME=${1:-}
PORT=${2:-}
ARCHIVE=${3:-}
STATE=$PWD/.sites
mkdir -p "$STATE"
if [ -z "$NAME" ]; then
	PROJECT=holemi-dev
	NAME=dev
else
	[[ "$NAME" =~ ^[a-z0-9-]+$ ]] || { echo "Site name: lower-case letters, digits and - only."; exit 1; }
	PROJECT=holemi-dev-$NAME
fi
[ -z "$PORT" ] && [ -f "$STATE/$NAME.port" ] && PORT=$(cat "$STATE/$NAME.port")
PORT=${PORT:-8080}
echo "$PORT" > "$STATE/$NAME.port"
if [ -n "$ARCHIVE" ]; then
	[ -f "$ARCHIVE" ] || { echo "Archive not found: $ARCHIVE"; exit 1; }
	ARCHIVE=$(cd "$(dirname "$ARCHIVE")" && pwd)/$(basename "$ARCHIVE")
	echo "define('WP_HTTP_BLOCK_EXTERNAL', true); define('DISABLE_WP_CRON', true); define('WP_ENVIRONMENT_TYPE', 'local');" > "$STATE/$NAME.extra"
fi
DEV_EXTRA=$(cat "$STATE/$NAME.extra" 2>/dev/null || true)
export DEV_PORT=$PORT DEV_EXTRA
URL=http://localhost:$PORT

dc() { docker compose -p "$PROJECT" -f docker-compose.yml "$@"; }
wp() { dc exec -T cli wp "$@"; }

dc up -d --quiet-pull
echo "Waiting for WordPress files and the database…"
for i in $(seq 1 90); do
	if dc exec -T cli test -f /var/www/html/wp-config.php \
		&& dc exec -T cli php -r 'exit(@mysqli_connect("db", "wp", "wp", "wp") ? 0 : 1);' 2>/dev/null; then break; fi
	[ "$i" = 90 ] && { echo "The site did not come up."; dc logs --tail=30; exit 1; }
	sleep 2
done

FIRST=0
if ! wp core is-installed 2>/dev/null; then
	FIRST=1
	wp core install --url="$URL" --title="Hole-in-One $NAME" \
		--admin_user=admin --admin_password=admin --admin_email=admin@example.test --skip-email >/dev/null
	wp rewrite structure '/%postname%/' >/dev/null
fi
wp plugin activate hole-in-one-migration >/dev/null

if [ $FIRST = 1 ] && [ -n "$ARCHIVE" ]; then
	echo "Importing $(basename "$ARCHIVE") ($(du -h "$ARCHIVE" | cut -f1)) with the plugin…"
	step() { wp --skip-plugins --skip-themes eval-file /e2e/cli-step.php "$@"; }
	IMP=$(step dir import | tail -1)
	dc cp "$ARCHIVE" "cli:$IMP/$(basename "$ARCHIVE")"
	dc exec -T -u 0 cli chown 33:33 "$IMP/$(basename "$ARCHIVE")"
	JOB=$(step start "$(basename "$ARCHIVE")" | tail -1)
	retry="" errs=0 last=""
	while :; do
		if out=$(step step "$JOB" $retry 2>&1 | tail -1); then retry=""; else retry=1; fi
		read -r phase status pct msg <<<"$out" || true
		[ "$phase:$pct" != "$last" ] && { echo "   $phase $pct% $msg"; last="$phase:$pct"; }
		[ "$phase" = done ] && break
		if [ "$status" = error ]; then
			retry=1; errs=$((errs+1))
			[ $errs -ge 5 ] && { echo "Import failed: $msg"; exit 1; }
		else errs=0; fi
	done
	# Log in as admin / admin on the copy, whatever users the real site had.
	wp core update-db >/dev/null 2>&1 || true
	if wp user get admin --field=ID >/dev/null 2>&1; then
		wp user update admin --user_pass=admin --role=administrator --skip-email >/dev/null
	else
		wp user create admin admin@example.test --role=administrator --user_pass=admin >/dev/null
	fi
fi
if [ -n "$DEV_EXTRA" ]; then
	# Written after an import, which replaces the mu-plugins folder.
	dc exec -T cli sh -c 'mkdir -p wp-content/mu-plugins && cat > wp-content/mu-plugins/zz-dev-no-mail.php' <<'PHP'
<?php
/**
 * Local copy of a real site (dev/up.sh): no e-mail leaves this machine.
 */
add_filter(
	'pre_wp_mail',
	function ( $ret, $atts ) {
		error_log( 'dev: e-mail not sent: ' . ( is_array( $atts['to'] ) ? implode( ', ', $atts['to'] ) : $atts['to'] ) . ' / ' . $atts['subject'] );
		return true;
	},
	10,
	2
);
PHP
fi
echo
echo "Ready:  $URL/wp-admin/  (admin / admin)"
echo "Plugin: $URL/wp-admin/admin.php?page=hole-in-one-migration"
echo "Stop:   dev/down.sh $([ "$PROJECT" = holemi-dev ] || echo "$NAME ")[--wipe]"
