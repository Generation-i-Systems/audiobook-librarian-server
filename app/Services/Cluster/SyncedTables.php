<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use App\Models\Author;
use App\Models\Book;
use App\Models\Genre;
use App\Models\ListeningGoal;
use App\Models\Narrator;
use App\Models\Publisher;
use App\Models\Series;
use App\Models\User;
use App\Models\UserList;

class SyncedTables
{
    /**
     * Tables that carry a sync_uuid, mapped to their models.
     *
     * @return array<string, class-string<\Illuminate\Database\Eloquent\Model>>
     */
    public static function models(): array
    {
        return [
            'books' => Book::class,
            'authors' => Author::class,
            'narrators' => Narrator::class,
            'series' => Series::class,
            'genres' => Genre::class,
            'publishers' => Publisher::class,
            'users' => User::class,
            'user_lists' => UserList::class,
            'listening_goals' => ListeningGoal::class,
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function names(): array
    {
        return array_keys(self::models());
    }
}
