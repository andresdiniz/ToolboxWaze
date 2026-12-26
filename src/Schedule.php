<?php

declare(strict_types=1);

namespace App;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Agenda unica (transport: scheduler_default). Fuso: America/Sao_Paulo.
 * Consumida por cron/messenger-worker.sh (scheduler_default + async).
 *
 * Comandos de uso manual (nao agendados): app:create-admin, app:seed-states, app:send-test-email,
 * app:test-radar-recente-email, app:test-solicitacao-email, app:email:check-template,
 * app:fila-email-status, app:import-radar-medidores-legacy.
 */
#[AsSchedule]
class Schedule implements ScheduleProviderInterface
{
    private const TZ = 'America/Sao_Paulo';

    /** SP por ultimo: e o mais pesado. */
    private const UFS = [
        'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG',
        'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SE', 'TO', 'SP',
    ];

    /** Radares: domingo a partir das 03:30, um estado a cada N minutos. */
    private const RADARES_INICIO_MIN = 210; // 03:30
    private const RADARES_PASSO_MIN = 3;

    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    public function getSchedule(): SymfonySchedule
    {
        $schedule = (new SymfonySchedule())
            ->stateful($this->cache) // executa tarefas perdidas
            ->processOnlyLastMissedRun(true); // so a ultima execucao perdida

        // Diarios
        $schedule->add(
            $this->cron('0 3 * * *', 'app:monitoring:purge'),
            $this->cron('0 7 * * *', 'app:notificacoes:validade'),
            $this->cron('10 7 * * *', 'app:notificacoes:dispositivos-expirando'),
        );

        // Semanais
        $schedule->add(
            $this->cron('0 8 * * 1', 'app:notificar-radares-vencidos'), // segunda 08:00
        );

        // Frequentes
        $schedule->add(
            $this->cron('*/5 * * * *', 'app:notificacoes:enviar'),
            $this->cron('*/15 * * * *', 'app:escolas:liberar-expiradas'),
            $this->cron('*/15 * * * *', 'app:saude:liberar-expiradas'),
        );

        // Radares: 1 UF por vez, escalonadas, domingo
        foreach (self::UFS as $i => $uf) {
            $total = self::RADARES_INICIO_MIN + $i * self::RADARES_PASSO_MIN;
            $schedule->add($this->cron(
                sprintf('%d %d * * 0', $total % 60, intdiv($total, 60)),
                'app:import-radares --uf='.$uf,
            ));
        }

        return $schedule;
    }

    private function cron(string $expression, string $command): RecurringMessage
    {
        return RecurringMessage::cron($expression, new RunCommandMessage($command), new \DateTimeZone(self::TZ));
    }
}
