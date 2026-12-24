<?php

declare(strict_types=1);

namespace App\Scheduler;

/**
 * Catalogo unico de jobs: TODOS os comandos agendados e seus prazos ficam aqui.
 * Fuso: America/Sao_Paulo.
 *
 * every(nome, minutos, comandos, grupo?)
 * dailyAt(nome, 'HH:MM', comandos, grupo?)
 * weeklyAt(nome, dia, 'HH:MM', comandos, grupo?)  dia: seg|ter|qua|qui|sex|sab|dom ou 1..7 (1=segunda)
 *
 * Cada comando: [nome, [argumentos/opcoes]]. Rodam em sequencia dentro do job.
 * Jobs com o mesmo grupo compartilham o lock: so um roda por vez; os outros esperam na fila.
 *
 * Comandos de uso manual (nao agendados): app:create-admin, app:seed-states, app:send-test-email,
 * app:test-radar-recente-email, app:test-solicitacao-email, app:email:check-template,
 * app:fila-email-status, app:import-radar-medidores-legacy.
 */
final class ScheduleRegistry
{
    /** Grupo da importacao de radares: 1 estado por vez. */
    public const GRUPO_RADARES = 'radares-importacao';

    /** SP por ultimo: e o mais pesado e nao deve atrasar os demais estados. */
    private const UFS = [
        'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG',
        'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SE', 'TO', 'SP',
    ];

    /** @return list<ScheduledJob> */
    public function jobs(): array
    {
        $jobs = [
            // ── Diarios ──────────────────────────────────────────────────────
            ScheduledJob::dailyAt('monitoring-purge', '03:00', [
                ['app:monitoring:purge'],
            ]),
            ScheduledJob::dailyAt('api-log-purge', '03:05', [
                ['app:api-log:purge', ['--days' => 30]],
            ]),
            ScheduledJob::dailyAt('notificacoes-validade', '07:00', [
                ['app:notificacoes:validade'],
            ]),
            ScheduledJob::dailyAt('notificacoes-dispositivos', '07:10', [
                ['app:notificacoes:dispositivos-expirando'],
            ]),
            ScheduledJob::dailyAt('radares-vencidos', '08:00', [
                ['app:notificar-radares-vencidos'],
            ]),

            // ── Frequentes ───────────────────────────────────────────────────
            ScheduledJob::every('notificacoes-enviar', 5, [
                ['app:notificacoes:enviar'],
            ]),
            ScheduledJob::every('reservas-escolas-liberar', 15, [
                ['app:escolas:liberar-expiradas'],
            ]),
            ScheduledJob::every('reservas-saude-liberar', 15, [
                ['app:saude:liberar-expiradas'],
            ]),

            // Fila Messenger (e-mails, importacoes assincronas). Bloqueia ~50s.
            ScheduledJob::every('messenger-async', 1, [
                ['messenger:consume', ['receivers' => ['async'], '--time-limit' => 50, '--memory-limit' => '128M']],
            ]),

            // ── Importacoes pesadas (descomente e ajuste prazo quando for usar) ──
            // ScheduledJob::weeklyAt('import-escolas', 'sab', '02:00', [['app:import-escolas']], 'importacoes'),
            // ScheduledJob::weeklyAt('import-escola-inep', 'sab', '02:30', [['app:import-escola-inep']], 'importacoes'),
            // ScheduledJob::weeklyAt('import-saude', 'sab', '03:00', [['app:import-saude']], 'importacoes'),
            // ScheduledJob::weeklyAt('import-fuel-resellers', 'sab', '03:30', [['app:import-fuel-resellers']], 'importacoes'),
        ];

        // ── Radares: semanal (dom 03:30), 1 job por UF, 1 estado por vez ─────
        // Todos ficam vencidos no mesmo horario; o lock do grupo faz rodar um de cada vez,
        // na ordem da lista (SP por ultimo). Fica por ultimo na lista por ser o job mais longo.
        foreach (self::UFS as $uf) {
            $jobs[] = ScheduledJob::weeklyAt(
                'radares-importacao-' . strtolower($uf),
                'dom',
                '03:30',
                [['app:import-radares', ['--uf' => [$uf]]]],
                self::GRUPO_RADARES,
            );
        }

        return $jobs;
    }
}
