<?php

declare(strict_types=1);

namespace App\Scheduler\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Ponto de entrada unico do cron (a cada minuto):
 *   php bin/console app:agendador:run --env=prod --no-debug
 *
 * Consome a agenda (scheduler_default, ver App\Schedule) e a fila (async) por ~55s.
 * Se o minuto anterior ainda estiver rodando (job longo), este sai sem fazer nada.
 */
#[AsCommand(
    name: 'app:agendador:run',
    description: 'Roda o agendador: consome scheduler_default e async (use no cron, a cada minuto)',
)]
final class AgendadorRunCommand extends Command
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('time-limit', null, InputOption::VALUE_REQUIRED, 'Segundos que o worker fica ativo', '55')
            ->addOption('memory-limit', null, InputOption::VALUE_REQUIRED, 'Limite de memoria do worker', '128M');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $logDir = $this->projectDir . '/var/log';
        $lockDir = $this->projectDir . '/var/scheduler';

        foreach ([$logDir, $lockDir] as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                $output->writeln(sprintf('<error>Nao foi possivel criar %s</error>', $dir));

                return Command::FAILURE;
            }
        }

        @file_put_contents($logDir . '/scheduler.heartbeat', date('Y-m-d H:i:s') . "\n");

        $lock = fopen($lockDir . '/worker.lock', 'c');
        if ($lock === false) {
            $output->writeln('<error>Nao foi possivel abrir o arquivo de lock.</error>');

            return Command::FAILURE;
        }

        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            $output->writeln('Worker anterior ainda em execucao; saindo.', OutputInterface::VERBOSITY_VERBOSE);
            fclose($lock);

            return Command::SUCCESS;
        }

        try {
            $application = $this->getApplication();
            if ($application === null) {
                return Command::FAILURE;
            }

            $consume = new ArrayInput([
                'command' => 'messenger:consume',
                'receivers' => ['scheduler_default', 'async'],
                '--time-limit' => (string) (int) $input->getOption('time-limit'),
                '--memory-limit' => (string) $input->getOption('memory-limit'),
            ]);
            $consume->setInteractive(false);

            return $application->doRun($consume, $output);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
