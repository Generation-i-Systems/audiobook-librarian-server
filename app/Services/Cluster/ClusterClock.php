<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use App\Models\ClusterState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ClusterClock
{
    public function serverId(): string
    {
        return $this->state()->server_id;
    }

    public function nextStamp(): string
    {
        return $this->advance(fn (HybridLogicalClock $clock, ?string $last): string => $clock->next($last, $this->nowMs()));
    }

    public function observe(string $remote): string
    {
        return $this->advance(
            fn (HybridLogicalClock $clock, ?string $last): string => $clock->observe($last, $remote, $this->nowMs())
        );
    }

    private function advance(callable $step): string
    {
        return DB::transaction(function () use ($step): string {
            $state = ClusterState::query()->lockForUpdate()->find($this->state()->id);
            $stamp = $step(new HybridLogicalClock($state->server_id), $state->last_hlc);
            $state->last_hlc = $stamp;
            $state->save();

            return $stamp;
        });
    }

    private function state(): ClusterState
    {
        $state = ClusterState::query()->first();
        if ($state !== null) {
            return $state;
        }

        return ClusterState::query()->create(['server_id' => (string) Str::uuid()]);
    }

    private function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
