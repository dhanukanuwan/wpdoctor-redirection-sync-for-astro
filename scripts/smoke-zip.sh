#!/bin/sh
# Installs the release zip in a clean WordPress and runs the plugin smoke test against that copy.
#
#   1. Builds dist/wpdoctor-redirection-sync-for-astro.zip (scripts/build-plugin-zip.sh).
#   2. Starts the second wp-env, .wp-env.zip.json, on http://localhost:8891: the same WordPress,
#      PHP and Redirection as .wp-env.json, without this repository mapped in as the plugin. dist/
#      and tests/smoke/ are mapped into wp-content instead, outside the plugins folder.
#   3. Resets its database, installs the zip with `wp plugin install`, as Plugins → Add New →
#      Upload Plugin does, and checks the installed copy: its folder, its version, and no
#      development files in it.
#   4. Runs scripts/smoke-plugin.sh against it.
#
# The environment keeps running afterwards. Stop it with:
#   pnpm wp-env --config=.wp-env.zip.json stop
#
# Usage: sh scripts/smoke-zip.sh
# Environment: WP_ENV (default node_modules/.bin/wp-env), NODE (default node), and what
# build-plugin-zip.sh reads. WP_ENV_PHP_VERSION picks the PHP version, as for the first wp-env.
set -eu

cd "$(dirname "$0")/.."

SLUG=wpdoctor-redirection-sync-for-astro
WP_ENV=${WP_ENV:-node_modules/.bin/wp-env}
NODE=${NODE:-node}
CONFIG=.wp-env.zip.json
URL=http://localhost:8891
# Where .wp-env.zip.json maps dist/ and tests/smoke/, relative to WordPress in the cli container.
DIST_PATH=wp-content/wpdoctor-dist
SMOKE_PATH=wp-content/wpdoctor-smoke

fail() {
	printf 'smoke-zip: FAIL: %s\n' "$1" >&2
	exit 1
}

step() {
	printf '\n== %s\n' "$1"
}

zip_env() {
	"$WP_ENV" --config="$CONFIG" "$@"
}

# Runs WP-CLI in the second wp-env, with wp-env's progress lines hidden unless it fails.
zip_wp() {
	if ! zip_env run cli wp "$@" 2>"$STDERR"; then
		grep -v -e '^ℹ Starting' -e '^✔ Ran' -e '^$' "$STDERR" >&2 || true
		fail "command failed in the zip's wp-env: wp $*"
	fi
}

STDERR=$(mktemp)
trap 'rm -f "$STDERR"' EXIT
trap 'exit 130' INT TERM

step 'The same WordPress as .wp-env.json'
# Everything but the port, the mappings and the plugin itself must match the first wp-env.
"$NODE" -e '
const fs = require("fs");
const [dev, zip] = [".wp-env.json", ".wp-env.zip.json"].map((file) => JSON.parse(fs.readFileSync(file, "utf8")));
const pick = (config) => JSON.stringify({
	core: config.core,
	phpVersion: config.phpVersion,
	testsEnvironment: config.testsEnvironment,
	config: config.config,
	plugins: (config.plugins ?? []).filter((plugin) => plugin !== "."),
});
if (pick(dev) !== pick(zip)) {
	console.error("smoke-zip: FAIL: .wp-env.zip.json must have the WordPress, PHP, Redirection and wp-config of .wp-env.json");
	console.error("  .wp-env.json:     " + pick(dev));
	console.error("  .wp-env.zip.json: " + pick(zip));
	process.exit(1);
}
'
printf '  WordPress, PHP, Redirection and wp-config agree\n'

step 'Build the zip'
sh scripts/build-plugin-zip.sh
version=$("$NODE" -p 'JSON.parse(require("fs").readFileSync("package.json", "utf8")).version')

step "Start the zip's wp-env"
zip_env start >/dev/null 2>"$STDERR" || {
	cat "$STDERR" >&2
	fail "could not start the zip's wp-env ($CONFIG)"
}
zip_env clean development >/dev/null 2>"$STDERR" || {
	cat "$STDERR" >&2
	fail "could not reset the zip's wp-env database"
}
printf '  %s, with a fresh database\n' "$URL"

step 'Install the zip'
# --force replaces a copy left by an earlier run.
zip_wp plugin install "$DIST_PATH/$SLUG.zip" --force >/dev/null
installed=$(zip_wp plugin get "$SLUG" --field=version)
[ "$installed" = "$version" ] || fail "the installed plugin is version $installed, expected $version"
folder=$(zip_wp eval "echo wp_normalize_path( WP_PLUGIN_DIR . '/$SLUG' ), is_link( WP_PLUGIN_DIR . '/$SLUG' ) ? ' (a link)' : '';")
case $folder in
*"/wp-content/plugins/$SLUG") ;;
*) fail "the plugin is installed in $folder, expected wp-content/plugins/$SLUG" ;;
esac
left=$(zip_wp eval "foreach ( array( 'tests', 'scripts', 'node_modules', '.git', 'composer.lock', 'package.json', 'vendor/bin', 'vendor/phpunit' ) as \$path ) { if ( file_exists( WP_PLUGIN_DIR . '/$SLUG/' . \$path ) ) { echo \$path, ' '; } }")
[ -z "$left" ] || fail "the installed copy holds development files: $left"
printf '  version %s in wp-content/plugins/%s, with no development files\n' "$installed" "$SLUG"

step 'Smoke test, against the installed copy'
WP_ENV_CONFIG=$CONFIG WP_URL=$URL SMOKE_FILES=$SMOKE_PATH sh scripts/smoke-plugin.sh
