<?php

declare(strict_types=1);

namespace App\Tests\Scheduler;

use App\Scheduler\ScheduledJob;
use PHPUnit\Framework\TestCase;

final class ScheduledJobTest extends TestCase
{
    private function at(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date, new \DateTimeZone('America/Sao_Paulo'));
    }

    public function testEveryRunsWhenNeverExecuted(): void
    {
        $job = ScheduledJob::every('x', 5, []);

        self::assertTrue($job->isDue(null, $this->at('2026-12-18 10:00')));
    }

    public function testEveryRespectsInterval(): void
    {
        $job  = ScheduledJob::every('x', 5, []);
        $last = $this->at('2026-12-18 10:00:00');

        self::assertFalse($job->isDue($last, $this->at('2026-12-18 10:04:59')));
        self::assertTrue($job->isDue($last, $this->at('2026-12-18 10:05:00')));
    }

    public function testDailyNotDueBeforeTime(): void
    {
        $job = ScheduledJob::dailyAt('x', '03:30', []);

        self::assertFalse($job->isDue($this->at('2026-12-17 03:31'), $this->at('2026-12-18 03:29')));
    }

    public function testDailyDueAfterTimeIfNotRunToday(): void
    {
        $job = ScheduledJob::dailyAt('x', '03:30', []);

        self::assertTrue($job->isDue($this->at('2026-12-17 03:31'), $this->at('2026-12-18 03:30')));
        self::assertTrue($job->isDue(null, $this->at('2026-12-18 09:00')));
    }

    public function testDailyNotDueTwiceInTheSameDay(): void
    {
        $job = ScheduledJob::dailyAt('x', '03:30', []);

        self::assertFalse($job->isDue($this->at('2026-12-18 03:31'), $this->at('2026-12-18 20:00')));
    }

    public function testWeeklyDueOnConfiguredWeekdayAfterTime(): void
    {
        // 2026-12-20 e domingo
        $job = ScheduledJob::weeklyAt('x', 'dom', '03:30', []);

        self::assertFalse($job->isDue($this->at('2026-12-13 03:31'), $this->at('2026-12-20 03:29')));
        self::assertTrue($job->isDue($this->at('2026-12-13 03:31'), $this->at('2026-12-20 03:30')));
    }

    public function testWeeklyCatchesUpOnLaterDaysIfMissed(): void
    {
        // 2026-12-18 e sexta; ultimo domingo foi 2026-12-13
        $job = ScheduledJob::weeklyAt('x', 'dom', '03:30', []);

        self::assertTrue($job->isDue($this->at('2026-12-06 03:31'), $this->at('2026-12-18 21:00')));
        self::assertFalse($job->isDue($this->at('2026-12-13 04:00'), $this->at('2026-12-18 21:00')));
    }

    public function testWeeklyNotDueTwiceInTheSameWeek(): void
    {
        $job = ScheduledJob::weeklyAt('x', 'dom', '03:30', []);

        self::assertFalse($job->isDue($this->at('2026-12-20 03:31'), $this->at('2026-12-20 18:00')));
        self::assertFalse($job->isDue($this->at('2026-12-20 03:31'), $this->at('2026-12-26 18:00')));
    }

    public function testWeeklyAcceptsIsoNumberAndPortugueseNames(): void
    {
        $a = ScheduledJob::weeklyAt('x', 7, '03:30', []);
        $b = ScheduledJob::weeklyAt('x', 'dom', '03:30', []);
        $last = $this->at('2026-12-06 03:31');
        $now  = $this->at('2026-12-18 21:00');

        self::assertSame($a->isDue($last, $now), $b->isDue($last, $now));
        self::assertSame(7, $a->weekday);
        self::assertSame(3, ScheduledJob::weeklyAt('x', 'qua', '10:00', [])->weekday);
    }

    public function testWeeklyRejectsInvalidDay(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ScheduledJob::weeklyAt('x', 'xyz', '03:30', []);
    }
}
