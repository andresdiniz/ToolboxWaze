# Deploy — ToolboxWaze (Hostinger)

## Variaveis de ambiente no servidor

Crie o arquivo `.env.local` na raiz do projeto no servidor (nunca commitar):

```dotenv
APP_ENV=prod
APP_DEBUG=0
# DATABASE_URL, APP_SECRET, MAILER_DSN, tokens etc. ficam aqui
```

Sem o `.env.local`, o servidor usa os valores do `.env` do repositorio.

## Deploy (um comando)

Na raiz do projeto no servidor:

```bash
bash deploy-hostinger.sh
```

O script executa: `git pull`, `composer install --no-dev --optimize-autoloader --no-scripts`,
`importmap:install`, `asset-map:compile` e `cache:clear` (em `--env=prod`).

Por que `--no-scripts`: a Hostinger desabilita `proc_open`, entao os scripts automaticos do Composer
(`cache:clear`, `importmap:install`) falham dentro do `composer`. O script roda esses comandos a parte.

Se o PHP do CLI nao for o correto, use `PHP_BIN=/opt/alt/php85/usr/bin/php bash deploy-hostinger.sh`.

## Agendador (um unico cron)

Todas as tarefas agendadas ficam em `src/Scheduler/ScheduleRegistry.php` e rodam pelo comando
`app:scheduler:run`. No hPanel (Avancado > Cron Jobs), crie **um** cron do tipo Custom, a cada minuto:

```
* * * * * bash /home/u629736858/domains/acheireviews.com.br/public_html/wazetoolbox/cron/scheduler.sh
```

O `cron/scheduler.sh` chama o agendador e grava a saida em `var/log/scheduler.log`
(o redirecionamento `>>` nao pode ser digitado direto no hPanel).
Para usar outro PHP: `PHP_BIN=/opt/alt/php85/usr/bin/php` no ambiente do cron, ou edite o script.

Tipos de job (em `ScheduledJob`):

- `every('nome', minutos, comandos)`
- `dailyAt('nome', 'HH:MM', comandos)`
- `weeklyAt('nome', 'dom', 'HH:MM', comandos)` (dia: seg|ter|qua|qui|sex|sab|dom ou 1..7)

Comandos uteis:

```bash
php bin/console app:scheduler:run --list
php bin/console app:scheduler:run --only=radares-importacao --force
```

Estado em `var/scheduler/state.json`; cada job tem lock proprio em `var/scheduler/*.lock`.
Horarios em America/Sao_Paulo.

## Checklist de deploy

- [ ] `.env.local` com `APP_ENV=prod` e `APP_DEBUG=0` no servidor
- [ ] `bash deploy-hostinger.sh` executado sem erro
- [ ] Permissoes de escrita em `var/` (`chmod -R 775 var/`)
- [ ] Cron unico do agendador cadastrado (a cada minuto)
- [ ] Crons antigos removidos (messenger:consume avulso, import-radares agendado)
- [ ] E-mail configurado em `.env.local` (`MAILER_DSN=smtp://...`)
