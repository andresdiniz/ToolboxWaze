<?php

declare(strict_types=1);

namespace App\Scheduler;

final class ScheduledJob
{
    /**
     * @param list<array{0:string,1?:array<string,mixed>}> $commands executados em sequencia
     * @param string|null $group jobs do mesmo grupo compartilham o lock: so um roda por vez,
     *                           os demais ficam na fila e rodam em seguida
     */
    private function __construct(
        public readonly string $name,
        public readonly array $commands,
        public readonly ?int $everyMinutes,
        public readonly ?string $dailyAt,
        public readonly ?int $weekday = null,
        public readonly ?string $group = null,
    ) {}

    public static function every(string $name, int $minutes, array $commands, ?string $group = null): self
    {
        return new self($name, $commands, $minutes, null, null, $group);
    }

    public static function dailyAt(string $name, string $hhmm, array $commands, ?string $group = null): self
    {
        return new self($name, $commands, null, $hhmm, null, $group);
    }

    /**
     * Semanal: dia da semana + horario.
     * $day aceita ISO (1=segunda ... 7=domingo) ou nome: seg|ter|qua|qui|sex|sab|dom (ou mon..sun).
     */
    public static function weeklyAt(string $name, int|string $day, string $hhmm, array $commands, ?string $group = null): self
    {
        return new self($name, $commands, null, $hhmm, self::parseWeekday($day), $group);
    }

    public function isDue(?\DateTimeImmutable $lastRun, \DateTimeImmutable $now): bool
    {
        if ($this->everyMinutes !== null) {
            return $lastRun === null
                || ($now->getTimestamp() - $lastRun->getTimestamp()) >= $this->everyMinutes * 60;
        }

        [$h, $m] = array_map('intval', explode(':', (string) $this->dailyAt));
        $scheduled = $now->setTime($h, $m);

        if ($this->weekday !== null) {
            $diff = ((int) $now->format('N') - $this->weekday + 7) % 7;
            $scheduled = $scheduled->modify(sprintf('-%d days', $diff));

            if ($scheduled > $now) {
                $scheduled = $scheduled->modify('-7 days');
            }
        }

        return $now >= $scheduled && ($lastRun === null || $lastRun < $scheduled);
    }

    private static function parseWeekday(int|string $day): int
    {
        if (is_int($day)) {
            if ($day < 1 || $day > 7) {
                throw new \InvalidArgumentException('Dia da semana deve ser 1 (segunda) a 7 (domingo).');
            }

            return $day;
        }

        $key = strtolower(substr(strtr(trim($day), ['á' => 'a', 'Á' => 'A']), 0, 3));
        $map = [
            'mon' => 1, 'seg' => 1,
            'tue' => 2, 'ter' => 2,
            'wed' => 3, 'qua' => 3,
            'thu' => 4, 'qui' => 4,
            'fri' => 5, 'sex' => 5,
            'sat' => 6, 'sab' => 6,
            'sun' => 7, 'dom' => 7,
        ];

        return $map[$key] ?? throw new \InvalidArgumentException(sprintf('Dia da semana invalido: %s', $day));
    }
}
