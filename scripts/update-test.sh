#!/bin/sh
# The dashboard update test, which the checklist "Dashboard update, end to end" in CONTRIBUTING.md
# runs. It needs Docker, the network, and gh signed in with write access to a public scratch
# repository on GitHub: the updater downloads a release's zip without a token, so a private one
# won't do. Never the plugin's own repository.
#
#   1. Builds two zips of this checkout, versions 0.0.1 and 0.0.2, whose Update URI header names
#      the scratch repository (build-plugin-zip.sh --version --update-uri).
#   2. Publishes them there as releases v0.0.1 and v0.0.2, each tagged on a commit that holds its
#      readme.txt, which the updater reads the requirements from. Releases and tags of those
#      versions from an earlier run are deleted first.
#   3. In the zip's wp-env (.wp-env.zip.json, http://localhost:8891), with a fresh database,
#      installs 0.0.1 and activates it.
#   4. One click: Dashboard → Updates must offer 0.0.2, and the plugin's "View details" window
#      the notes of both releases. Update Plugins is pressed as a browser does it: the form, then
#      the frame it opens. The plugin must then be 0.0.2, active, in the same folder, with no
#      second copy.
#   5. Auto-updates: 0.0.1 again, with auto-updates switched on, which the Plugins screen must
#      show. WordPress's automatic updater runs, and must install 0.0.2 and keep it active
#      (tests/smoke/update-loopback.php lets its fatal-error check reach the site, as it would on a
#      real site).
#   6. debug.log must be empty.
#
# Afterwards the releases and tags are deleted from the scratch repository, unless --keep is given;
# the commits with readme.txt stay. The zip's wp-env keeps running, with 0.0.2 installed.
#
# Usage: sh scripts/update-test.sh <owner>/<repository> [--keep]
# Environment: WP_ENV (default node_modules/.bin/wp-env), NODE (default node).
set -eu

cd "$(dirname "$0")/.."

SLUG=wpdoctor-redirection-sync-for-astro
MAIN=$SLUG/$SLUG.php
NAME='WPDoctor Redirection Sync for Astro'
WP_ENV=${WP_ENV:-node_modules/.bin/wp-env}
NODE=${NODE:-node}
CONFIG=.wp-env.zip.json
URL=http://localhost:8891
OLDER=0.0.1
NEWER=0.0.2
OUT=dist/update-test
# Where .wp-env.zip.json maps dist/ and tests/smoke/, relative to WordPress in the cli container.
DIST_PATH=wp-content/wpdoctor-dist
SMOKE_PATH=wp-content/wpdoctor-smoke
LOOPBACK_FILE=wpdoctor-update-loopback.php

usage() {
	printf 'usage: sh scripts/update-test.sh <owner>/<repository> [--keep]\n' >&2
	exit 2
}

REPO=
KEEP=no
for argument in "$@"; do
	case $argument in
	--keep) KEEP=yes ;;
	-*) usage ;;
	*)
		[ -z "$REPO" ] || usage
		REPO=$argument
		;;
	esac
done
printf '%s\n' "$REPO" | grep -q -E '^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$' || usage

TMP=$(mktemp -d)
COOKIES=$TMP/cookies.txt
RELEASED=
LOOPBACK=

fail() {
	printf 'update-test: FAIL: %s\n' "$1" >&2
	exit 1
}

step() {
	printf '\n== %s\n' "$1"
}

zip_env() {
	"$WP_ENV" --config="$CONFIG" "$@"
}

# WP-CLI in the zip's wp-env, with wp-env's progress lines hidden unless it fails.
zip_wp() {
	if ! zip_env run cli wp "$@" 2>"$TMP/stderr"; then
		grep -v -e '^ℹ Starting' -e '^✔ Ran' -e '^$' "$TMP/stderr" >&2 || true
		fail "command failed in the zip's wp-env: wp $*"
	fi
}

# Deletes the scratch repository's release and tag of a version, if there are any.
delete_release() {
	if gh release view "v$1" --repo "$REPO" >/dev/null 2>&1; then
		gh release delete "v$1" --repo "$REPO" --yes --cleanup-tag >/dev/null
	fi
	gh api --method DELETE "repos/$REPO/git/refs/tags/v$1" >/dev/null 2>&1 || true
}

cleanup() {
	status=$?
	if [ -n "$LOOPBACK" ]; then
		zip_env run cli wp eval "wp_delete_file( WPMU_PLUGIN_DIR . '/$LOOPBACK_FILE' );" >/dev/null 2>&1 || true
	fi
	if [ -n "$RELEASED" ] && [ "$KEEP" = no ]; then
		for version in $RELEASED; do
			delete_release "$version" || true
		done
		printf '\nupdate-test: deleted the releases and tags v%s and v%s from %s\n' "$OLDER" "$NEWER" "$REPO"
	fi
	rm -rf "$TMP"
	exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

version_of_plugin() {
	zip_wp plugin get "$SLUG" --field=version
}

update_uri_of_plugin() {
	zip_wp eval "echo get_file_data( WP_PLUGIN_DIR . '/$MAIN', array( 'uri' => 'Update URI' ) )['uri'];"
}

# Fails unless the plugin is the version, active, in its own folder, the only copy, and still
# updating from the scratch repository.
expect_installed() {
	installed=$(version_of_plugin)
	[ "$installed" = "$1" ] || fail "$2: the plugin is version $installed, expected $1"
	[ "$(zip_wp plugin get "$SLUG" --field=status)" = active ] || fail "$2: the plugin is not active"
	copies=$(zip_wp plugin list --field=title | grep -c -x -F "$NAME" || true)
	[ "$copies" = 1 ] || fail "$2: $copies plugins are called $NAME, expected 1"
	folders=$(zip_wp eval "echo implode( ' ', array_map( 'basename', glob( WP_PLUGIN_DIR . '/$SLUG*' ) ) );")
	[ "$folders" = "$SLUG" ] || fail "$2: the plugins folder holds $folders, expected $SLUG alone"
	[ "$(update_uri_of_plugin)" = "https://github.com/$REPO" ] || fail "$2: the plugin no longer updates from $REPO"
	printf '  %s: version %s, active, in wp-content/plugins/%s, the only copy\n' "$2" "$1" "$SLUG"
}

# Fetches a page of the site as the admin user into $TMP/body, failing unless it answers 200.
# Extra arguments go to curl.
fetch() {
	code=$(curl -sS -o "$TMP/body" -w '%{http_code}' -b "$COOKIES" "$@") || fail "no answer from $*"
	[ "$code" = 200 ] || fail "$* answered HTTP $code, expected 200"
}

forget_update_checks() {
	zip_wp eval 'delete_site_transient( "wpdoctor_update_check" ); delete_site_transient( "update_plugins" );' >/dev/null
}

step "The scratch repository, $REPO"
private=$(gh api "repos/$REPO" --jq .private 2>/dev/null) || fail "gh can't read $REPO"
[ "$private" = false ] || fail "$REPO is private. The updater downloads release zips without a token, so it must be public"
[ "$(gh api "repos/$REPO" --jq .permissions.push)" = true ] || fail "gh can't write to $REPO"
own=$(sed -n 's/^ \* Update URI:[[:space:]]*https:\/\/github\.com\/\([^[:space:]]*\).*$/\1/p' "$SLUG.php")
[ "$REPO" != "$own" ] || fail "$REPO is the plugin's own repository, whose releases every site installs. Use a scratch repository"
printf '  public, and gh can write to it\n'

step 'Build the two zips'
for version in $OLDER $NEWER; do
	sh scripts/build-plugin-zip.sh --version="$version" --update-uri="https://github.com/$REPO" --out="$OUT/$version"
done

step "Release them in $REPO"
for version in $OLDER $NEWER; do
	delete_release "$version"
	RELEASED="$RELEASED $version"
	unzip -p "$OUT/$version/$SLUG.zip" "$SLUG/readme.txt" >"$TMP/readme.txt"
	content=$("$NODE" -e 'process.stdout.write(require("fs").readFileSync(process.argv[1]).toString("base64"))' "$TMP/readme.txt")
	sha=$(gh api "repos/$REPO/contents/readme.txt" --jq .sha 2>/dev/null) || sha=
	commit=$(gh api --method PUT "repos/$REPO/contents/readme.txt" -f message="readme.txt of v$version, for the dashboard update test" \
		-f content="$content" ${sha:+-f sha="$sha"} --jq .commit.sha) || fail "could not commit readme.txt of v$version to $REPO"
	gh release create "v$version" "$OUT/$version/$SLUG.zip" --repo "$REPO" --target "$commit" --title "v$version" \
		--notes "Release $version of the plugin, for the dashboard update test. Built from $(git rev-parse --short HEAD)." >/dev/null ||
		fail "could not create the release v$version in $REPO"
	printf '  v%s on %s, with the zip\n' "$version" "$(printf '%s' "$commit" | cut -c 1-7)"
done

step "Install $OLDER in the zip's wp-env"
zip_env start >/dev/null 2>"$TMP/stderr" || {
	cat "$TMP/stderr" >&2
	fail "could not start the zip's wp-env ($CONFIG)"
}
zip_env clean development >/dev/null 2>"$TMP/stderr" || {
	cat "$TMP/stderr" >&2
	fail "could not reset the zip's wp-env database"
}
zip_env run cli rm -f wp-content/debug.log >/dev/null 2>&1
zip_wp plugin install "$DIST_PATH/update-test/$OLDER/$SLUG.zip" --force --activate >/dev/null
expect_installed "$OLDER" 'installed'

rm -f "$COOKIES"
curl -sS -o /dev/null -c "$COOKIES" -b 'wordpress_test_cookie=WP%20Cookie%20check' \
	--data-urlencode 'log=admin' --data-urlencode 'pwd=password' \
	--data-urlencode 'testcookie=1' --data-urlencode 'redirect_to=/wp-admin/' \
	"$URL/wp-login.php" || fail "could not reach $URL/wp-login.php"
grep -q 'wordpress_logged_in_' "$COOKIES" || fail 'could not log in as admin / password'

step "One click in Dashboard → Updates"
forget_update_checks
zip_wp eval 'wp_update_plugins();' >/dev/null
fetch "$URL/wp-admin/update-core.php"
grep -q -F "You have version $OLDER installed. Update to $NEWER." "$TMP/body" ||
	fail "Dashboard → Updates does not offer $NEWER: $(grep -o 'Could not check for updates[^<]*' "$TMP/body" | head -n 1)"
printf '  Dashboard → Updates: "You have version %s installed. Update to %s."\n' "$OLDER" "$NEWER"
cp "$TMP/body" "$TMP/updates"
# The "View details" window, from the scratch repository's releases and the readme at their tags.
fetch "$URL/wp-admin/plugin-install.php?tab=plugin-information&plugin=$SLUG&section=changelog"
grep -q -F "Release $NEWER of the plugin, for the dashboard update test" "$TMP/body" ||
	fail "the View details window doesn't show the notes of v$NEWER"
grep -q -F "Release $OLDER of the plugin, for the dashboard update test" "$TMP/body" ||
	fail "the View details window doesn't show the notes of v$OLDER"
printf '  View details: the notes of v%s and v%s\n' "$NEWER" "$OLDER"
# The Update Plugins form, with its nonce and our plugin's box ticked.
sed -n '/name="upgrade-plugins"/,/<\/form>/p' "$TMP/updates" >"$TMP/form"
grep -q -F "value=\"$MAIN\"" "$TMP/form" || fail "the Update Plugins form has no box for $MAIN"
nonce=$(grep -o 'name="_wpnonce" value="[0-9a-f]*"' "$TMP/form" | head -n 1 | sed 's/.*value="\([0-9a-f]*\)"/\1/')
[ -n "$nonce" ] || fail 'the Update Plugins form has no nonce'
fetch -e "$URL/wp-admin/update-core.php" --data-urlencode "_wpnonce=$nonce" --data-urlencode "checked[]=$MAIN" \
	--data-urlencode 'upgrade=Update Plugins' "$URL/wp-admin/update-core.php?action=do-plugin-upgrade"
frame=$(grep -o '<iframe [^>]*src="[^"]*"' "$TMP/body" | head -n 1 | sed -e 's/.*src="//' -e 's/"$//' -e 's/&amp;/\&/g' -e 's/&#038;/\&/g')
[ -n "$frame" ] || fail 'pressing Update Plugins opened no update frame'
case $frame in http*) ;; *) frame=$URL/wp-admin/$frame ;; esac
fetch -e "$URL/wp-admin/update-core.php?action=do-plugin-upgrade" "$frame"
grep -q -F 'All updates have been completed.' "$TMP/body" || {
	sed -e 's/<[^>]*>//g' "$TMP/body" | grep -v '^[[:space:]]*$' | tail -n 15 >&2
	fail 'the update frame did not complete the update (its last lines are above)'
}
printf '  Update Plugins: "All updates have been completed."\n'
expect_installed "$NEWER" 'after one click'

step 'Auto-updates'
zip_wp plugin install "$DIST_PATH/update-test/$OLDER/$SLUG.zip" --force --activate >/dev/null
zip_wp plugin auto-updates enable "$SLUG" >/dev/null
forget_update_checks
fetch "$URL/wp-admin/plugins.php"
grep -q -F "action=disable-auto-update&amp;plugin=$(printf '%s' "$MAIN" | sed 's|/|%2F|')" "$TMP/body" ||
	fail "the Plugins screen doesn't show auto-updates switched on for the plugin"
printf '  Plugins screen: auto-updates on for %s, at %s again\n' "$SLUG" "$OLDER"
zip_wp eval "wp_mkdir_p( WPMU_PLUGIN_DIR ); copy( ABSPATH . '$SMOKE_PATH/update-loopback.php', WPMU_PLUGIN_DIR . '/$LOOPBACK_FILE' ) || exit( 1 );" >/dev/null
LOOPBACK=1
forget_update_checks
# WordPress's own cron event for automatic updates, due now, run by WP-Cron in the web server as on
# a real site. (Run from WP-CLI instead, the upgrade would deactivate the plugin: WordPress keeps a
# plugin active through an upgrade only in WP-Cron.) At the end of each request, WP-CLI's included,
# WordPress starts WP-Cron: it takes WP-Cron's lock and requests wp-cron.php with it, which fails
# from the container. So the lock that start left is read, and wp-cron.php requested with it, as
# the start would have.
zip_wp eval 'wp_unschedule_hook( "wp_maybe_auto_update" ); wp_schedule_single_event( time() - 60, "wp_maybe_auto_update" );' >/dev/null
lock=$(zip_wp eval 'echo get_transient( "doing_cron" );')
fetch "$URL/wp-cron.php${lock:+?doing_wp_cron=$lock}"
printf "  WP-Cron ran WordPress's automatic updates\n"
expect_installed "$NEWER" 'after the automatic update'
zip_wp eval "wp_delete_file( WPMU_PLUGIN_DIR . '/$LOOPBACK_FILE' );" >/dev/null
LOOPBACK=

step 'debug.log'
# With WP_DEBUG_LOG on, WordPress's automatic updater writes how it went there. Anything from PHP,
# or a fatal-error check that failed, fails the test.
zip_env run cli sh -c 'cat wp-content/debug.log 2>/dev/null || true' >"$TMP/debug.log" 2>/dev/null
if grep -q -E 'PHP (Fatal error|Parse error|Warning|Notice|Deprecated)|Loopback request failed|rolled back|Rollback' "$TMP/debug.log"; then
	cat "$TMP/debug.log" >&2
	fail 'debug.log holds PHP errors or a failed update (above)'
fi
grep -q -F 'Automatic plugin updates complete.' "$TMP/debug.log" ||
	fail "debug.log has no record of WordPress's automatic plugin updates"
printf "  no PHP errors; the automatic updater's own record:\n"
sed -e '/^[[:space:]]*$/d' -e 's/^\[[^]]*\] //' -e 's/^/    /' "$TMP/debug.log" | head -n 20

printf '\nupdate-test: OK\n'
