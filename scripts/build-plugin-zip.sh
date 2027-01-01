#!/bin/sh
# Builds the release zip: dist/wpdoctor-redirection-sync-for-astro.zip, with
# wpdoctor-redirection-sync-for-astro/ as its top folder, so WordPress installs it into that folder and
# later updates replace it there.
#
#   1. Fails unless the version and the requirements are written the same everywhere
#      (scripts/sync-plugin-version.mjs --check).
#   2. Copies the files git knows of, tracked or new but not ignored, leaving out every path that
#      .distignore lists (one path per line, a file or a folder, relative to the repository root).
#   3. Runs `composer install --no-dev` in the copy, for vendor/autoload.php, then removes
#      composer.lock from it again. composer.json ships, saying what vendor/ was made from.
#   4. Zips the copy, then checks the zip: one top folder, only the files that ship (SHIPPED below),
#      and nothing of Composer's but its autoloader.
#
# Usage: sh scripts/build-plugin-zip.sh [--version=<x.y.z>] [--update-uri=<url>] [--out=<folder>]
#
# The options are for test builds, such as the dashboard update test's (scripts/update-test.sh);
# the release uses none of them. --version writes another version into the zip's plugin header,
# constant and Stable tag, --update-uri another Update URI into its header, and --out puts the zip
# in another folder than dist/. The repository's own files are never changed.
#
# Environment: NODE (default node), COMPOSER (default composer).
set -eu

cd "$(dirname "$0")/.."

SLUG=wpdoctor-redirection-sync-for-astro
NODE=${NODE:-node}
COMPOSER=${COMPOSER:-composer}
OUT=$(pwd)/dist
SET_VERSION=
SET_UPDATE_URI=

for argument in "$@"; do
	case $argument in
	--version=*) SET_VERSION=${argument#--version=} ;;
	--update-uri=*) SET_UPDATE_URI=${argument#--update-uri=} ;;
	--out=*) OUT=${argument#--out=} ;;
	*)
		printf 'usage: sh scripts/build-plugin-zip.sh [--version=<x.y.z>] [--update-uri=<url>] [--out=<folder>]\n' >&2
		exit 2
		;;
	esac
done
if [ -n "$SET_VERSION" ] && ! printf '%s\n' "$SET_VERSION" | grep -q -E '^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$'; then
	printf 'build-plugin-zip: --version must be three numbers, such as 1.2.3, not %s\n' "$SET_VERSION" >&2
	exit 2
fi
case $SET_UPDATE_URI in
'' | https://github.com/*/*) ;;
*)
	printf 'build-plugin-zip: --update-uri must be a repository on GitHub, https://github.com/<owner>/<name>, not %s\n' "$SET_UPDATE_URI" >&2
	exit 2
	;;
esac
mkdir -p "$OUT"
OUT=$(cd "$OUT" && pwd)
ZIP=$OUT/$SLUG.zip

# What the zip may hold under its top folder: these files, and what is in these folders. A new file
# or folder that ships is added here; one that doesn't is added to .distignore.
SHIPPED_FILES="$SLUG.php uninstall.php readme.txt LICENSE composer.json vendor/autoload.php"
SHIPPED_FOLDERS='src vendor/composer'
# What it must hold.
REQUIRED="$SLUG.php uninstall.php readme.txt LICENSE composer.json vendor/autoload.php src/Plugin.php src/Requirements.php"

fail() {
	printf 'build-plugin-zip: FAIL: %s\n' "$1" >&2
	exit 1
}

STAGE=$(mktemp -d)
trap 'rm -rf "$STAGE"' EXIT
trap 'exit 130' INT TERM
DEST=$STAGE/$SLUG
mkdir "$DEST"

"$NODE" scripts/sync-plugin-version.mjs --check >/dev/null || fail 'the version or the requirements disagree (above)'
version=$("$NODE" -p 'JSON.parse(require("fs").readFileSync("package.json", "utf8")).version')

# The paths .distignore leaves out, without comments and blank lines.
grep -v -e '^[[:space:]]*$' -e '^[[:space:]]*#' .distignore | sed -e 's/[[:space:]]*$//' -e 's:/*$::' >"$STAGE/distignore"

# True when the path is one .distignore lists, or is inside one.
is_distignored() {
	while IFS= read -r ignored; do
		case $1 in
		"$ignored" | "$ignored"/*) return 0 ;;
		esac
	done <"$STAGE/distignore"
	return 1
}

copied=0
git ls-files --cached --others --exclude-standard >"$STAGE/files"
while IFS= read -r file; do
	# A tracked file deleted from the working tree.
	[ -f "$file" ] || continue
	is_distignored "$file" && continue
	mkdir -p "$DEST/$(dirname "$file")"
	cp -p "$file" "$DEST/$file"
	copied=$((copied + 1))
done <"$STAGE/files"
[ "$copied" -gt 0 ] || fail 'no files to copy'

# A test build's version and Update URI, in the copy only.
replace_in_copy() {
	sed -e "$2" "$DEST/$1" >"$STAGE/replaced" && cat "$STAGE/replaced" >"$DEST/$1"
}
if [ -n "$SET_VERSION" ]; then
	replace_in_copy "$SLUG.php" "s/^\( \* Version:[[:space:]]*\).*\$/\1$SET_VERSION/"
	replace_in_copy "$SLUG.php" "s/define( 'WPDOCTOR_RSA_VERSION', '[^']*' );/define( 'WPDOCTOR_RSA_VERSION', '$SET_VERSION' );/"
	replace_in_copy readme.txt "s/^\(Stable tag:[[:space:]]*\).*\$/\1$SET_VERSION/"
	grep -q -x " \* Version: *$SET_VERSION" "$DEST/$SLUG.php" &&
		grep -q -F "define( 'WPDOCTOR_RSA_VERSION', '$SET_VERSION' );" "$DEST/$SLUG.php" &&
		grep -q -x "Stable tag: $SET_VERSION" "$DEST/readme.txt" ||
		fail "could not write version $SET_VERSION into the copy"
	version=$SET_VERSION
fi
if [ -n "$SET_UPDATE_URI" ]; then
	replace_in_copy "$SLUG.php" "s|^\( \* Update URI:[[:space:]]*\).*\$|\1$SET_UPDATE_URI|"
	grep -q -x " \* Update URI: *$SET_UPDATE_URI" "$DEST/$SLUG.php" || fail "could not write the Update URI $SET_UPDATE_URI into the copy"
fi

# The autoloader, with none of the development packages.
cp composer.lock "$DEST/"
"$COMPOSER" install --working-dir="$DEST" --no-dev --classmap-authoritative --no-interaction --no-progress --quiet ||
	fail 'composer install --no-dev failed'
rm -f "$DEST/composer.lock"

rm -f "$ZIP"
(cd "$STAGE" && zip -q -r -X "$ZIP" "$SLUG") || fail 'zip failed'

# The checks, on what the zip holds.
unzip -Z1 "$ZIP" >"$STAGE/entries" || fail "could not list $ZIP"
problems=
while IFS= read -r entry; do
	case $entry in
	"$SLUG/") continue ;;
	"$SLUG/"*) path=${entry#"$SLUG/"} ;;
	*)
		problems="$problems
  outside the top folder: $entry"
		continue
		;;
	esac
	path=${path%/}
	ships=no
	for file in $SHIPPED_FILES; do
		[ "$path" = "$file" ] && ships=yes
	done
	for folder in $SHIPPED_FOLDERS; do
		case $path in "$folder" | "$folder"/*) ships=yes ;; esac
	done
	# The folders that hold a shipped file or folder.
	case $path in vendor) ships=yes ;; esac
	[ "$ships" = yes ] || problems="$problems
  does not ship: $path"
done <"$STAGE/entries"
for file in $REQUIRED; do
	grep -q -x -F "$SLUG/$file" "$STAGE/entries" || problems="$problems
  missing: $file"
done
if [ -n "$problems" ]; then
	printf 'build-plugin-zip: the zip is wrong:%s\n' "$problems" >&2
	exit 1
fi

printf 'build-plugin-zip: %s, version %s%s, %s files, %s bytes\n' "${ZIP#"$(pwd)/"}" "$version" \
	"${SET_UPDATE_URI:+, Update URI $SET_UPDATE_URI}" "$(grep -c -v '/$' "$STAGE/entries")" "$(wc -c <"$ZIP" | tr -d ' ')"
