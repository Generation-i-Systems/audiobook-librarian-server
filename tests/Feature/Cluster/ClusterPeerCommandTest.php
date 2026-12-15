<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Models\ClusterPeer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClusterPeerCommandTest extends TestCase
{
    use RefreshDatabase;

    public function testAddStoresThePeerWithTheGivenSecretAndNormalisedUrl(): void
    {
        $secret = 'given-secret-value';

        $this->artisan('cluster:peer', ['action' => 'add', 'name' => 'lyra', 'url' => 'https://lyra.example/', '--secret' => $secret, '--mode' => 'archives'])
            ->assertSuccessful();

        $peer = ClusterPeer::query()->firstOrFail();
        $this->assertSame(['lyra', 'https://lyra.example', 'archives', $secret, true], [$peer->name, $peer->url, $peer->mode, $peer->secret, $peer->enabled]);
    }

    public function testAddGeneratesAndPrintsASecretWhenNoneIsGiven(): void
    {
        $this->artisan('cluster:peer', ['action' => 'add', 'name' => 'lyra', 'url' => 'https://lyra.example'])
            ->expectsOutputToContain('Shared secret')
            ->assertSuccessful();

        $this->assertSame(48, strlen(ClusterPeer::query()->firstOrFail()->secret));
    }

    public function testAddRejectsDuplicatesBadUrlsAndUnknownModes(): void
    {
        ClusterPeer::query()->create(['name' => 'lyra', 'url' => 'https://lyra.example', 'secret' => 'x']);

        $this->artisan('cluster:peer', ['action' => 'add', 'name' => 'lyra', 'url' => 'https://other.example'])->assertFailed();
        $this->artisan('cluster:peer', ['action' => 'add', 'name' => 'new', 'url' => 'not a url'])->assertFailed();
        $this->artisan('cluster:peer', ['action' => 'add', 'name' => 'new', 'url' => 'https://n.example', '--mode' => 'sideways'])->assertFailed();

        $this->assertSame(1, ClusterPeer::query()->count());
    }

    public function testDryRunWritesNothing(): void
    {
        $this->artisan('cluster:peer', ['action' => 'add', 'name' => 'lyra', 'url' => 'https://lyra.example', '--dry-run' => true])->assertSuccessful();
        ClusterPeer::query()->create(['name' => 'saturn', 'url' => 'https://s.example', 'secret' => 'x']);
        $this->artisan('cluster:peer', ['action' => 'remove', 'name' => 'saturn', '--dry-run' => true])->assertSuccessful();

        $this->assertSame(['saturn'], ClusterPeer::query()->pluck('name')->all());
    }

    public function testDisableEnableAndRemoveChangeThePeer(): void
    {
        ClusterPeer::query()->create(['name' => 'lyra', 'url' => 'https://lyra.example', 'secret' => 'x']);

        $this->artisan('cluster:peer', ['action' => 'disable', 'name' => 'lyra'])->assertSuccessful();
        $disabled = ClusterPeer::query()->firstOrFail()->enabled;
        $this->artisan('cluster:peer', ['action' => 'enable', 'name' => 'lyra'])->assertSuccessful();
        $enabled = ClusterPeer::query()->firstOrFail()->enabled;
        $this->artisan('cluster:peer', ['action' => 'remove', 'name' => 'lyra'])->assertSuccessful();

        $this->assertSame([false, true, 0], [$disabled, $enabled, ClusterPeer::query()->count()]);
    }

    public function testUnknownActionAndMissingPeerFail(): void
    {
        $this->artisan('cluster:peer', ['action' => 'explode'])->assertFailed();
        $this->artisan('cluster:peer', ['action' => 'remove', 'name' => 'ghost'])->assertFailed();
    }

    public function testListNeverPrintsTheSecret(): void
    {
        ClusterPeer::query()->create(['name' => 'lyra', 'url' => 'https://lyra.example', 'secret' => 'super-secret-token']);

        $this->artisan('cluster:peer', ['action' => 'list'])->doesntExpectOutputToContain('super-secret-token')->assertSuccessful();
    }
}
