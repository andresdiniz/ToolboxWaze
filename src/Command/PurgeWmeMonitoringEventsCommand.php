<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Retencao da telemetria do userscript WME (LGPD): apaga eventos antigos em lotes.
 * Exemplo de cron diario: php bin/console app:monitoring:purge-wme --days=90
 */
#[AsCommand(name: 'app:monitoring:purge-wme', description: 'Apaga eventos de telemetria do userscript WME mais antigos que N dias.')]
final class PurgeWmeMonitoringEventsCommand extends Command
{
    private const BATCH = 5000;

    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Retencao em dias', '90');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = max(1, (int) $input->getOption('days'));
        $limite = (new \DateTimeImmutable(sprintf('-%d days', $days)))->format('Y-m-d H:i:s');

        $total = 0;
        do {
            $apagados = (int) $this->db->executeStatement(
                sprintf('DELETE FROM monitoring_event WHERE page = ? AND created_at < ? LIMIT %d', self::BATCH),
                ['wme-userscript', $limite]
            );
            $total += $apagados;
        } while ($apagados === self::BATCH);

        $output->writeln(sprintf('%d eventos removidos (anteriores a %s).', $total, $limite));

        return Command::SUCCESS;
    }
}
