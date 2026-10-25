#!/bin/sh
# Run WP-CLI against the dev site: ./wp.sh plugin list
cd "$(dirname "$0")" && exec docker compose run --rm -T cli "$@"
