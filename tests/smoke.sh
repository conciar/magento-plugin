#!/usr/bin/env bash
# Installs dist/ConciarMagento.zip in a real Magento and uses it against a pretended Conciar
# (tests/conciar.php): with Composer, and unzipped in app/code. Needs PHP, Composer, MySQL and
# OpenSearch. Usage, after scripts/build.sh v0.0.1:
#   DB_HOST=127.0.0.1 DB_USER=root DB_PASSWORD=root SEARCH_HOST=127.0.0.1 tests/smoke.sh 2.4.9
# SHOP_DIR can have a Magento of that version, not installed yet, to save downloading it.
# INVENTORY=off installs it without Magento's inventory modules, as some shops have it.
# The database "conciar_smoke" is emptied. Magento comes from mirror.mage-os.org, which needs no keys.
set -euo pipefail

version="${1:?Usage: tests/smoke.sh <Magento version>}"
here="$(cd "$(dirname "$0")/.." && pwd)"
shop="${SHOP_DIR:-$(mktemp -d)/shop}"
export COMPOSER_MEMORY_LIMIT=-1 PHP_CLI_SERVER_WORKERS=3
magento() { php -d memory_limit=2G bin/magento "$@"; }
sql() { php -r '$p = new PDO("mysql:host=" . getenv("DB_HOST"), getenv("DB_USER"), getenv("DB_PASSWORD")); foreach (explode(";", $argv[1]) as $q) { $p->exec($q); }' "$1"; }
step() { echo; echo "== $*"; }

step "Magento $version"
[ -f "$shop/composer.json" ] || composer create-project -q --no-install --repository-url=https://mirror.mage-os.org/ magento/project-community-edition "$shop" "$version"
cd "$shop"
# Magento pins packages with known problems, which Composer then refuses. This shop is thrown away.
composer config policy.advisories.block false 2>/dev/null || true
composer config audit.block-insecure false 2>/dev/null || true
composer config --no-plugins allow-plugins true
composer config repositories.conciar "{\"type\": \"artifact\", \"url\": \"$here/dist\"}"
composer install -q --no-interaction --no-progress
composer require -q --no-interaction --no-progress "conciar/magento-plugin:*"

step "Install with the module in it"
off=()
if [ "${INVENTORY:-on}" = off ]; then
    off=(--disable-modules="$(grep -ho 'module name="Magento_Inventory[A-Za-z]*"' vendor/magento/*/etc/module.xml | cut -d'"' -f2 | sort -u | paste -sd, -)")
fi
sql "DROP DATABASE IF EXISTS conciar_smoke; CREATE DATABASE conciar_smoke"
password="Aa1$(php -r 'echo bin2hex(random_bytes(8));')"
magento setup:install -q --base-url=http://127.0.0.1:8082/ --backend-frontname=admin --db-host="$DB_HOST" --db-name=conciar_smoke --db-user="$DB_USER" --db-password="$DB_PASSWORD" \
    --search-engine=opensearch --opensearch-host="$SEARCH_HOST" --opensearch-port=9200 --opensearch-index-prefix="smoke${version//[^0-9]/}" \
    --admin-firstname=A --admin-lastname=B --admin-email=admin@example.test --admin-user=admin --admin-password="$password" --currency=EUR --timezone=Europe/Amsterdam --use-rewrites=1 ${off[@]+"${off[@]}"}
magento setup:db:status
php -r '$f = "app/etc/env.php"; $c = include $f; $c["conciar"]["api_url"] = "http://127.0.0.1:8095"; file_put_contents($f, "<?php\nreturn " . var_export($c, true) . ";\n");'

step "Production mode"
magento deploy:mode:set -q --skip-compilation production
magento setup:di:compile -q
magento setup:static-content:deploy -q -f -j 2 en_US
ls pub/static/frontend/Magento/luma/en_US/Conciar_Connect/js/view >/dev/null
grep -q conciar pub/static/frontend/Magento/luma/en_US/css/styles-m.css

rm -f "$(php -r 'echo sys_get_temp_dir();')/conciar-test.json"
php -S 127.0.0.1:8095 "$here/tests/conciar.php" >/dev/null 2>&1 & conciar=$!
php -d memory_limit=1G -S 127.0.0.1:8082 -t pub/ phpserver/router.php >/dev/null 2>&1 & web=$!
trap 'kill $conciar $web 2>/dev/null || true' EXIT
sleep 2

step "Use it"
php -d memory_limit=1G "$here/tests/smoke.php"
if grep -hE 'Conciar' var/log/*.log 2>/dev/null | grep -E '\.(WARNING|ERROR|CRITICAL)'; then
    echo "The module caused messages in the log (above)." >&2
    exit 1
fi

step "Upgrade"
magento setup:upgrade -q
magento setup:db:status

step "Uninstall with Composer"
magento module:uninstall --remove-data -n Conciar_Connect
test ! -e vendor/conciar/magento-plugin
php "$here/tests/smoke.php" gone

step "From the zip, in app/code"
mkdir -p app/code/Conciar/Connect
(cd app/code/Conciar/Connect && php -r '$z = new ZipArchive(); $z->open($argv[1]); $z->extractTo(".");' "$here/dist/ConciarMagento.zip")
magento module:enable -q Conciar_Connect
magento setup:upgrade -q
magento setup:di:compile -q
magento module:status Conciar_Connect

step "Remove it from app/code"
magento module:disable Conciar_Connect
magento setup:upgrade -q
php "$here/tests/smoke.php" gone zip
rm -r app/code/Conciar
magento setup:di:compile -q
magento setup:db:status
echo
echo OK
