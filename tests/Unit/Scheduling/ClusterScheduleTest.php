<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ClusterScheduleTest extends TestCase
{
    /**
     * @return array<int, string>
     */
    private function clusterExpressions(bool $enabled): array
    {
        config(['cluster.enabled' => $enabled]);
        app()->forgetInstance(Schedule::class);
        app(Kernel::class)->setArtisan(null);
        Artisan::call('list');

        $expressions = [];
        foreach (app(Schedule::class)->events() as $event) {
            if (str_contains($event->command, 'cluster:')) {
                $expressions[] = trim(explode('cluster:', $event->command, 2)[1]) . ' ' . $event->expression;
            }
        }
        app()->forgetInstance(Schedule::class);

        return $expressions;
    }

    public function testArchiveFetchIsScheduledOnlyWhenAutomaticFetchIsEnabled(): void
    {
        config(['cluster.auto_fetch_archives' => true]);

        $this->assertSame(
            ['archive fetch 0 * * * *', 'conflicts --prune=90 0 0 * * *', 'pending --prune=30 0 0 * * *', 'pull * * * * *', 'push * * * * *', 'rescan 0 * * * *'],
            collect($this->clusterExpressions(true))->sort()->values()->all()
        );
    }

    public function testClusterCommandsAreScheduledOnlyWhenClusteringIsEnabled(): void
    {
        $this->assertSame(
            [[], ['pull * * * * *', 'push * * * * *', 'conflicts --prune=90 0 0 * * *', 'pending --prune=30 0 0 * * *', 'rescan 0 * * * *']],
            [$this->clusterExpressions(false), $this->clusterExpressions(true)]
        );
    }
}
