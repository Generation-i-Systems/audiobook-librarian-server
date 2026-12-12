<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class DatabaseBackupScheduleTest extends TestCase
{
    /**
     * @return array<int, \Illuminate\Console\Scheduling\Event>
     */
    private function scheduleFor(string $driver): array
    {
        config(['database.default' => $driver]);
        app()->forgetInstance(Schedule::class);
        app(Kernel::class)->setArtisan(null);
        Artisan::call('list');

        return app(Schedule::class)->events();
    }

    public function testAutomaticBackupRemainsScheduledForSqlite(): void
    {
        $previous = config('database.default');
        try {
            $events = $this->scheduleFor('sqlite');
            $backupEvents = array_filter($events, static fn ($event): bool => str_contains($event->command, 'backup:database'));
            $this->assertCount(2, $backupEvents);
            $dailyEvents = array_filter($backupEvents, static fn ($event): bool => $event->expression === '0 2 * * *');
            $this->assertCount(1, $dailyEvents);
        } finally {
            config(['database.default' => $previous]);
            app()->forgetInstance(Schedule::class);
        }
    }

    public function testAutomaticBackupIsNotScheduledForUnsupportedSqlDriver(): void
    {
        $previous = config('database.default');
        try {
            $events = $this->scheduleFor('sqlsrv');
            $backupEvents = array_filter($events, static fn ($event): bool => str_contains($event->command, 'backup:database'));
            $this->assertSame([], array_values($backupEvents));
        } finally {
            config(['database.default' => $previous]);
            app()->forgetInstance(Schedule::class);
        }
    }
}
