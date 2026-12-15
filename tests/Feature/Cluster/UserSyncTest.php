<?php

declare(strict_types=1);

namespace Tests\Feature\Cluster;

use App\Models\ClusterPeer;
use App\Models\SyncChange;
use App\Models\User;
use App\Services\Cluster\ChangeApplier;
use App\Services\Cluster\PeerSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class UserSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cluster.enabled' => true]);
    }

    public function testCreatingAUserRecordsItsHashedPasswordAndProfileFields(): void
    {
        $user = User::factory()->create(['email' => 'reader@example.com', 'password' => 'a-plain-password']);

        $fields = SyncChange::query()->where('entity', 'users')->firstOrFail()->payload['fields'];

        $this->assertSame(
            ['reader@example.com', DB::table('users')->where('id', $user->id)->value('password')],
            [$fields['email'][0], $fields['password'][0]]
        );
    }

    public function testAppliedPasswordHashIsStoredExactlyAsReceived(): void
    {
        $hash = password_hash('shared-password', PASSWORD_BCRYPT, ['cost' => 4]);
        $uuid = (string) Str::uuid();
        $stamp = '1700000009000-00000-peer';
        $fields = ['name' => 'Remote', 'username' => 'remote', 'email' => 'remote@example.com', 'password' => $hash];
        $packet = ['entity' => 'users', 'uuid' => $uuid, 'hlc' => $stamp, 'fields' => []];
        foreach (\App\Services\Cluster\SyncSchema::fields('users') as $field) {
            $packet['fields'][$field] = [$fields[$field] ?? null, $stamp];
        }
        $packet['fields']['must_change_password'] = [false, $stamp];
        $packet['fields']['is_filter_manager'] = [false, $stamp];
        $packet['fields']['community_family_only'] = [false, $stamp];
        $packet['fields']['community_share_progress'] = [false, $stamp];
        $packet['fields']['role'] = ['user', $stamp];

        app(ChangeApplier::class)->apply($packet);

        $this->assertSame($hash, DB::table('users')->where('sync_uuid', $uuid)->value('password'));
    }

    public function testParentAccountTravelsAsAUuidAndIsResolvedOnApply(): void
    {
        $parent = User::factory()->create();
        $child = User::factory()->create(['parent_user_id' => $parent->id]);
        $child->update(['name' => 'Child renamed']);
        $change = SyncChange::query()->where('record_uuid', $child->sync_uuid)->orderByDesc('id')->firstOrFail();
        $relation = SyncChange::query()->where('record_uuid', $child->sync_uuid)->get()
            ->map(fn (SyncChange $c): mixed => $c->payload['relations']['parent'][0] ?? null)->filter()->first();

        $this->assertSame([$parent->sync_uuid, ['name']], [$relation, array_keys($change->payload['fields'])]);
    }

    /**
     * @return array<int, array{uuid: string, email: string}>
     */
    private function remoteUsers(): array
    {
        return [
            ['uuid' => '11111111-1111-4111-8111-111111111111', 'email' => 'Shared@Example.com'],
            ['uuid' => '22222222-2222-4222-8222-222222222222', 'email' => 'remote-only@example.com'],
        ];
    }

    public function testLinkAdoptsThePeersUuidForMatchingEmailsAndCarriesTheOutboxOver(): void
    {
        $user = User::factory()->create(['email' => 'shared@example.com']);
        $old = (string) $user->sync_uuid;

        $this->app->make(\App\Services\Cluster\UserLinker::class)->link($this->remoteUsers(), false);

        $this->assertSame(
            ['11111111-1111-4111-8111-111111111111', 0, true],
            [
                $user->fresh()->sync_uuid,
                SyncChange::query()->where('record_uuid', $old)->count(),
                SyncChange::query()->where('record_uuid', '11111111-1111-4111-8111-111111111111')->exists(),
            ]
        );
    }

    public function testLinkReportsCountsAndDryRunChangesNothing(): void
    {
        $user = User::factory()->create(['email' => 'shared@example.com']);
        $original = $user->sync_uuid;

        $result = app(\App\Services\Cluster\UserLinker::class)->link($this->remoteUsers(), true);

        $this->assertSame(
            [['linked' => 1, 'already' => 0, 'unmatched' => 1], $original],
            [$result, $user->fresh()->sync_uuid]
        );
    }

    public function testLinkCommandFetchesTheSignedUserListFromThePeer(): void
    {
        ClusterPeer::query()->create(['name' => 'lyra', 'url' => 'https://lyra.example', 'secret' => 'link-secret']);
        User::factory()->create(['email' => 'shared@example.com']);
        Http::fake(['lyra.example/*' => Http::response(['users' => $this->remoteUsers()])]);

        $this->artisan('cluster:link-users', ['peer' => 'lyra'])
            ->expectsOutputToContain('Linked 1 accounts')
            ->assertSuccessful();

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/api/v1/cluster/users')
            && (new PeerSignature())->verify(
                'link-secret',
                'GET',
                '/api/v1/cluster/users',
                (int) $request->header('X-Cluster-Timestamp')[0],
                '',
                $request->header('X-Cluster-Signature')[0]
            ));
    }

    public function testUsersEndpointListsEveryAccountUuidAndEmail(): void
    {
        ClusterPeer::query()->create(['name' => 'lyra', 'url' => 'https://lyra.example', 'secret' => 'ep-secret']);
        $user = User::factory()->create(['email' => 'one@example.com']);
        $headers = (new PeerSignature())->headers('ep-secret', 'peer', 'GET', '/api/v1/cluster/users', '');

        $response = $this->withHeaders($headers + ['Accept' => 'application/json'])->get('/api/v1/cluster/users');

        $response->assertOk()->assertExactJson(['users' => [['uuid' => $user->sync_uuid, 'email' => 'one@example.com']]]);
    }
}
