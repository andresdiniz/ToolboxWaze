#!/usr/bin/env bash
# Cron unico do agendador (hPanel > Cron Jobs > Custom, a cada minuto):
#   * * * * * bash /home/u629736858/domains/acheireviews.com.br/public_html/wazetoolbox/cron/scheduler.sh
# Para outro PHP: PHP_BIN=/opt/alt/php85/usr/bin/php
set -uo pipefail

cd "$(dirname "$0")/.." || exit 1
mkdir -p var/log

exec "${PHP_BIN:-php}" bin/console app:scheduler:run --env=prod --no-debug >> var/log/scheduler.log 2>&1
