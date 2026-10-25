#!/bin/sh
# Throwaway WordPress for upgrade tests on localhost:8890. Usage: .dev/upgrade-env.sh <compose args>, e.g. "run --rm -T cli plugin list"
cd "$(dirname "$0")" && exec docker compose -p ucupgrade -f docker-compose.upgrade.yml "$@"
