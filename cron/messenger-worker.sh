#!/usr/bin/env bash
# Novo cron (substitui cron/scheduler.sh; NAO deixe os dois ativos):
#   * * * * * bash /home/u629736858/domains/acheireviews.com.br/public_html/wazetoolbox/cron/messenger-worker.sh
# Consome a agenda (scheduler_default) e a fila (async). flock impede dois workers ao mesmo tempo.
# Heartbeat: var/log/scheduler.heartbeat. Log: var/log/messenger-worker.log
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
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] ERRO: PHP nao encontrado (defina PHP_BIN)" >> var/log/messenger-worker.log
    exit 1
fi

CMD=("$PHP" bin/console messenger:consume scheduler_default async --time-limit=55 --memory-limit=128M --env=prod --no-debug)

if command -v flock >/dev/null 2>&1; then
    exec flock -n var/scheduler/worker.lock "${CMD[@]}" >> var/log/messenger-worker.log 2>&1
fi

exec "${CMD[@]}" >> var/log/messenger-worker.log 2>&1
