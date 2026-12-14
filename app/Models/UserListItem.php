<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_list_id
 * @property int $book_id
 * @property int $added_at
 * @property int $position
 * @property int|null $added_by
 * @property string|null $note
 * @property int|null $updated_at
 * @property-read \App\Models\UserList $userList
 * @property-read \App\Models\Book $book
 */
class UserListItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_list_id', 'book_id', 'added_at', 'position', 'added_by', 'note', 'updated_at'];

    protected $casts = ['added_at' => 'integer', 'position' => 'integer', 'updated_at' => 'integer'];

    public function userList(): BelongsTo
    {
        return $this->belongsTo(UserList::class);
    }

    /** @return BelongsTo<User, $this> */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }
}
