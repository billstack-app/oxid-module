#!/usr/bin/env bash
# CI only: installs the OXID database with demo data in the order the OXID web setup uses
# (Setup\Controller::dbCreate + installShopData + finish in oxideshop_ce 6.3.3 and 6.14.4):
#   database_schema.sql -> migrations -> demodata.sql -> demo data assets -> views.
#
# Needs SHOP_DIR, MODULE_DIR, DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, SHOP_URL.
#
# This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
set -euo pipefail

: "${SHOP_DIR:?}" "${MODULE_DIR:?}" "${DB_HOST:?}" "${DB_PORT:?}" "${DB_NAME:?}" "${DB_USER:?}" "${DB_PASS:?}" "${SHOP_URL:?}"

sql() {
  mysql -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USER" -p"$DB_PASS" \
    --default-character-set=utf8 --init-command="SET SESSION sql_mode=''" "$DB_NAME"
}

cd "$SHOP_DIR"

php "$MODULE_DIR/tests/ci/write-config.php" "$SHOP_DIR/source"

echo "== schema"
sql < source/Setup/Sql/database_schema.sql

echo "== migrations"
vendor/bin/oe-eshop-db_migrate migrations:migrate

echo "== demo data"
sql < vendor/oxid-esales/oxideshop-demodata-ce/src/demodata.sql
vendor/bin/oe-eshop-demodata_install

echo "== views"
vendor/bin/oe-eshop-db_views_generate

# The web setup offers to delete the Setup directory; a productive shop refuses to run with it.
rm -rf source/Setup

echo "== shop ready"
sql -e "SELECT OXID, OXACTIVE, OXPRODUCTIVE, OXDEFCURRENCY FROM oxshops; SELECT COUNT(*) AS articles FROM oxarticles;"
