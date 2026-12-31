#!/bin/sh
# Runs the checks of the definition of done (CONTRIBUTING.md), in order, and stops at the first
# that fails.
#
#   pnpm check        everything that needs no Docker
#   pnpm check:full   the same, then starts wp-env and runs the PHPUnit integration suite (single
#                     site, then the multisite part) and the plugin smoke test; then builds the
#                     release zip, installs it in a second, clean wp-env and runs the smoke test
#                     there too
#
# Usage: sh scripts/check.sh [--full]
set -eu

cd "$(dirname "$0")/.."
PNPM=${PNPM:-pnpm}
export PNPM

FULL=no
case ${1:-} in
--full) FULL=yes ;;
'') ;;
*)
	printf 'usage: sh scripts/check.sh [--full]\n' >&2
	exit 2
	;;
esac

run() {
	name=$1
	shift
	printf '\n\033[1m>> %s\033[0m\n' "$name"
	if ! "$@"; then
		printf '\ncheck: FAIL: %s\n' "$name" >&2
		exit 1
	fi
}

run 'Leak check, working tree' sh scripts/leak-check.sh --tree
run 'Leak check, staged changes' sh scripts/leak-check.sh --staged
run 'Prettier' $PNPM lint
run 'Contract copy equals the packages repository' $PNPM contract:check
run 'Version and requirements agree in every file' $PNPM version:check
run 'Script tests' $PNPM test:scripts
run 'PHP_CodeSniffer (WPCS, PHPCompatibilityWP)' $PNPM lint:php
run 'PHPStan' $PNPM stan
run 'PHPUnit, unit suite' $PNPM test:php

if [ "$FULL" = yes ]; then
	run 'Start wp-env' $PNPM wp-env start
	run 'PHPUnit, integration suite' $PNPM test:php:integration
	run 'PHPUnit, integration suite on multisite' $PNPM test:php:multisite
	run 'Plugin smoke test' sh scripts/smoke-plugin.sh
	run 'Release zip, installed in a clean wp-env, smoke test' sh scripts/smoke-zip.sh
fi

printf '\ncheck: OK\n'
