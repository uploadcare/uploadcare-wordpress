#!/bin/sh
# Real upgrade test: fresh WordPress (localhost:8890) → Uploadcare v3.1.0 from WordPress.org with realistic
# media and posts → in-place upgrade to the current build → compare every image before and after.
# Usage: .dev/upgrade-test.sh   (needs Docker; uses Uploadcare's public demo project)
set -e
cd "$(dirname "$0")"
ROOT="$(cd .. && pwd)"
ENV=./upgrade-env.sh
OUT="$(mktemp -d)"
wp() { $ENV run --rm -T cli "$@" 2>&1 | grep -v ' Container '; }

echo "== Fresh WordPress"
$ENV down -v >/dev/null 2>&1 || true
$ENV up -d db wordpress >/dev/null 2>&1
for i in $(seq 1 60); do curl -s -o /dev/null -w "%{http_code}" http://localhost:8890/ | grep -qE "200|302" && break; sleep 2; done
wp core install --url=http://localhost:8890 --title="UC v3 upgrade" --admin_user=admin --admin_password=password --admin_email=admin@example.com --skip-email >/dev/null
wp rewrite structure '/%postname%/' >/dev/null

echo "== Install Uploadcare v3.1.0 and create v3 media and posts"
wp plugin install uploadcare --version=3.1.0 --activate | tail -1
$ENV cp "$ROOT/.dev/upgrade/create-v3-data.php" wordpress:/var/www/html/create-v3-data.php >/dev/null 2>&1
wp eval-file /var/www/html/create-v3-data.php
python3 -I "$ROOT/.dev/upgrade/snapshot.py" "$OUT/v3.json" v3-block v3-core

echo "== Upgrade in place to the current build"
(cd "$ROOT" && rm -f uploadcare.zip && npm run zip >/dev/null 2>&1)
$ENV cp "$ROOT/uploadcare.zip" wordpress:/var/www/html/uploadcare-v4.zip >/dev/null 2>&1
$ENV exec -T -u root wordpress chown www-data /var/www/html/uploadcare-v4.zip
wp plugin install /var/www/html/uploadcare-v4.zip --force | tail -1
curl -s -o /dev/null http://localhost:8890/   # first request runs the upgrade routine
python3 -I "$ROOT/.dev/upgrade/snapshot.py" "$OUT/v4-before-migration.json" v3-block v3-core
wp cron event run uploadcare_legacy_migrate_batch | tail -1
python3 -I "$ROOT/.dev/upgrade/snapshot.py" "$OUT/v4.json" v3-block v3-core

echo "== Results"
$ENV exec -T wordpress sh -c 'test -f wp-content/debug.log && grep -c "PHP \(Fatal\|Warning\|Deprecated\|Notice\)" wp-content/debug.log || echo 0' | sed 's/^/PHP errors\/warnings logged: /'
wp eval '$s=\Uploadcare\WP\Settings::get_all(); echo "connected=", \Uploadcare\WP\Settings::is_connected()?"yes":"no", " cdn=", \Uploadcare\WP\Settings::cdn_base(), " migration=", get_option("uploadcare_v3_migrated"), " setup_screen=", (!$s["onboarding_completed"] && !\Uploadcare\WP\Settings::is_connected())?"shown":"hidden", "\n"; foreach (get_option("uc_test_ids") as $k=>$id) { echo "  $k has_local=", get_post_meta($id,"_uploadcare_has_local",true) ?: "-", " ops=", get_post_meta($id,"_uploadcare_ops",true) ?: "-", "\n"; }'
python3 -I - "$OUT" <<'PY'
import json, sys
out = sys.argv[1]
v3, pre, v4 = (json.load(open(f"{out}/{n}.json")) for n in ("v3", "v4-before-migration", "v4"))
ok = True
for slug in v3:
    for label, snap in (("before migration", pre), ("after migration", v4)):
        a, b = v3[slug], snap[slug]
        broken = [r for r in b if r['http'] != 200]
        line = f"{slug:9} {label:17} images v3={len(a)} v4={len(b)}  broken={len(broken)}"
        if len(a) != len(b) or broken:
            ok = False
            line += "  <-- FAIL"
        print(line)
        for x, y in zip(a, b):
            if x['size'] != y['size']:
                print(f"    size changed: {x['size']} -> {y['size']}  {y['class'][:40]}")
        for r in broken:
            print(f"    broken {r['http']}: {r['src'][:100]}")
print("UPGRADE TEST:", "PASS" if ok else "FAIL")
sys.exit(0 if ok else 1)
PY
