<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use App\Models\Author;
use App\Models\Book;
use App\Models\BookPosition;
use App\Models\BookProgress;
use App\Models\Bookmark;
use App\Models\FavoriteAuthor;
use App\Models\Genre;
use App\Models\ListeningEvent;
use App\Models\ListeningGoal;
use App\Models\Narrator;
use App\Models\Publisher;
use App\Models\Series;
use App\Models\User;
use App\Models\UserBookStatus;
use App\Models\UserList;
use App\Models\UserListInvite;
use App\Models\UserListItem;
use App\Models\UserListMember;

class SyncSchema
{
    public const RELATION_MANY = 'many';

    public const RELATION_NUMBERED = 'numbered';

    public const RELATION_ONE = 'one';

    /**
     * Entities with `keys` have no sync_uuid: their identity is derived from those key columns (see RecordIdentity)
     * and a hard delete is synced as a `_deleted` clock when `hard_delete` is true.
     *
     * @return array<string, array{model: class-string<\Illuminate\Database\Eloquent\Model>, fields: array<int, string>, relations: array<string, array{type: string, entity: string, column?: string}>, keys?: array<int, array{name: string, column: string, entity?: string}>, hard_delete?: bool}>
     */
    public static function entities(): array
    {
        return [
            'books' => [
                'model' => Book::class,
                'fields' => [
                    'title', 'description', 'directory_path', 'release_date', 'cover_image', 'language', 'asin',
                    'source', 'duration', 'needs_review', 'needs_review_reasons', 'audio_file_count', 'file_tags',
                    'audible_info', 'google_books_info', 'hardcover_info', 'audiobook_bay_info', 'librivox_id',
                    'librivox_info', 'year', 'deleted_at',
                ],
                'relations' => [
                    'authors' => ['type' => self::RELATION_MANY, 'entity' => 'authors'],
                    'narrators' => ['type' => self::RELATION_MANY, 'entity' => 'narrators'],
                    'genres' => ['type' => self::RELATION_MANY, 'entity' => 'genres'],
                    'series' => ['type' => self::RELATION_NUMBERED, 'entity' => 'series'],
                    'publisher' => ['type' => self::RELATION_ONE, 'entity' => 'publishers', 'column' => 'publisher_id'],
                ],
            ],
            'users' => [
                'model' => User::class,
                'fields' => [
                    'name', 'username', 'email', 'photo_url', 'password', 'role', 'email_verified_at', 'google_id',
                    'facebook_id', 'apple_id', 'must_change_password', 'is_filter_manager', 'community_family_only',
                    'community_share_progress', 'locale', 'admin_notes', 'deleted_at',
                ],
                'relations' => [
                    'parent' => ['type' => self::RELATION_ONE, 'entity' => 'users', 'column' => 'parent_user_id'],
                ],
            ],
            'book_positions' => [
                'model' => BookPosition::class,
                'keys' => self::userBookDeviceKeys(),
                'hard_delete' => true,
                'fields' => [
                    'position_ms', 'progress_percentage', 'current_chapter', 'current_chapter_name', 'completed',
                    'last_event_timestamp_ms', 'last_event_id', 'furthest_position_ms', 'furthest_position_at_ms',
                ],
                'relations' => [],
            ],
            'book_progress' => [
                'model' => BookProgress::class,
                'keys' => self::userBookDeviceKeys(),
                'hard_delete' => true,
                'fields' => [
                    'current_position_seconds', 'total_duration_seconds', 'progress_percentage', 'current_chapter',
                    'current_chapter_name', 'last_listened_at', 'completed', 'completed_at',
                ],
                'relations' => [],
            ],
            'bookmarks' => [
                'model' => Bookmark::class,
                'keys' => [
                    ['name' => 'user', 'column' => 'user_id', 'entity' => 'users'],
                    ['name' => 'string_id', 'column' => 'string_id'],
                ],
                'fields' => [
                    'device_id', 'device_name', 'title', 'chapter', 'chapter_number', 'chapter_title', 'position',
                    'position_ms', 'notes', 'is_auto', 'deleted_at',
                ],
                'relations' => [
                    'book' => ['type' => self::RELATION_ONE, 'entity' => 'books', 'column' => 'book_id'],
                ],
            ],
            'user_book_status' => [
                'model' => UserBookStatus::class,
                'keys' => [
                    ['name' => 'user', 'column' => 'user_id', 'entity' => 'users'],
                    ['name' => 'book', 'column' => 'book_id', 'entity' => 'books'],
                ],
                'hard_delete' => true,
                'fields' => [
                    'title', 'author', 'status', 'status_detail', 'read_count', 'target_date', 'started_at',
                    'finished_at', 'marked_read_at', 'order',
                ],
                'relations' => [],
            ],
            'favorite_authors' => [
                'model' => FavoriteAuthor::class,
                'keys' => [
                    ['name' => 'user', 'column' => 'user_id', 'entity' => 'users'],
                    ['name' => 'author_name', 'column' => 'author_name'],
                ],
                'hard_delete' => true,
                'fields' => ['notify_email', 'last_notification_sent_at'],
                'relations' => [],
            ],
            'listening_events' => [
                'model' => ListeningEvent::class,
                'keys' => [['name' => 'id', 'column' => 'id']],
                'fields' => ['event_type', 'timestamp_ms', 'position_ms', 'metadata', 'device_id', 'timezone', 'sync_status', 'created_at',
                    'synced_at',
                ],
                'relations' => [
                    'user' => ['type' => self::RELATION_ONE, 'entity' => 'users', 'column' => 'user_id'],
                    'book' => ['type' => self::RELATION_ONE, 'entity' => 'books', 'column' => 'book_id'],
                ],
            ],
            'user_lists' => [
                'model' => UserList::class,
                'hard_delete' => true,
                'fields' => ['string_id', 'name', 'description', 'sort_mode', 'is_default', 'created_at', 'updated_at'],
                'relations' => [
                    'user' => ['type' => self::RELATION_ONE, 'entity' => 'users', 'column' => 'user_id'],
                ],
            ],
            'user_list_items' => [
                'model' => UserListItem::class,
                'keys' => [
                    ['name' => 'list', 'column' => 'user_list_id', 'entity' => 'user_lists'],
                    ['name' => 'book', 'column' => 'book_id', 'entity' => 'books'],
                ],
                'hard_delete' => true,
                'fields' => ['added_at', 'position', 'note', 'updated_at'],
                'relations' => [
                    'addedBy' => ['type' => self::RELATION_ONE, 'entity' => 'users', 'column' => 'added_by'],
                ],
            ],
            'user_list_members' => [
                'model' => UserListMember::class,
                'keys' => [
                    ['name' => 'list', 'column' => 'user_list_id', 'entity' => 'user_lists'],
                    ['name' => 'user', 'column' => 'user_id', 'entity' => 'users'],
                ],
                'hard_delete' => true,
                'fields' => ['role', 'status', 'invited_via', 'created_at', 'accepted_at'],
                'relations' => [
                    'inviter' => ['type' => self::RELATION_ONE, 'entity' => 'users', 'column' => 'invited_by'],
                ],
            ],
            'user_list_invites' => [
                'model' => UserListInvite::class,
                'keys' => [
                    ['name' => 'list', 'column' => 'user_list_id', 'entity' => 'user_lists'],
                    ['name' => 'code', 'column' => 'code'],
                ],
                'hard_delete' => true,
                'fields' => ['role', 'expires_at', 'revoked_at', 'use_count', 'created_at'],
                'relations' => [
                    'creator' => ['type' => self::RELATION_ONE, 'entity' => 'users', 'column' => 'created_by'],
                ],
            ],
            'listening_goals' => [
                'model' => ListeningGoal::class,
                'hard_delete' => true,
                'fields' => [
                    'period_type', 'metric', 'target_minutes', 'book_title', 'book_author', 'start_date', 'end_date',
                    'is_active',
                ],
                'relations' => [
                    'user' => ['type' => self::RELATION_ONE, 'entity' => 'users', 'column' => 'user_id'],
                    'genre' => ['type' => self::RELATION_ONE, 'entity' => 'genres', 'column' => 'genre_id'],
                    'series' => ['type' => self::RELATION_ONE, 'entity' => 'series', 'column' => 'series_id'],
                    'author' => ['type' => self::RELATION_ONE, 'entity' => 'authors', 'column' => 'author_id'],
                    'book' => ['type' => self::RELATION_ONE, 'entity' => 'books', 'column' => 'book_id'],
                ],
            ],
            'authors' => ['model' => Author::class, 'fields' => ['name', 'deleted_at'], 'relations' => []],
            'narrators' => [
                'model' => Narrator::class,
                'fields' => ['name', 'normalized_name', 'deleted_at'],
                'relations' => [],
            ],
            'series' => [
                'model' => Series::class,
                'fields' => ['name', 'is_collection', 'deleted_at'],
                'relations' => [],
            ],
            'genres' => [
                'model' => Genre::class,
                'fields' => ['name', 'emoji', 'icon_path', 'is_fiction', 'deleted_at'],
                'relations' => [],
            ],
            'publishers' => [
                'model' => Publisher::class,
                'fields' => ['name', 'slug', 'description', 'website', 'logo', 'is_active', 'deleted_at'],
                'relations' => [],
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function names(): array
    {
        return array_keys(self::entities());
    }

    /**
     * @return array<int, string>
     */
    public static function fields(string $entity): array
    {
        return self::entities()[$entity]['fields'] ?? throw new \InvalidArgumentException("Unknown entity {$entity}");
    }

    /**
     * @return array<string, array{type: string, entity: string, column?: string}>
     */
    public static function relations(string $entity): array
    {
        return self::entities()[$entity]['relations']
            ?? throw new \InvalidArgumentException("Unknown entity {$entity}");
    }

    /**
     * @return class-string<\Illuminate\Database\Eloquent\Model>
     */
    public static function model(string $entity): string
    {
        return self::entities()[$entity]['model'] ?? throw new \InvalidArgumentException("Unknown entity {$entity}");
    }

    /**
     * @return array<int, array{name: string, column: string, entity?: string}>
     */
    public static function keys(string $entity): array
    {
        return self::entities()[$entity]['keys'] ?? [];
    }

    /**
     * The column that identifies the same real-world record on two independently built servers, for entities
     * that have a sync_uuid (users are paired by email through UserLinker).
     */
    public static function linkColumn(string $entity): ?string
    {
        return match ($entity) {
            'books' => 'directory_path',
            'authors', 'narrators', 'series', 'genres', 'publishers' => 'name',
            default => null,
        };
    }

    /**
     * @return array<int, string>
     */
    public static function linkableEntities(): array
    {
        return array_values(array_filter(self::names(), static fn (string $entity): bool => self::linkColumn($entity) !== null));
    }

    public static function isKeyed(string $entity): bool
    {
        return self::keys($entity) !== [];
    }

    public static function syncsHardDeletes(string $entity): bool
    {
        return (bool) (self::entities()[$entity]['hard_delete'] ?? false);
    }

    /**
     * @return array<int, array{name: string, column: string, entity?: string}>
     */
    private static function userBookDeviceKeys(): array
    {
        return [
            ['name' => 'user', 'column' => 'user_id', 'entity' => 'users'],
            ['name' => 'book', 'column' => 'book_id', 'entity' => 'books'],
            ['name' => 'device_id', 'column' => 'device_id'],
        ];
    }
}
