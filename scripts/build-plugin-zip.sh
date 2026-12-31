#!/bin/sh
# Builds the release zip: dist/wpdoctor-astro-headless-bridge.zip, with
# wpdoctor-astro-headless-bridge/ as its top folder, so WordPress installs it into that folder and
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
# Usage: sh scripts/build-plugin-zip.sh
# Environment: NODE (default node), COMPOSER (default composer).
set -eu

cd "$(dirname "$0")/.."

SLUG=wpdoctor-astro-headless-bridge
NODE=${NODE:-node}
COMPOSER=${COMPOSER:-composer}
OUT=$(pwd)/dist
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

# The autoloader, with none of the development packages.
cp composer.lock "$DEST/"
"$COMPOSER" install --working-dir="$DEST" --no-dev --classmap-authoritative --no-interaction --no-progress --quiet ||
	fail 'composer install --no-dev failed'
rm -f "$DEST/composer.lock"

mkdir -p "$OUT"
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

printf 'build-plugin-zip: %s, version %s, %s files, %s bytes\n' "dist/$SLUG.zip" "$version" \
	"$(grep -c -v '/$' "$STAGE/entries")" "$(wc -c <"$ZIP" | tr -d ' ')"
