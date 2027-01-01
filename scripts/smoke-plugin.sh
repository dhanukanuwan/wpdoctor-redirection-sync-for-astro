#!/bin/sh
# Smoke test for the WordPress plugin, in a running wp-env (`pnpm wp-env start`).
#
#   1. Activates the plugin with Redirection active and loads the front page, the admin screens
#      and the REST routes listed below. Later, WordPress must refuse to activate it while
#      Redirection is inactive (its Requires Plugins header); and when Redirection is deactivated
#      after it, as WP-CLI can, the same pages must still load. The
#      plugin's own routes must refuse an anonymous request (401) and answer an administrator
#      who signs in with an Application Password (200).
#      With Redirection active it also makes a change and checks that the notify to a frontend
#      that can't be reached is recorded as unreachable, and that its retry is scheduled and
#      runs. The settings screen's status panel is loaded before and after, and its Sync now
#      button pressed. Then, with the REST API locked to logged-in users
#      (tests/smoke/rest-login-required.php as a must-use plugin), a signed request for the rules
#      must get past the lock (200), and an unsigned or wrongly signed one must not. Then the
#      WP-CLI commands run: sync, status and export. Last, Redirection's
#      own `wp redirection import` imports three rules, and the imported rules are deleted; each
#      must send exactly one signed notify per frontend (tests/smoke/notify-capture.php answers
#      and records them). Then the Plugins screen offers a made-up newer release from the
#      updater's cache, the "View details" window shows it, and the plugin's "Check for updates"
#      link asks GitHub again (the result depends on GitHub; its notice must show).
#   2. Deactivates and uninstalls the plugin, and checks that none of its options, transients or
#      scheduled events are left.
#   3. Fails if wp-content/debug.log holds anything: errors, warnings, notices or deprecations.
#   4. Runs Plugin Check on the files that ship, and fails on any error.
#
# Afterwards both plugins and the plugin's options are put back the way they were, and the
# Application Password, any retry left, any imported rule left and the REST lock are deleted. The uninstall
# always keeps the plugin's files (--skip-delete): in the first wp-env they are this repository,
# mapped in as the plugin's folder.
#
# It runs in the first wp-env (.wp-env.json), against this repository. scripts/smoke-zip.sh runs it
# in the second (.wp-env.zip.json), against the release zip installed there.
#
# Usage: sh scripts/smoke-plugin.sh
# Environment:
#   WP_ENV         default node_modules/.bin/wp-env
#   WP_ENV_CONFIG  the wp-env config to use, passed as --config; by default .wp-env.json
#   WP_URL         default http://localhost:8888
#   SMOKE_FILES    tests/smoke/ in the cli container, relative to WordPress; by default the
#                  plugin's own copy, which the release zip leaves out
set -eu

cd "$(dirname "$0")/.."

SLUG=wpdoctor-redirection-sync-for-astro
PLUGIN_DIR=.
WP_ENV=${WP_ENV:-node_modules/.bin/wp-env}
WP_ENV_CONFIG=${WP_ENV_CONFIG:-}
WP_URL=${WP_URL:-http://localhost:8888}
PLUGIN_CHECK_VERSION=2.2.0

# What the plugin adds. Add each new admin screen and REST route here when it lands.
# Admin screens are paths under /wp-admin/, REST routes are paths under /wp-json/. REST_ROUTES are
# public; ADMIN_REST_ROUTES are only for administrators (or signed requests).
SETTINGS_SCREEN=options-general.php?page=wpdoctor-redirection-sync-for-astro
ADMIN_SCREENS="index.php plugins.php $SETTINGS_SCREEN"
REST_ROUTES='/'
ADMIN_REST_ROUTES='/wpdoctor/v1/redirects'
APP_PASSWORD_NAME=wpdoctor-smoke-plugin

# The notify step's frontend: a port nothing listens on, so the notify fails at once.
SMOKE_FRONTEND=http://localhost:9
# The plugin's folder in the cli container, whose working directory is WordPress's.
PLUGIN_PATH=wp-content/plugins/$SLUG
SMOKE_FILES=${SMOKE_FILES:-$PLUGIN_PATH/tests/smoke}
# The WP-CLI import step's frontends, whose notifies the capture file answers and records there.
CAPTURE=$SMOKE_FILES/notify-capture.php
CAPTURE_RECORD=wp-content/wpdoctor-smoke-notifies.txt
CAPTURE_FRONTENDS_JSON='["https://www.example.com","https://example.com/shop"]'
CAPTURE_EXPECTED='https://www.example.com/_wpdoctor/redirect-sync signed
https://example.com/shop/_wpdoctor/redirect-sync signed'
# The REST lock step's must-use plugin, copied in for that step only.
REST_LOCK=$SMOKE_FILES/rest-login-required.php
REST_LOCK_INSTALLED=wp-content/mu-plugins/wpdoctor-smoke-rest-login-required.php
# The plugin's options, which the notify step changes and uninstalling deletes: saved first and
# put back afterwards. Keep equal to Uninstaller::OPTIONS.
PLUGIN_OPTIONS='wpdoctor_frontends wpdoctor_modules wpdoctor_secret wpdoctor_redirects_status wpdoctor_redirects_sync_path'

# Plugin Check runs every check except these, which apply only to plugins hosted on wordpress.org.
# Each with its reason:
#   plugin_updater: the plugin is released on GitHub and updates itself from there, through the
#                   Update URI header. wordpress.org forbids that for the plugins it hosts.
PLUGIN_CHECK_EXCLUDED_CHECKS=plugin_updater

TMP=$(mktemp -d)
COOKIES=$TMP/cookies.txt
STATE_SAVED=
APP_PASSWORD=
OPTIONS_SAVED=
SMOKE_GROUP=
REDIRECTION_INSTALLED=
UPDATE_SEEDED=
REST_LOCKED=

fail() {
	printf 'smoke-plugin: FAIL: %s\n' "$1" >&2
	exit 1
}

step() {
	printf '\n== %s\n' "$1"
}

# wp-env, with the config WP_ENV_CONFIG names, if any.
wp_env() {
	if [ -n "$WP_ENV_CONFIG" ]; then
		"$WP_ENV" --config="$WP_ENV_CONFIG" "$@"
	else
		"$WP_ENV" "$@"
	fi
}

# Runs a command in the cli container. wp-env's own progress lines go to stderr; they are shown
# only when the command fails.
cli() {
	if ! wp_env run cli "$@" 2>"$TMP/stderr"; then
		grep -v -e '^ℹ Starting' -e '^✔ Ran' -e '^$' "$TMP/stderr" >&2 || true
		fail "command failed in wp-env: $*"
	fi
}

wp() {
	cli wp "$@"
}

is_active() {
	[ "$(wp plugin get "$1" --field=status)" = active ]
}

set_active() {
	if [ "$2" = yes ]; then
		wp plugin activate "$1" >/dev/null
	else
		wp plugin deactivate "$1" >/dev/null
	fi
}

# Deletes the admin user's Application Passwords that this script creates, from this run or one
# that stopped before it could.
delete_app_passwords() {
	for uuid in $(wp_env run cli wp user application-password list admin --name="$APP_PASSWORD_NAME" --field=uuid 2>/dev/null); do
		wp_env run cli wp user application-password delete admin "$uuid" >/dev/null 2>&1 || true
	done
}

# Saves the plugin's options, as JSON, or notes that an option isn't set. Whether it is set is read
# from the database: `wp option get` gives a registered setting's default when it isn't.
save_options() {
	stored=$(wp_env run cli wp option list --search='wpdoctor_*' --field=option_name 2>/dev/null) || stored=
	for option in $PLUGIN_OPTIONS; do
		rm -f "$TMP/option-$option"
		if printf '%s\n' "$stored" | grep -q -x -F "$option"; then
			wp_env run cli wp option get "$option" --format=json >"$TMP/option-$option" 2>/dev/null || rm -f "$TMP/option-$option"
		fi
	done
	OPTIONS_SAVED=1
}

# Puts the plugin's options back: each saved value, or no option. Cancels the retries.
restore_options() {
	wp_env run cli wp eval 'wp_unschedule_hook( "wpdoctor_redirects_retry" );' >/dev/null 2>&1 || true
	for option in $PLUGIN_OPTIONS; do
		if [ -f "$TMP/option-$option" ]; then
			wp_env run cli wp option update "$option" "$(cat "$TMP/option-$option")" --format=json >/dev/null 2>&1 || true
		else
			wp_env run cli wp option delete "$option" >/dev/null 2>&1 || true
		fi
	done
}

# Saves Redirection's settings, which removing its tables deletes, or notes that there are none.
save_redirection_options() {
	rm -f "$TMP/redirection-options"
	if wp_env run cli wp option list --search=redirection_options --field=option_name 2>/dev/null | grep -q -x redirection_options; then
		wp option get redirection_options --format=json >"$TMP/redirection-options"
	fi
}

# Puts Redirection's settings back, or deletes them if there were none.
restore_redirection_options() {
	if [ -f "$TMP/redirection-options" ]; then
		wp_env run cli wp option update redirection_options "$(cat "$TMP/redirection-options")" --format=json >/dev/null 2>&1 || true
	else
		wp_env run cli wp option delete redirection_options >/dev/null 2>&1 || true
	fi
}

# Puts Redirection, this plugin, Plugin Check and the plugin's options back the way they were,
# and deletes the Application Password.
restore() {
	status=$?
	[ -n "$APP_PASSWORD" ] && delete_app_passwords
	[ -n "$REST_LOCKED" ] && wp_env run cli rm -f "$REST_LOCK_INSTALLED" >/dev/null 2>&1
	[ -n "$OPTIONS_SAVED" ] && restore_options
	# The WP-CLI import step's group, rules and tables, if it stopped before it could delete them
	# (Redirection is still active then), with any notify answered by the capture file. Then its
	# record.
	if [ -n "$SMOKE_GROUP" ]; then
		wp_env run cli wp --require="$CAPTURE" eval "global \$wpdb; \$wpdb->query( \"DELETE FROM {\$wpdb->prefix}redirection_items WHERE url LIKE '/wpdoctor-smoke-import-%'\" ); \$group = Red_Group::get( $SMOKE_GROUP ); false === \$group || \$group->delete();" >/dev/null 2>&1 || true
	fi
	if [ -n "$REDIRECTION_INSTALLED" ]; then
		wp_env run cli wp --require="$CAPTURE" redirection database remove >/dev/null 2>&1 || true
		restore_redirection_options
	fi
	[ -n "$STATE_SAVED" ] && wp_env run cli rm -f "$CAPTURE_RECORD" >/dev/null 2>&1
	# The updates step's made-up check, and WordPress's check that may have offered it.
	if [ -n "$UPDATE_SEEDED" ]; then
		wp_env run cli wp eval 'delete_site_transient( "wpdoctor_update_check" ); delete_site_transient( "update_plugins" );' >/dev/null 2>&1 || true
	fi
	if [ -n "$STATE_SAVED" ]; then
		wp_env run cli wp plugin deactivate plugin-check >/dev/null 2>&1 || true
		[ "$WAS_REDIRECTION_ACTIVE" = yes ] && wp_env run cli wp plugin activate redirection >/dev/null 2>&1
		[ "$WAS_PLUGIN_ACTIVE" = yes ] && wp_env run cli wp plugin activate "$SLUG" >/dev/null 2>&1
	fi
	rm -rf "$TMP"
	exit "$status"
}
trap restore EXIT
trap 'exit 130' INT TERM

# Fails unless the settings screen holds a text, which it names as what it shows. A third argument
# is added to the screen's query string.
expect_on_settings() {
	expect_200 "$WP_URL/wp-admin/$SETTINGS_SCREEN${3:-}" -b "$COOKIES" >/dev/null
	grep -q -F "$1" "$TMP/body" || fail "the settings screen does not show $2"
	printf '  settings screen: %s\n' "$2"
}

# Fails unless the capture file recorded exactly one signed notify per frontend, which the
# argument names the cause of.
expect_captured_notifies() {
	captured=$(wp_env run cli cat "$CAPTURE_RECORD" 2>/dev/null) || captured=
	[ "$captured" = "$CAPTURE_EXPECTED" ] || fail "after $1, expected one signed notify per frontend, the capture file recorded: ${captured:-nothing}"
	printf '  %s: one signed notify per frontend\n' "$1"
}

# Fails unless the URL answers with the status, without redirecting. Extra arguments go to curl.
expect_status() {
	expected=$1
	url=$2
	shift 2
	code=$(curl -sS -o "$TMP/body" -w '%{http_code}' "$@" "$url") || fail "no answer from $url"
	[ "$code" = "$expected" ] || fail "$url answered HTTP $code, expected $expected"
	# WP_DEBUG_DISPLAY prints PHP errors into the page as well as the log.
	if grep -q -E '<b>(Fatal error|Warning|Notice|Deprecated)</b>:' "$TMP/body"; then
		fail "$url printed a PHP error"
	fi
	printf '  %s  %s\n' "$expected" "$url"
}

expect_200() {
	expect_status 200 "$@"
}

log_in() {
	rm -f "$COOKIES"
	curl -sS -o /dev/null -c "$COOKIES" -b 'wordpress_test_cookie=WP%20Cookie%20check' \
		--data-urlencode 'log=admin' --data-urlencode 'pwd=password' \
		--data-urlencode 'testcookie=1' --data-urlencode 'redirect_to=/wp-admin/' \
		"$WP_URL/wp-login.php" || fail "could not reach $WP_URL/wp-login.php"
	grep -q 'wordpress_logged_in_' "$COOKIES" || fail 'could not log in as admin / password'
}

load_pages() {
	expect_200 "$WP_URL/"
	log_in
	for screen in $ADMIN_SCREENS; do
		expect_200 "$WP_URL/wp-admin/$screen" -b "$COOKIES"
	done
	for route in $REST_ROUTES; do
		expect_200 "$WP_URL/wp-json$route"
	done
	for route in $ADMIN_REST_ROUTES; do
		expect_status 401 "$WP_URL/wp-json$route"
		expect_200 "$WP_URL/wp-json$route" -u "admin:$APP_PASSWORD"
	done
}

step 'wp-env'
wp core is-installed || fail "WordPress is not running. Start it with: pnpm wp-env start"
WAS_REDIRECTION_ACTIVE=no
WAS_PLUGIN_ACTIVE=no
is_active redirection && WAS_REDIRECTION_ACTIVE=yes
is_active "$SLUG" && WAS_PLUGIN_ACTIVE=yes
STATE_SAVED=1
printf '  WordPress %s, %s\n' "$(wp core version)" "$(cli php -r 'echo "PHP ", PHP_VERSION;')"

# An Application Password for the admin user, for the routes only administrators may read.
delete_app_passwords
APP_PASSWORD=$(wp user application-password create admin "$APP_PASSWORD_NAME" --porcelain)
[ -n "$APP_PASSWORD" ] || fail 'could not create an Application Password for admin'

# The log starts empty, so anything in it at the end came from this run.
cli rm -f wp-content/debug.log

step 'Activate with Redirection active'
set_active redirection yes
set_active "$SLUG" no
set_active "$SLUG" yes
load_pages

step 'Notify a frontend after a change'
save_options
wp option update wpdoctor_frontends "[\"$SMOKE_FRONTEND\"]" --format=json >/dev/null
wp option update wpdoctor_secret "$(cli php -r 'echo bin2hex(random_bytes(32));')" >/dev/null
wp_env run cli wp option delete wpdoctor_redirects_status >/dev/null 2>&1 || true
expect_on_settings 'Not notified yet.' 'the frontend, with no status data'
# One of Redirection's rule hooks, as its own code fires it: the change is announced at shutdown
# of this WP-CLI run, and the notify fails to connect.
wp eval 'do_action( "redirection_redirect_deleted", null );' >/dev/null
result=$(wp eval "\$status = ( new WPDoctor\\RedirectionSync\\Redirects\\StatusStore() )->get( '$SMOKE_FRONTEND' ); echo null === \$status ? 'none' : \$status['result']->result;")
[ "$result" = unreachable ] || fail "the notify to $SMOKE_FRONTEND was recorded as \"$result\", expected unreachable"
printf '  %s: unreachable, as expected\n' "$SMOKE_FRONTEND"
retries=$(wp cron event list --hook=wpdoctor_redirects_retry --format=count)
[ "$retries" = 1 ] || fail "expected 1 retry scheduled, found $retries"
wp cron event run wpdoctor_redirects_retry >/dev/null
attempt=$(wp eval "\$status = ( new WPDoctor\\RedirectionSync\\Redirects\\StatusStore() )->get( '$SMOKE_FRONTEND' ); echo null === \$status ? 'none' : \$status['attempt'];")
[ "$attempt" = 1 ] || fail "the retry was recorded as attempt $attempt, expected 1"
printf '  retry 1 ran and failed, as expected\n'
expect_on_settings '<strong>Unreachable</strong>' 'the unreachable result'
expect_on_settings 'Retry 2 of 10' 'the next retry'

# Sync now, with the nonce of the panel's form: the first on the screen.
nonce=$(grep -o 'name="_wpnonce" value="[0-9a-f]*"' "$TMP/body" | head -n 1 | sed 's/.*value="\([0-9a-f]*\)"/\1/')
[ -n "$nonce" ] || fail 'the status panel has no nonce'
answer=$(curl -sS -o /dev/null -w '%{http_code} %{redirect_url}' -b "$COOKIES" \
	--data-urlencode 'action=wpdoctor_redirects_sync_now' --data-urlencode "_wpnonce=$nonce" \
	"$WP_URL/wp-admin/admin-post.php") || fail 'no answer from admin-post.php'
case $answer in
"302 $WP_URL/wp-admin/$SETTINGS_SCREEN&wpdoctor-sent=1&wpdoctor-synced=0") ;;
*) fail "Sync now answered \"$answer\", expected a redirect to the settings screen with 1 sent and 0 synced" ;;
esac
printf '  Sync now: 1 frontend notified, 0 synced, as expected\n'
expect_on_settings '1 of 1 frontend failed to sync.' 'how Sync now went' '&wpdoctor-sent=1&wpdoctor-synced=0'

step 'A REST API locked to logged-in users'
# The signed request for the rules must get past a lock like the REST API handbook's, as the
# frontends' requests do. Its headers are made with the plugin's own Signer and the site's secret.
REST_LOCKED=1
cli mkdir -p wp-content/mu-plugins
cli cp "$REST_LOCK" "$REST_LOCK_INSTALLED"
expect_status 401 "$WP_URL/wp-json/"
grep -q -F '"rest_not_logged_in"' "$TMP/body" || fail 'the REST lock did not refuse an anonymous request'
rules_url="$WP_URL/wp-json$ADMIN_REST_ROUTES"
expect_status 401 "$rules_url"
grep -q -F '"rest_not_logged_in"' "$TMP/body" || fail 'the REST lock did not refuse an unsigned request for the rules'
# One header per line, as curl's -H @file reads them.
wp eval "foreach ( WPDoctor\\RedirectionSync\\Core\\Secret::from_wordpress()->signer()->headers( 'GET', '/wp-json$ADMIN_REST_ROUTES' ) as \$name => \$value ) { echo \$name, ': ', \$value, PHP_EOL; }" >"$TMP/signed-headers"
expect_200 "$rules_url" -H "@$TMP/signed-headers"
grep -q -F '"rules"' "$TMP/body" || fail 'the signed request got past the REST lock but not the rules'
sed 's/^\(X-WPDoctor-Signature: \).*/\1sha256=0000000000000000000000000000000000000000000000000000000000000000/' "$TMP/signed-headers" >"$TMP/bad-headers"
expect_status 401 "$rules_url" -H "@$TMP/bad-headers"
grep -q -F '"wpdoctor_signature_invalid"' "$TMP/body" || fail 'a wrongly signed request was not refused with the reason'
cli rm -f "$REST_LOCK_INSTALLED"
REST_LOCKED=
printf '  signed: past the lock; unsigned and wrongly signed: refused\n'

step 'WP-CLI commands'
# sync exits with status 1, since the frontend can't be reached.
if wp_env run cli wp wpdoctor redirects sync >"$TMP/sync.out" 2>&1; then
	fail 'wp wpdoctor redirects sync succeeded, but the frontend is unreachable'
fi
grep -q -F "$SMOKE_FRONTEND: Unreachable." "$TMP/sync.out" || {
	cat "$TMP/sync.out" >&2
	fail 'wp wpdoctor redirects sync did not report the frontend as unreachable'
}
printf '  sync: unreachable, exit status 1, as expected\n'
status=$(wp wpdoctor redirects status --format=json)
# WP-CLI's JSON escapes the slashes in the URL.
case $status in
'[{"frontend":"http:\/\/localhost:9","result":"unreachable",'*) ;;
*) fail "wp wpdoctor redirects status gave $status" ;;
esac
printf '  status: unreachable\n'
wp wpdoctor redirects status >/dev/null
export=$(wp wpdoctor redirects export)
case $export in
'{"schema":1,"version":"'*'"rules":['*) ;;
*) fail "wp wpdoctor redirects export printed $(printf '%s' "$export" | cut -c 1-200)" ;;
esac
printf '  export: the payload, %s bytes\n' "${#export}"

step 'One signed notify per frontend after a WP-CLI import'
# Redirection's own command imports three rules into the first group. The capture file answers
# each notify of the run as a frontend that synced, and records it.
wp option update wpdoctor_frontends "$CAPTURE_FRONTENDS_JSON" --format=json >/dev/null
# wp-env activates Redirection without installing its tables. If they are missing, Redirection's
# own command installs them, and the end of the script removes them again.
if [ "$(wp eval 'echo count( ( new Redirection\Database\Schema\Latest() )->get_missing_tables() );')" != 0 ]; then
	save_redirection_options
	wp --require="$CAPTURE" redirection database install >/dev/null
	REDIRECTION_INSTALLED=1
fi
group=$(wp --require="$CAPTURE" eval '$group = Red_Group::create( "WPDoctor smoke import", 1 ); echo false === $group ? 0 : $group->get_id();')
[ "$group" -gt 0 ] || fail 'Redirection did not create a group to import into'
SMOKE_GROUP=$group
cli rm -f "$CAPTURE_RECORD"
wp --require="$CAPTURE" redirection import "$SMOKE_FILES/import.csv" --format=csv --group="$group" >/dev/null
expect_captured_notifies 'the import'
# The imported rules are deleted the same way, which is a change too.
cli rm -f "$CAPTURE_RECORD"
wp --require="$CAPTURE" eval 'global $wpdb; foreach ( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}redirection_items WHERE url LIKE \"/wpdoctor-smoke-import-%\"" ) as $id ) { Red_Item::get_by_id( (int) $id )->delete(); }' >/dev/null
expect_captured_notifies 'deleting the imported rules'
left=$(wp eval 'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}redirection_items WHERE url LIKE \"/wpdoctor-smoke-import-%\"" );')
[ "$left" = 0 ] || fail "$left imported rules were left after deleting them"
wp --require="$CAPTURE" eval "Red_Group::get( $group )->delete();" >/dev/null
SMOKE_GROUP=
if [ -n "$REDIRECTION_INSTALLED" ]; then
	wp --require="$CAPTURE" redirection database remove >/dev/null
	restore_redirection_options
	REDIRECTION_INSTALLED=
fi
cli rm -f "$CAPTURE_RECORD"
restore_options

step 'Updates from GitHub'
# A check with a release newer than any, as the updater caches it, so the update and its details
# show without asking GitHub. WordPress's own check runs again when the Plugins screen loads.
UPDATE_SEEDED=1
wp eval '
use WPDoctor\RedirectionSync\Updater\Release;
use WPDoctor\RedirectionSync\Updater\UpdateCheck;
use WPDoctor\RedirectionSync\Updater\Updater;
$repository = ( new Updater( WPDOCTOR_RSA_FILE ) )->own_repository();
$release    = new Release( "99.0.0", "v99.0.0", Release::package_url( $repository, "v99.0.0" ), "https://github.com/" . $repository . "/releases/tag/v99.0.0", "2027-01-15T10:00:00Z", "### Minor Changes\n\n- A release made up by the smoke test." );
$readme     = "=== WPDoctor Redirection Sync for Astro ===\nRequires at least: 6.7\nTested up to: 7.2\nRequires PHP: 8.3\n\n== Description ==\n\nThe smoke test'"'"'s description.\n";
set_site_transient( Updater::CACHE, ( new UpdateCheck( $repository, time(), null, array( $release ), $readme ) )->to_cache(), HOUR_IN_SECONDS );
delete_site_transient( "update_plugins" );
' >/dev/null
expect_200 "$WP_URL/wp-admin/plugins.php" -b "$COOKIES" >/dev/null
grep -q -F "View version 99.0.0 details" "$TMP/body" || fail 'the Plugins screen does not offer the update to 99.0.0'
printf '  Plugins screen: the update to 99.0.0, from the cached check\n'
link=$(grep -o 'href="[^"]*action=wpdoctor_check_for_updates[^"]*"' "$TMP/body" | head -n 1 | sed -e 's/^href="//' -e 's/"$//' -e 's/&#038;/\&/g' -e 's/&amp;/\&/g')
[ -n "$link" ] || fail "the plugin's row has no Check for updates link"
printf '  Plugins screen: the Check for updates link\n'

expect_200 "$WP_URL/wp-admin/plugin-install.php?tab=plugin-information&plugin=$SLUG&section=changelog" -b "$COOKIES" >/dev/null
grep -q -F '<h2>WPDoctor Redirection Sync for Astro</h2>' "$TMP/body" || fail 'the details window does not show the plugin'
grep -q -F 'A release made up by the smoke test.' "$TMP/body" || fail "the details window does not show the release's notes"
grep -q -F 'Every release on GitHub' "$TMP/body" || fail 'the details window does not link to the releases'
printf '  details window: the release, its notes and the link to every release\n'

# The link checks GitHub for real: the repository's own releases, or why it couldn't.
answer=$(curl -sS -o /dev/null -w '%{http_code} %{redirect_url}' -b "$COOKIES" -e "$WP_URL/wp-admin/plugins.php" "$link") || fail 'no answer from the Check for updates link'
case $answer in
"302 $WP_URL/wp-admin/plugins.php?wpdoctor-update-check=available") notice='is available.' ;;
"302 $WP_URL/wp-admin/plugins.php?wpdoctor-update-check=up-to-date") notice='is up to date.' ;;
"302 $WP_URL/wp-admin/plugins.php?wpdoctor-update-check=failed") notice='Could not check for updates to WPDoctor Redirection Sync for Astro:' ;;
*) fail "Check for updates answered \"$answer\", expected a redirect to the Plugins screen" ;;
esac
expect_200 "${answer#302 }" -b "$COOKIES" >/dev/null
grep -q -F "$notice" "$TMP/body" || fail "the Plugins screen does not say \"$notice\" after Check for updates"
grep -q -F "View version 99.0.0 details" "$TMP/body" && fail 'the made-up update to 99.0.0 is still offered after Check for updates'
printf '  Check for updates: GitHub asked again; the notice says "%s"\n' "$(grep -o "<div class=\"notice[^>]*><p>[^<]*" "$TMP/body" | grep -F "$notice" | head -n 1 | sed 's/.*<p>//')"

step 'Activate with Redirection inactive'
set_active "$SLUG" no
set_active redirection no
if wp_env run cli wp plugin activate "$SLUG" >"$TMP/activate" 2>&1; then
	fail 'WordPress activated the plugin while Redirection is inactive'
fi
grep -q -F 'requires 1 plugin to be installed and activated: Redirection' "$TMP/activate" ||
	fail "activating without Redirection did not fail for the missing Redirection: $(cat "$TMP/activate")"
is_active "$SLUG" && fail 'the plugin is active after WordPress refused to activate it'
printf '  refused: the plugin requires Redirection\n'

step 'Redirection deactivated after the plugin'
set_active redirection yes
set_active "$SLUG" yes
set_active redirection no
load_pages

step 'Deactivate and uninstall'
set_active "$SLUG" no
# Something of each kind for the uninstall to remove: options (the settings), a pending retry and
# a generated secret not yet seen.
wp eval 'update_option( "wpdoctor_redirects_sync_path", "/hooks/redirect-sync" ); wp_schedule_single_event( time() + HOUR_IN_SECONDS, "wpdoctor_redirects_retry", array( "http://localhost:9" ) ); set_transient( "wpdoctor_new_secret_1", "smoke", MINUTE_IN_SECONDS );' >/dev/null
wp plugin uninstall "$SLUG" --skip-delete >/dev/null
is_active "$SLUG" && fail 'the plugin is still active after uninstall'
left=$(wp option list --search='*wpdoctor_*' --field=option_name)
[ -z "$left" ] || fail "uninstall left these options: $(printf '%s' "$left" | tr '\n' ' ')"
retries=$(wp cron event list --hook=wpdoctor_redirects_retry --format=count)
[ "$retries" = 0 ] || fail "uninstall left $retries retries scheduled"
printf '  done: no options, transients or scheduled events left\n'

step 'debug.log'
cli sh -c 'cat wp-content/debug.log 2>/dev/null || true' >"$TMP/debug.log"
if [ -s "$TMP/debug.log" ]; then
	cat "$TMP/debug.log" >&2
	fail 'debug.log is not empty'
fi
printf '  empty\n'

step "Plugin Check $PLUGIN_CHECK_VERSION"
if [ "$(wp plugin list --name=plugin-check --field=version)" != "$PLUGIN_CHECK_VERSION" ]; then
	wp plugin install plugin-check --version="$PLUGIN_CHECK_VERSION" --force >/dev/null
fi
set_active plugin-check yes

# Skip what the release zip leaves out: the paths in the plugin's .distignore.
exclude_dirs=
exclude_files=
while IFS= read -r path || [ -n "$path" ]; do
	case $path in '' | '#'*) continue ;; esac
	if [ -d "$PLUGIN_DIR/$path" ]; then
		exclude_dirs=$exclude_dirs${exclude_dirs:+,}$path
	else
		exclude_files=$exclude_files${exclude_files:+,}$path
	fi
done <"$PLUGIN_DIR/.distignore"

wp plugin check "$SLUG" \
	--exclude-checks="$PLUGIN_CHECK_EXCLUDED_CHECKS" \
	${exclude_dirs:+--exclude-directories="$exclude_dirs"} \
	${exclude_files:+--exclude-files="$exclude_files"} \
	--format=csv --fields=type,code,file,line,message >"$TMP/plugin-check.csv"

# Plugin Check exits 0 whatever it finds, so read its results.
if grep -q '^ERROR,' "$TMP/plugin-check.csv"; then
	grep '^ERROR,' "$TMP/plugin-check.csv" >&2
	fail 'Plugin Check reported errors'
fi
if grep -q '^WARNING,' "$TMP/plugin-check.csv"; then
	printf '  no errors; warnings:\n'
	grep '^WARNING,' "$TMP/plugin-check.csv" | sed 's/^/    /'
else
	printf '  no errors or warnings\n'
fi

printf '\nsmoke-plugin: OK\n'
