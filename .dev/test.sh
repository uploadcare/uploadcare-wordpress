#!/bin/sh
# Run the integration suite inside the Docker dev environment (creates the test DB on first run).
# Usage: .dev/test.sh [phpunit args]
set -e
cd "$(dirname "$0")"
docker compose up -d db wordpress >/dev/null
docker compose exec -T db mariadb -uroot -proot -e "CREATE DATABASE IF NOT EXISTS wordpress_test" >/dev/null
exec docker compose run --rm -T -w /var/www/html/wp-content/plugins/uploadcare --entrypoint php cli vendor/bin/phpunit "$@"
