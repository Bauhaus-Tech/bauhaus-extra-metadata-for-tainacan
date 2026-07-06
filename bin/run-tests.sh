#!/usr/bin/env bash
#
# Runs the plugin's unit tests. Installs dev dependencies (PHPUnit) on first run.
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

if [ ! -f vendor/bin/phpunit ]; then
	echo "Installing dev dependencies..."
	composer install
fi

exec vendor/bin/phpunit "$@"
