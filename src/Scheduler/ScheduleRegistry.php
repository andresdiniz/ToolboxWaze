<?php

declare(strict_types=1);

namespace App\Scheduler;

/**
 * Catalogo de jobs. Fuso: America/Sao_Paulo.
 * every(nome, minutos, comandos)
 * dailyAt(nome, 'HH:MM', comandos)
 * weeklyAt(nome, dia, 'HH:MM', comandos)  dia: seg|ter|qua|qui|sex|sab|dom ou 1..7 (1=segunda)
 * Cada comando: [nome, [argumentos/opcoes]]. Rodam em sequencia.
 */
final class ScheduleRegistry
{
    private const UFS = [
        'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG',
        'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO',
    ];

    /** @return list<ScheduledJob> */
    public function jobs(): array
    {
        return [
            ScheduledJob::dailyAt('monitoring-purge', '03:00', [
                ['app:monitoring:purge'],
            ]),

            // Radares: semanal (dia e horario ajustaveis), estado por estado, em sequencia
            ScheduledJob::weeklyAt('radares-importacao', 'dom', '03:30', array_map(
                static fn (string $uf): array => ['app:import-radares', ['--uf' => [$uf]]],
                self::UFS,
            )),

            ScheduledJob::dailyAt('notificacoes-validade', '07:00', [
                ['app:notificacoes:validade'],
            ]),
            ScheduledJob::dailyAt('notificacoes-dispositivos', '07:10', [
                ['app:notificacoes:dispositivos-expirando'],
            ]),
            ScheduledJob::dailyAt('radares-vencidos', '08:00', [
                ['app:notificar-radares-vencidos'],
            ]),

            ScheduledJob::every('notificacoes-enviar', 5, [
                ['app:notificacoes:enviar'],
            ]),
            ScheduledJob::every('reservas-liberar-expiradas', 15, [
                ['app:escolas:liberar-expiradas'],
                ['app:saude:liberar-expiradas'],
            ]),

            // Fila Messenger (e-mails, importacoes assincronas). Deixe por ultimo: bloqueia ~50s.
            ScheduledJob::every('messenger-async', 1, [
                ['messenger:consume', ['receivers' => ['async'], '--time-limit' => 50, '--memory-limit' => '128M']],
            ]),
        ];
    }
}
