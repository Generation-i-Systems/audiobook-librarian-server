<?php

declare(strict_types=1);

namespace Tests\Api;

use App\Jobs\RecomputeRecommendationsJob;
use App\Models\Book;
use App\Models\ListeningEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class EventSyncTest extends TestCase
{
    use RefreshDatabase;

    public function testSyncCreatesNewEvents(): void
    {
        $user = User::factory()->create(['role' => 'library-user']);
        $book = Book::factory()->create();
        $this->actingAs($user, 'api');

        $payload = [
            'events' => [
                [
                    'id' => 'test-event-1',
                    'bookId' => $book->id,
                    'eventType' => 'SESSION_END',
                    'timestampMs' => 1707945600000,
                    'positionMs' => 1234567,
                    'metadata' => [
                        'sessionDurationMs' => 3600000,
                        'adjustedDurationMs' => 2400000,
                    ],
                    'deviceId' => 'test-device',
                    'timezone' => 'UTC',
                    'createdAt' => 1707945600000,
                ],
            ],
            'lastSyncTimestamp' => 0,
        ];

        $response = $this->postJson('/api/v1/sync/events', $payload, [
            'X-Device-ID' => 'test-device',
            'X-Acting-As-Test' => 'true',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'received' => 1,
        ]);

        $this->assertDatabaseHas('listening_events', [
            'id' => 'test-event-1',
            'user_id' => $user->id,
            'book_id' => $book->id,
        ]);
    }

    public function testSyncDeduplicatesEvents(): void
    {
        $user = User::factory()->create(['role' => 'library-user']);
        $book = Book::factory()->create();
        $this->actingAs($user, 'api');

        // Create event
        ListeningEvent::create([
            'id' => 'test-event-1',
            'user_id' => $user->id,
            'book_id' => $book->id,
            'event_type' => 'SESSION_END',
            'timestamp_ms' => 1707945600000,
            'position_ms' => 1234567,
            'device_id' => 'test-device',
            'timezone' => 'UTC',
            'sync_status' => 'SYNCED',
            'created_at' => 1707945600000,
            'synced_at' => 1707945605000,
        ]);

        // Try to sync same event again
        $payload = [
            'events' => [
                [
                    'id' => 'test-event-1',
                    'bookId' => $book->id,
                    'eventType' => 'SESSION_END',
                    'timestampMs' => 1707945600000,
                    'positionMs' => 1234567,
                    'deviceId' => 'test-device',
                    'timezone' => 'UTC',
                    'createdAt' => 1707945600000,
                ],
            ],
            'lastSyncTimestamp' => 0,
        ];

        $response = $this->postJson('/api/v1/sync/events', $payload, [
            'X-Device-ID' => 'test-device',
            'X-Acting-As-Test' => 'true',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'received' => 0,  // Should be 0 because event already exists
            'skipped' => 1,
        ]);
    }

    public function testSyncReturnsRemoteEventsFromOtherDevices(): void
    {
        $user = User::factory()->create(['role' => 'library-user']);
        $book = Book::factory()->create();
        $this->actingAs($user, 'api');

        ListeningEvent::create([
            'id' => 'remote-event-1',
            'user_id' => $user->id,
            'book_id' => $book->id,
            'event_type' => 'SESSION_END',
            'timestamp_ms' => 1707945600000,
            'position_ms' => 5000000,
            'device_id' => 'other-device',
            'timezone' => 'UTC',
            'sync_status' => 'SYNCED',
            'created_at' => 1707945600000,
            'synced_at' => 1707945605000,
        ]);

        $response = $this->postJson('/api/v1/sync/events', [
            'events' => [],
            'lastSyncTimestamp' => 0,
        ], [
            'X-Device-ID' => 'requesting-device',
            'X-Acting-As-Test' => 'true',
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonPath('remoteEvents.0.id', 'remote-event-1')
            ->assertJsonPath('remoteEvents.0.deviceId', 'other-device');
    }

    public function testSyncDoesNotReturnServerSynthesizedEvents(): void
    {
        $user = User::factory()->create(['role' => 'library-user']);
        $book = Book::factory()->create();
        $this->actingAs($user, 'api');

        ListeningEvent::create([
            'id' => 'synthesized-end-1',
            'user_id' => $user->id,
            'book_id' => $book->id,
            'event_type' => 'SESSION_END',
            'timestamp_ms' => 1707945600000,
            'position_ms' => 5000000,
            'device_id' => ListeningEvent::SERVER_SYNTHESIZED_DEVICE_ID,
            'timezone' => 'UTC',
            'sync_status' => 'SYNCED',
            'created_at' => 1707945600000,
            'synced_at' => 1707945605000,
        ]);

        $response = $this->postJson('/api/v1/sync/events', [
            'events' => [],
            'lastSyncTimestamp' => 0,
        ], [
            'X-Device-ID' => 'requesting-device',
            'X-Acting-As-Test' => 'true',
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonCount(0, 'remoteEvents');
    }

    public function testSyncDoesNotReturnEventsJustPushedByTheSameDevice(): void
    {
        $user = User::factory()->create(['role' => 'library-user']);
        $book = Book::factory()->create();
        $this->actingAs($user, 'api');

        $response = $this->postJson('/api/v1/sync/events', [
            'events' => [
                [
                    'id' => 'own-event-1',
                    'bookId' => $book->id,
                    'eventType' => 'SESSION_END',
                    'timestampMs' => 1707945600000,
                    'positionMs' => 1234567,
                    'deviceId' => 'requesting-device',
                    'timezone' => 'UTC',
                    'createdAt' => 1707945600000,
                ],
            ],
            'lastSyncTimestamp' => 0,
        ], [
            'X-Device-ID' => 'requesting-device',
            'X-Acting-As-Test' => 'true',
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => true, 'received' => 1])
            ->assertJsonCount(0, 'remoteEvents');
    }

    public function testSyncReturnsOwnDeviceEventsWhenRestoring(): void
    {
        $user = User::factory()->create(['role' => 'library-user']);
        $book = Book::factory()->create();
        $this->actingAs($user, 'api');

        ListeningEvent::create([
            'id' => 'own-history-1',
            'user_id' => $user->id,
            'book_id' => $book->id,
            'event_type' => 'SESSION_END',
            'timestamp_ms' => 1707945600000,
            'position_ms' => 5000000,
            'device_id' => 'requesting-device',
            'timezone' => 'UTC',
            'sync_status' => 'SYNCED',
            'created_at' => 1707945600000,
            'synced_at' => 1707945605000,
        ]);

        $headers = ['X-Device-ID' => 'requesting-device', 'X-Acting-As-Test' => 'true'];

        $this->postJson('/api/v1/sync/events', ['events' => [], 'lastSyncTimestamp' => 0], $headers)
            ->assertStatus(200)
            ->assertJsonCount(0, 'remoteEvents')
            ->assertJsonPath('includesOwnDevice', false);

        $this->postJson('/api/v1/sync/events', [
            'events' => [],
            'lastSyncTimestamp' => 0,
            'includeOwnDevice' => true,
        ], $headers)
            ->assertStatus(200)
            ->assertJsonPath('includesOwnDevice', true)
            ->assertJsonCount(1, 'remoteEvents')
            ->assertJsonPath('remoteEvents.0.id', 'own-history-1')
            ->assertJsonPath('remoteEvents.0.deviceId', 'requesting-device');
    }

    public function testSyncAlwaysReturnsNextSyncAfter(): void
    {
        $user = User::factory()->create(['role' => 'library-user']);
        $this->actingAs($user, 'api');

        $response = $this->postJson('/api/v1/sync/events', [
            'events' => [],
            'lastSyncTimestamp' => 9999999999999,
        ], [
            'X-Device-ID' => 'test-device',
            'X-Acting-As-Test' => 'true',
        ]);

        $response->assertStatus(200)
            ->assertJson(['success' => true, 'hasMore' => false]);

        $this->assertNotNull($response->json('nextSyncAfter'));
        $this->assertGreaterThan(0, $response->json('nextSyncAfter'));
    }

    public function testSyncSkipsMigratedEvents(): void
    {
        $user = User::factory()->create(['role' => 'library-user']);
        $book = Book::factory()->create();
        $this->actingAs($user, 'api');

        $payload = [
            'events' => [
                [
                    'id' => 'migrated-event-1',
                    'bookId' => $book->id,
                    'eventType' => 'SESSION_END',
                    'timestampMs' => 1707945600000,
                    'positionMs' => 1234567,
                    'deviceId' => 'test-device',
                    'timezone' => 'UTC',
                    'createdAt' => 1707945600000,
                    'migratedFrom' => 'listening_session',
                    'migrationSourceId' => '123',
                ],
            ],
            'lastSyncTimestamp' => 0,
        ];

        $response = $this->postJson('/api/v1/sync/events', $payload, [
            'X-Device-ID' => 'test-device',
            'X-Acting-As-Test' => 'true',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'received' => 0,  // Should be 0 because migrated events are skipped
            'skipped' => 1,
        ]);

        $this->assertDatabaseMissing('listening_events', [
            'id' => 'migrated-event-1',
        ]);
    }

    public function testSyncDispatchesRecomputeOnBookFinishEvent(): void
    {
        Queue::fake();

        $user = User::factory()->create(['role' => 'library-user']);
        $book = Book::factory()->create();
        $this->actingAs($user, 'api');

        $payload = [
            'events' => [
                [
                    'id' => 'finish-event-1',
                    'bookId' => $book->id,
                    'eventType' => 'BOOK_FINISH',
                    'timestampMs' => 1707945600000,
                    'positionMs' => 3600000,
                    'metadata' => [],
                    'deviceId' => 'test-device',
                    'timezone' => 'UTC',
                    'createdAt' => 1707945600000,
                ],
            ],
            'lastSyncTimestamp' => 0,
        ];

        $this->postJson('/api/v1/sync/events', $payload, [
            'X-Device-ID' => 'test-device',
            'X-Acting-As-Test' => 'true',
        ])->assertStatus(200);

        Queue::assertPushed(RecomputeRecommendationsJob::class);
    }

    public function testSyncDoesNotDispatchRecomputeForRoutineProgressUpdates(): void
    {
        Queue::fake();

        $user = User::factory()->create(['role' => 'library-user']);
        $book = Book::factory()->create();
        $this->actingAs($user, 'api');

        // Book already has a materialized position for this user — a routine SEEK/PLAY_PAUSE
        // on an already-started, unfinished book should not trigger a recompute.
        \App\Models\BookPosition::create([
            'user_id' => $user->id,
            'book_id' => $book->id,
            'device_id' => 'test-device',
            'position_ms' => 1000,
            'progress_percentage' => 5,
            'completed' => false,
            'last_event_timestamp_ms' => 1707945500000,
            'last_event_id' => 'earlier-event',
        ]);

        $payload = [
            'events' => [
                [
                    'id' => 'seek-event-1',
                    'bookId' => $book->id,
                    'eventType' => 'SEEK',
                    'timestampMs' => 1707945600000,
                    'positionMs' => 1234567,
                    'metadata' => [],
                    'deviceId' => 'test-device',
                    'timezone' => 'UTC',
                    'createdAt' => 1707945600000,
                ],
            ],
            'lastSyncTimestamp' => 0,
        ];

        $this->postJson('/api/v1/sync/events', $payload, [
            'X-Device-ID' => 'test-device',
            'X-Acting-As-Test' => 'true',
        ])->assertStatus(200);

        Queue::assertNotPushed(RecomputeRecommendationsJob::class);
    }

    public function testSyncResolvesBookIdFromTrailingIdSuffixInBookPath(): void
    {
        // Regression: the client's local library path sometimes carries the real server book
        // id as a trailing "_<id>" suffix on the leaf folder (its own local disambiguation),
        // even when bookId itself is a stale/local-only id that doesn't exist on the server.
        // Real data: "Jeffery H. Haskell/Grimm's War/09 The Longest Battle_13667" for a book
        // whose actual directory_path is ".../09 The Longest Battle" (no suffix) — the old
        // basename LIKE match failed on the suffix and the event was recorded under a phantom
        // book_id, hiding real completed listening from every downstream feature.
        $user = User::factory()->create(['role' => 'library-user']);
        $book = Book::factory()->create([
            'directory_path' => "Jeffery H. Haskell/Grimm's War/09 The Longest Battle",
        ]);
        $this->actingAs($user, 'api');

        $payload = [
            'events' => [
                [
                    'id' => 'test-event-suffix',
                    'bookId' => 999999999,
                    'bookPath' => "Jeffery H. Haskell/Grimm's War/09 The Longest Battle_{$book->id}",
                    'eventType' => 'BOOK_FINISH',
                    'timestampMs' => 1707945600000,
                    'positionMs' => 1234567,
                    'metadata' => [],
                    'deviceId' => 'test-device',
                    'timezone' => 'UTC',
                    'createdAt' => 1707945600000,
                ],
            ],
            'lastSyncTimestamp' => 0,
        ];

        $this->postJson('/api/v1/sync/events', $payload, [
            'X-Device-ID' => 'test-device',
            'X-Acting-As-Test' => 'true',
        ])->assertStatus(200);

        $this->assertDatabaseHas('listening_events', [
            'id' => 'test-event-suffix',
            'book_id' => $book->id,
        ]);
        $this->assertDatabaseMissing('listening_events', [
            'id' => 'test-event-suffix',
            'book_id' => 999999999,
        ]);
    }

    public function testSyncFallsBackToDirectoryPathMatchWhenBookPathHasNoIdSuffix(): void
    {
        $user = User::factory()->create(['role' => 'library-user']);
        $book = Book::factory()->create([
            'directory_path' => 'Some Author/Some Series/01 Some Book Title',
        ]);
        $this->actingAs($user, 'api');

        $payload = [
            'events' => [
                [
                    'id' => 'test-event-fallback',
                    'bookId' => 999999998,
                    'bookPath' => 'Some Author/Some Series/01 Some Book Title',
                    'eventType' => 'SESSION_END',
                    'timestampMs' => 1707945600000,
                    'positionMs' => 1234567,
                    'metadata' => [],
                    'deviceId' => 'test-device',
                    'timezone' => 'UTC',
                    'createdAt' => 1707945600000,
                ],
            ],
            'lastSyncTimestamp' => 0,
        ];

        $this->postJson('/api/v1/sync/events', $payload, [
            'X-Device-ID' => 'test-device',
            'X-Acting-As-Test' => 'true',
        ])->assertStatus(200);

        $this->assertDatabaseHas('listening_events', [
            'id' => 'test-event-fallback',
            'book_id' => $book->id,
        ]);
    }

    public function testSyncResolvesBookIdByTitleAndAuthorWhenPathDoesNotMatchAnything(): void
    {
        // Files that never went through our download manager (imported from elsewhere, or
        // synced against a title/author-keyed backend) may have a local path unrelated to the
        // server's directory structure — title+author is the last resort.
        $user = User::factory()->create(['role' => 'library-user']);
        $author = \App\Models\Author::factory()->create(['name' => 'Some Author']);
        $book = Book::factory()->create([
            'title' => 'Some Unique Title',
            'directory_path' => 'Completely/Unrelated/Path',
        ]);
        $book->authors()->attach($author->id);
        $this->actingAs($user, 'api');

        $payload = [
            'events' => [
                [
                    'id' => 'test-event-title-author',
                    'bookId' => 999999997,
                    'bookPath' => '/storage/emulated/0/Audiobooks/Some Unique Title',
                    'eventType' => 'SESSION_END',
                    'timestampMs' => 1707945600000,
                    'positionMs' => 1234567,
                    'metadata' => [
                        'fallbackTitle' => 'Some Unique Title',
                        'fallbackAuthor' => 'Some Author',
                    ],
                    'deviceId' => 'test-device',
                    'timezone' => 'UTC',
                    'createdAt' => 1707945600000,
                ],
            ],
            'lastSyncTimestamp' => 0,
        ];

        $this->postJson('/api/v1/sync/events', $payload, [
            'X-Device-ID' => 'test-device',
            'X-Acting-As-Test' => 'true',
        ])->assertStatus(200);

        $this->assertDatabaseHas('listening_events', [
            'id' => 'test-event-title-author',
            'book_id' => $book->id,
        ]);
    }
}
