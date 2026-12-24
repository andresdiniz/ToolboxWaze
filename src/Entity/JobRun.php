<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Historico de execucoes de comandos app:* (agendador, manual ou web).
 * Gravado por App\Scheduler\JobRunLogger; somente leitura no admin.
 */
#[ORM\Entity]
#[ORM\Table(name: 'scheduler_job_run')]
#[ORM\Index(name: 'idx_job_run_started', columns: ['started_at'])]
#[ORM\Index(name: 'idx_job_run_command', columns: ['command', 'started_at'])]
#[ORM\Index(name: 'idx_job_run_status', columns: ['status'])]
class JobRun
{
    public const STATUS_RUNNING = 'running';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint', options: ['unsigned' => true])]
    private ?int $id = null;

    #[ORM\Column(name: 'command', type: 'string', length: 150)]
    private string $command = '';

    #[ORM\Column(name: 'input', type: 'string', length: 500)]
    private string $input = '';

    #[ORM\Column(name: 'origem', type: 'string', length: 20)]
    private string $origem = 'manual';

    #[ORM\Column(name: 'status', type: 'string', length: 20)]
    private string $status = self::STATUS_RUNNING;

    #[ORM\Column(name: 'exit_code', type: 'smallint', nullable: true)]
    private ?int $exitCode = null;

    #[ORM\Column(name: 'started_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(name: 'finished_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(name: 'duration_ms', type: 'integer', nullable: true, options: ['unsigned' => true])]
    private ?int $durationMs = null;

    #[ORM\Column(name: 'memory_peak_mb', type: 'float', nullable: true)]
    private ?float $memoryPeakMb = null;

    #[ORM\Column(name: 'error', type: 'text', nullable: true)]
    private ?string $error = null;

    public function __construct()
    {
        $this->startedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getCommand(): string { return $this->command; }
    public function getInput(): string { return $this->input; }
    public function getOrigem(): string { return $this->origem; }
    public function getStatus(): string { return $this->status; }
    public function getExitCode(): ?int { return $this->exitCode; }
    public function getStartedAt(): \DateTimeImmutable { return $this->startedAt; }
    public function getFinishedAt(): ?\DateTimeImmutable { return $this->finishedAt; }
    public function getDurationMs(): ?int { return $this->durationMs; }
    public function getMemoryPeakMb(): ?float { return $this->memoryPeakMb; }
    public function getError(): ?string { return $this->error; }

    public function __toString(): string
    {
        return sprintf('#%s %s', (string) $this->id, $this->command);
    }
}
