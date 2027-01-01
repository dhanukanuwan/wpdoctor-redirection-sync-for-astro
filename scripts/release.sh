#!/bin/sh
# Creates the GitHub release of the version in package.json, as the Release workflow does once the
# "Version packages" pull request is merged:
#
#   - the tag v<version>, made by GitHub on the commit being released (GITHUB_SHA)
#   - the release zip, wpdoctor-redirection-sync-for-astro.zip, attached (scripts/build-plugin-zip.sh,
#     which fails if the version or the requirements disagree between files)
#   - the version's section of CHANGELOG.md as the notes (scripts/release-notes.mjs)
#
# A version already released, and 0.0.0, are left alone, so the workflow can run on every push to
# main. A published release is made only in GitHub Actions, on main. With --draft the release is a
# draft, which GitHub creates no tag for and the plugin's updater never offers: a dry run, allowed
# from any branch. A draft of the same version from an earlier dry run is replaced.
#
# Usage: sh scripts/release.sh [--draft]
# Environment: GH_TOKEN for gh; GITHUB_REPOSITORY, GITHUB_REF and GITHUB_SHA as Actions sets them
# (outside Actions: the gh repository, the branch, and HEAD). NODE (default node).
set -eu

cd "$(dirname "$0")/.."

SLUG=wpdoctor-redirection-sync-for-astro
NODE=${NODE:-node}
ZIP=dist/$SLUG.zip

fail() {
	printf 'release: FAIL: %s\n' "$1" >&2
	exit 1
}

DRAFT=no
case ${1:-} in
--draft) DRAFT=yes ;;
'') ;;
*)
	printf 'usage: sh scripts/release.sh [--draft]\n' >&2
	exit 2
	;;
esac

REPO=${GITHUB_REPOSITORY:-$(gh repo view --json nameWithOwner --jq .nameWithOwner)}
REF=${GITHUB_REF:-refs/heads/$(git rev-parse --abbrev-ref HEAD)}
SHA=${GITHUB_SHA:-$(git rev-parse HEAD)}

if [ "$DRAFT" = no ] && { [ "${GITHUB_ACTIONS:-}" != true ] || [ "$REF" != refs/heads/main ]; }; then
	fail "a published release is made only by the Release workflow on main, not from $REF here; --draft makes a dry run"
fi

version=$("$NODE" -p 'JSON.parse(require("fs").readFileSync("package.json", "utf8")).version')
TAG=v$version
if [ "$version" = 0.0.0 ]; then
	printf 'release: version 0.0.0, nothing to release yet\n'
	exit 0
fi

TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
trap 'exit 130' INT TERM

if [ "$DRAFT" = no ] && gh api "repos/$REPO/git/ref/tags/$TAG" >/dev/null 2>&1; then
	if gh api "repos/$REPO/releases/tags/$TAG" >/dev/null 2>&1; then
		printf 'release: %s is already released\n' "$TAG"
		exit 0
	fi
	fail "the tag $TAG exists without a release. Delete the tag, or create its release by hand, then run this again"
fi

"$NODE" scripts/release-notes.mjs "$version" >"$TMP/notes.md" || fail "no release notes for $version"
sh scripts/build-plugin-zip.sh

if [ "$DRAFT" = yes ]; then
	# The drafts of this version from earlier dry runs. Published releases are never touched.
	for id in $(gh api "repos/$REPO/releases" --paginate --jq ".[] | select(.draft and .tag_name == \"$TAG\") | .id"); do
		gh api --method DELETE "repos/$REPO/releases/$id" >/dev/null
		printf 'release: deleted the earlier draft of %s (release %s)\n' "$TAG" "$id"
	done
	gh release create "$TAG" "$ZIP" --repo "$REPO" --target "$SHA" --title "$TAG" --notes-file "$TMP/notes.md" --draft >/dev/null
else
	gh release create "$TAG" "$ZIP" --repo "$REPO" --target "$SHA" --title "$TAG" --notes-file "$TMP/notes.md" >/dev/null
fi

# What GitHub made, read back: the release, its notes, its zip, and (published) the zip's address,
# which the updater accepts only in this form. A new release can take a few seconds to be listed.
draft_json=false
[ "$DRAFT" = yes ] && draft_json=true
attempt=1
while :; do
	gh api "repos/$REPO/releases" --paginate \
		--jq ".[] | select(.draft == $draft_json and .tag_name == \"$TAG\")" >"$TMP/release.json"
	grep -q '"id"' "$TMP/release.json" && break
	[ "$attempt" -lt 10 ] || fail "GitHub does not list the release it just made, $TAG"
	attempt=$((attempt + 1))
	sleep 3
done
"$NODE" -e '
const [file, notesFile, repo, tag, sha, draft, slug] = process.argv.slice(1);
const fs = require("fs");
const fail = (message) => { console.error(`release: FAIL: ${message}`); process.exit(1); };
// One release per line; more than one of this version and kind is a mistake.
const releases = fs.readFileSync(file, "utf8").split("\n").filter((line) => line.trim() !== "").map((line) => JSON.parse(line));
if (releases.length !== 1) fail(`GitHub lists ${releases.length} ${draft === "yes" ? "draft " : ""}releases ${tag}, expected 1`);
const [release] = releases;
if (release.target_commitish !== sha) fail(`the release targets ${release.target_commitish}, expected ${sha}`);
if ((release.body ?? "").trim() !== fs.readFileSync(notesFile, "utf8").trim()) fail("the release notes are not the changelog section");
const zips = release.assets.filter((asset) => asset.name === `${slug}.zip`);
if (zips.length !== 1 || release.assets.length !== 1) fail(`the release carries ${release.assets.map((asset) => asset.name).join(", ") || "nothing"}, expected ${slug}.zip alone`);
const expected = `https://github.com/${repo}/releases/download/${tag}/${slug}.zip`;
if (draft === "no" && zips[0].browser_download_url !== expected) fail(`the zip is at ${zips[0].browser_download_url}, expected ${expected}`);
console.log(`release: ${draft === "yes" ? "draft " : ""}${tag} on ${sha.slice(0, 7)}, ${zips[0].size} bytes of zip: ${release.html_url}`);
' "$TMP/release.json" "$TMP/notes.md" "$REPO" "$TAG" "$SHA" "$DRAFT" "$SLUG"
