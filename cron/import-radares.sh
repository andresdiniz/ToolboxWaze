#!/usr/bin/env bash
# Wrapper: dispara a importacao de radares (estado por estado, em sequencia)
# via agendador. Uso normal: apenas 1 cron a cada minuto chamando
#   php bin/console app:scheduler:run --env=prod
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1
exec "${PHP_BIN:-php}" bin/console app:scheduler:run --only=radares-importacao --force --env=prod --no-interaction
