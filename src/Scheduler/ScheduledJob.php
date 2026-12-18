<?php

declare(strict_types=1);

namespace App\Scheduler;

final class ScheduledJob
{
    /** @param list<array{0:string,1?:array<string,mixed>}> $commands executados em sequencia */
    private function __construct(
        public readonly string $name,
        public readonly array $commands,
        public readonly ?int $everyMinutes,
        public readonly ?string $dailyAt,
    ) {}

    public static function every(string $name, int $minutes, array $commands): self
    {
        return new self($name, $commands, $minutes, null);
    }

    public static function dailyAt(string $name, string $hhmm, array $commands): self
    {
        return new self($name, $commands, null, $hhmm);
    }

    public function isDue(?\DateTimeImmutable $lastRun, \DateTimeImmutable $now): bool
    {
        if ($this->everyMinutes !== null) {
            return $lastRun === null
                || ($now->getTimestamp() - $lastRun->getTimestamp()) >= $this->everyMinutes * 60;
        }

        [$h, $m] = array_map('intval', explode(':', (string) $this->dailyAt));
        $scheduled = $now->setTime($h, $m);

        return $now >= $scheduled && ($lastRun === null || $lastRun < $scheduled);
    }
}
