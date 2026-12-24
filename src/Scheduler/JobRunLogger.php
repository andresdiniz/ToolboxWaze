<?php

declare(strict_types=1);

namespace App\Scheduler;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Grava cada execucao de comando app:* na tabela scheduler_job_run (inicio, fim, duracao, status, erro).
 * Usa DBAL direto (independente do EntityManager) e nunca derruba o comando se a gravacao falhar.
 */
final class JobRunLogger
{
    private const TABLE = 'scheduler_job_run';
    private const IGNORAR = ['app:scheduler:run', 'app:agendador:run'];
    private const RETENCAO_DIAS = 90;

    /** @var array<int, array{id:int, inicio:float, erro:?string}> */
    private array $execucoes = [];

    public function __construct(private readonly Connection $connection)
    {
    }

    #[AsEventListener(event: ConsoleEvents::COMMAND)]
    public function aoIniciar(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();
        $nome = $command?->getName();

        if ($command === null || $nome === null || !$this->deveRegistrar($nome)) {
            return;
        }

        try {
            $input = $event->getInput();

            $this->connection->insert(self::TABLE, [
                'command' => mb_substr($nome, 0, 150),
                'input' => mb_substr($input instanceof \Stringable ? (string) $input : $nome, 0, 500),
                'origem' => $this->origem(),
                'status' => 'running',
                'started_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ]);

            $this->execucoes[spl_object_id($command)] = [
                'id' => (int) $this->connection->lastInsertId(),
                'inicio' => microtime(true),
                'erro' => null,
            ];

            if (random_int(1, 50) === 1) {
                $this->limparAntigos();
            }
        } catch (\Throwable) {
            // log de execucao nunca pode quebrar o comando
        }
    }

    #[AsEventListener(event: ConsoleEvents::ERROR)]
    public function aoErro(ConsoleErrorEvent $event): void
    {
        $command = $event->getCommand();
        if ($command === null) {
            return;
        }

        $key = spl_object_id($command);
        if (isset($this->execucoes[$key])) {
            $error = $event->getError();
            $this->execucoes[$key]['erro'] = mb_substr($error::class . ': ' . $error->getMessage(), 0, 4000);
        }
    }

    #[AsEventListener(event: ConsoleEvents::TERMINATE)]
    public function aoTerminar(ConsoleTerminateEvent $event): void
    {
        $command = $event->getCommand();
        if ($command === null) {
            return;
        }

        $key = spl_object_id($command);
        $execucao = $this->execucoes[$key] ?? null;
        if ($execucao === null) {
            return;
        }
        unset($this->execucoes[$key]);

        $exit = $event->getExitCode();

        try {
            $this->connection->update(self::TABLE, [
                'status' => $exit === 0 ? 'success' : 'failed',
                'exit_code' => $exit,
                'finished_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'duration_ms' => (int) round((microtime(true) - $execucao['inicio']) * 1000),
                'memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
                'error' => $execucao['erro'],
            ], ['id' => $execucao['id']]);
        } catch (\Throwable) {
            // idem
        }
    }

    private function deveRegistrar(string $nome): bool
    {
        return str_starts_with($nome, 'app:') && !in_array($nome, self::IGNORAR, true);
    }

    private function origem(): string
    {
        if (PHP_SAPI !== 'cli') {
            return 'web';
        }

        $argv = implode(' ', $_SERVER['argv'] ?? []);

        return str_contains($argv, 'messenger:consume') || str_contains($argv, 'app:agendador:run')
            ? 'agendador'
            : 'manual';
    }

    private function limparAntigos(): void
    {
        $limite = (new \DateTimeImmutable(sprintf('-%d days', self::RETENCAO_DIAS)))->format('Y-m-d H:i:s');
        $this->connection->executeStatement('DELETE FROM ' . self::TABLE . ' WHERE started_at < ?', [$limite]);
    }
}
