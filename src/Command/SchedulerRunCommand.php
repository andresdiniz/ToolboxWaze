<?php

declare(strict_types=1);

namespace App\Command;

use App\Scheduler\ScheduledJob;
use App\Scheduler\ScheduleRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Agendador unico. Cron (a cada minuto):
 *   * * * * * php bin/console app:scheduler:run --env=prod >> var/log/scheduler.log 2>&1
 *
 *   php bin/console app:scheduler:run --list
 *   php bin/console app:scheduler:run --only=radares-importacao --force
 */
#[AsCommand(name: 'app:scheduler:run', description: 'Executa os jobs vencidos (chame via cron a cada minuto)')]
final class SchedulerRunCommand extends Command
{
    private readonly string $dir;

    public function __construct(
        private readonly ScheduleRegistry $registry,
        #[Autowire('%kernel.project_dir%')] string $projectDir,
    ) {
        parent::__construct();
        $this->dir = $projectDir . '/var/scheduler';
    }

    protected function configure(): void
    {
        $this
            ->addOption('only', null, InputOption::VALUE_REQUIRED, 'Roda so este job')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Ignora o horario (com --only)')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Lista jobs e ultima execucao');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }

        $tz    = new \DateTimeZone('America/Sao_Paulo');
        $now   = new \DateTimeImmutable('now', $tz);
        $state = $this->readState($tz);

        if ($input->getOption('list')) {
            foreach ($this->registry->jobs() as $j) {
                $last = $state[$j->name] ?? null;
                $output->writeln(sprintf('%-30s ultima: %s', $j->name, $last?->format('d/m H:i') ?? '-'));
            }

            return Command::SUCCESS;
        }

        $only = $input->getOption('only');
        $exit = Command::SUCCESS;

        foreach ($this->registry->jobs() as $job) {
            if ($only !== null && $only !== $job->name) {
                continue;
            }

            $forced = $only !== null && $input->getOption('force');
            if (!$forced && !$job->isDue($state[$job->name] ?? null, $now)) {
                continue;
            }

            $lock = fopen($this->dir . '/' . $job->name . '.lock', 'c');
            if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                $output->writeln(sprintf('[%s] ja em execucao - pulando', $job->name));
                continue;
            }

            $this->writeState($job->name, new \DateTimeImmutable('now', $tz));
            $output->writeln(sprintf('[%s] %s iniciando', $now->format('c'), $job->name));

            if (!$this->runJob($job, $output)) {
                $exit = Command::FAILURE;
            }

            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $exit;
    }

    private function runJob(ScheduledJob $job, OutputInterface $output): bool
    {
        $ok = true;

        foreach ($job->commands as $spec) {
            $name  = $spec[0];
            $args  = $spec[1] ?? [];
            $label = $name . ($args !== [] ? ' ' . json_encode($args) : '');
            $start = microtime(true);
            $buffer = new BufferedOutput();

            try {
                $in = new ArrayInput($args);
                $in->setInteractive(false);
                $code = $this->getApplication()->find($name)->run($in, $buffer);
            } catch (\Throwable $e) {
                $code = Command::FAILURE;
                $output->writeln('  erro: ' . $e->getMessage());
            }

            if ($code !== Command::SUCCESS) {
                $ok = false;
                $output->writeln(mb_substr($buffer->fetch(), -2000));
            }

            $output->writeln(sprintf('  %s %s (%.0fs)', $code === Command::SUCCESS ? 'OK  ' : 'FAIL', $label, microtime(true) - $start));
        }

        return $ok;
    }

    /** @return array<string,\DateTimeImmutable> */
    private function readState(\DateTimeZone $tz): array
    {
        $raw  = @file_get_contents($this->dir . '/state.json');
        $data = $raw ? (json_decode($raw, true) ?: []) : [];

        return array_map(static fn ($t) => (new \DateTimeImmutable('@' . $t))->setTimezone($tz), $data);
    }

    private function writeState(string $job, \DateTimeImmutable $when): void
    {
        $fh = fopen($this->dir . '/state.json', 'c+');
        if ($fh === false) {
            return;
        }

        flock($fh, LOCK_EX);
        $data = json_decode((string) stream_get_contents($fh), true) ?: [];
        $data[$job] = $when->getTimestamp();
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, (string) json_encode($data));
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}
