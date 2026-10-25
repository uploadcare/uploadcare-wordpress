#!/usr/bin/env bash
# Builds a production zip at ./uploadcare.zip (assets built, uploader vendored, dev files excluded).
set -euo pipefail
cd "$(dirname "$0")/.."
npm run vendor:uploader
npm run build
rm -rf /tmp/uploadcare-dist && mkdir -p /tmp/uploadcare-dist/uploadcare
rsync -a --exclude-from=.distignore ./ /tmp/uploadcare-dist/uploadcare/
( cd /tmp/uploadcare-dist && zip -qr uploadcare.zip uploadcare )
mv /tmp/uploadcare-dist/uploadcare.zip ./uploadcare.zip
echo "Built uploadcare.zip ($(du -h uploadcare.zip | cut -f1))"
