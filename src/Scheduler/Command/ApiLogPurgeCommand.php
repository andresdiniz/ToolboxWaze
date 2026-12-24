<?php

declare(strict_types=1);

namespace App\Scheduler\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:api-log:purge',
    description: 'Remove registros de api_request_log mais antigos que N dias (padrao: 30).',
)]
final class ApiLogPurgeCommand extends Command
{
    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('days', 'd', InputOption::VALUE_OPTIONAL, 'Retencao em dias', 30)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Apenas conta, nao deleta');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $days = (int) $input->getOption('days');

        if ($days < 1) {
            $io->error('--days deve ser >= 1.');
            return Command::FAILURE;
        }

        $cutoff = (new \DateTimeImmutable("-{$days} days"))->format('Y-m-d H:i:s');
        $count = (int) $this->db->fetchOne('SELECT COUNT(*) FROM api_request_log WHERE created_at < ?', [$cutoff]);

        if ($input->getOption('dry-run')) {
            $io->info("[dry-run] {$count} registro(s) seriam deletados (antes de {$cutoff}).");
            return Command::SUCCESS;
        }

        $deleted = 0;
        do {
            $batch = $this->db->executeStatement('DELETE FROM api_request_log WHERE created_at < ? LIMIT 1000', [$cutoff]);
            $deleted += $batch;
        } while ($batch > 0);

        $io->success("Purgados {$deleted} registro(s) anteriores a {$cutoff} (retencao: {$days} dias).");

        return Command::SUCCESS;
    }
}
