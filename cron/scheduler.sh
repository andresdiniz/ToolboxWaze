#!/usr/bin/env bash
# Cron unico do agendador (hPanel > Cron Jobs > Custom, a cada minuto):
#   * * * * * bash /home/u629736858/domains/acheireviews.com.br/public_html/wazetoolbox/cron/scheduler.sh
# Para forcar outro PHP: PHP_BIN=/opt/alt/php85/usr/bin/php bash .../cron/scheduler.sh
# Diagnostico: var/log/scheduler.heartbeat guarda a data da ultima vez que o cron chamou este script.
set -uo pipefail

export PATH="/opt/alt/php85/usr/bin:/usr/local/bin:/usr/bin:/bin:${PATH:-}"
export APP_ENV=prod
export APP_DEBUG=0

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)" || exit 1
cd "$ROOT" || exit 1
mkdir -p var/log var/scheduler

date '+%Y-%m-%d %H:%M:%S' > var/log/scheduler.heartbeat

PHP="${PHP_BIN:-$(command -v php || true)}"
if [ -z "$PHP" ] || [ ! -x "$PHP" ]; then
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] ERRO: PHP nao encontrado (defina PHP_BIN)" >> var/log/scheduler.log
    exit 1
fi

exec "$PHP" bin/console app:scheduler:run --env=prod --no-debug >> var/log/scheduler.log 2>&1