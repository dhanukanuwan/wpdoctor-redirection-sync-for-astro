#!/bin/sh
# Leak check: fails when forbidden text appears in the repository.
#
# The patterns are a private list, one extended regular expression per line,
# matched without regard to case. Blank lines and lines starting with # are
# ignored. The list is never committed. It is read from:
#   - the LEAK_PATTERNS environment variable (a repository secret in CI), or
#   - the file named by LEAK_PATTERNS_FILE,
#     by default ~/.config/wpdoctor/leak-patterns.txt
#
# Findings are reported by location only (file and line, or commit), so a
# public CI log never repeats the forbidden text.
#
# Usage:
#   leak-check.sh --tree          tracked files and their paths (default)
#   leak-check.sh --staged        the index, for the pre-commit hook
#   leak-check.sh --message FILE  a commit message, for the commit-msg hook
#   leak-check.sh --history       every commit: content, paths, message, author, plus ref names
#
# Set LEAK_CHECK_SKIP=1 to skip the local hooks when you don't have the list.
# CI still runs the check.

set -eu

mode=${1:---tree}

if [ "${LEAK_CHECK_SKIP:-}" = "1" ] && [ "$mode" != "--tree" ] && [ "$mode" != "--history" ]; then
	exit 0
fi

patterns=$(mktemp)
hits=$(mktemp)
trap 'rm -f "$patterns" "$patterns.raw" "$hits"' EXIT INT TERM

file=${LEAK_PATTERNS_FILE:-$HOME/.config/wpdoctor/leak-patterns.txt}
if [ -n "${LEAK_PATTERNS:-}" ]; then
	printf '%s\n' "$LEAK_PATTERNS" > "$patterns.raw"
elif [ -f "$file" ]; then
	cp "$file" "$patterns.raw"
else
	echo "leak-check: no pattern list. Set LEAK_PATTERNS, or create $file." >&2
	echo "leak-check: to skip the local hooks without a list, set LEAK_CHECK_SKIP=1." >&2
	exit 2
fi
grep -v -e '^[[:space:]]*$' -e '^[[:space:]]*#' "$patterns.raw" > "$patterns" || true
rm -f "$patterns.raw"
if [ ! -s "$patterns" ]; then
	echo "leak-check: the pattern list is empty." >&2
	exit 2
fi

found=0
report() {
	echo "leak-check: forbidden text in $1"
	found=1
}

match() { grep -q -i -E -f "$patterns"; }

# Reports each "file:line" in $hits, with a prefix.
report_hits() {
	if [ -s "$hits" ]; then
		sed "s/^/leak-check: forbidden text in $1/" "$hits"
		found=1
	fi
}

case "$mode" in
--tree)
	git grep -I -i -n -E -f "$patterns" | cut -d: -f1,2 > "$hits" || true
	report_hits ""
	if git ls-files | match; then report "a file path"; fi
	;;
--staged)
	git grep --cached -I -i -n -E -f "$patterns" | cut -d: -f1,2 > "$hits" || true
	report_hits "staged "
	if git diff --cached --name-only | match; then report "a staged file path"; fi
	;;
--message)
	if grep -v '^#' "${2:?--message needs the message file}" | match; then report "the commit message"; fi
	;;
--history)
	for commit in $(git rev-list --all); do
		if git log -1 --format='%an%n%ae%n%cn%n%ce%n%B' "$commit" | match; then report "commit $commit (message or author)"; fi
		if git grep -I -q -i -E -f "$patterns" "$commit" --; then report "commit $commit (file content)"; fi
		if git ls-tree -r --name-only "$commit" | match; then report "commit $commit (file path)"; fi
	done
	if git for-each-ref --format='%(refname)' | match; then report "a branch or tag name"; fi
	;;
*)
	echo "leak-check: unknown mode $mode" >&2
	exit 2
	;;
esac

if [ "$found" -ne 0 ]; then
	echo "leak-check: failed. The patterns are not printed; see your private list." >&2
	exit 1
fi
echo "leak-check: clean ($mode)"
