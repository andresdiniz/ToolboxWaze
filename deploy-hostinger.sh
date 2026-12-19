#!/usr/bin/env bash
# Deploy na Hostinger (proc_open desabilitado: scripts do Composer nao rodam).
# Uso, na raiz do projeto no servidor:
#   bash deploy-hostinger.sh

set -euo pipefail

cd "$(dirname "$0")"

PHP_BIN="${PHP_BIN:-php}"

echo "==> git pull"
git pull

echo "==> composer install (--no-dev, --no-scripts)"
composer install --no-dev --optimize-autoloader --no-scripts

echo "==> importmap:install"
"$PHP_BIN" bin/console importmap:install --env=prod

echo "==> asset-map:compile"
"$PHP_BIN" bin/console asset-map:compile --env=prod

echo "==> cache:clear"
rm -rf var/cache/prod
"$PHP_BIN" bin/console cache:clear --env=prod

echo "==> Deploy concluido."
