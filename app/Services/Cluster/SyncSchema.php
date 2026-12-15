<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use App\Models\Author;
use App\Models\Book;
use App\Models\Genre;
use App\Models\Narrator;
use App\Models\Publisher;
use App\Models\Series;
use App\Models\User;

class SyncSchema
{
    public const RELATION_MANY = 'many';

    public const RELATION_NUMBERED = 'numbered';

    public const RELATION_ONE = 'one';

    /**
     * @return array<string, array{model: class-string<\Illuminate\Database\Eloquent\Model>, fields: array<int, string>, relations: array<string, array{type: string, entity: string, column?: string}>}>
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
}
