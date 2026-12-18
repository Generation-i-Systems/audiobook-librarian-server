<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A short code (also carried in a QR code) that lets any user on the server ask to join a list.
 *
 * @property int $id
 * @property int $user_list_id
 * @property string $code
 * @property string $role
 * @property int|null $created_by
 * @property int $expires_at
 * @property int|null $revoked_at
 * @property int $use_count
 * @property int $created_at
 * @property-read \App\Models\UserList $userList
 */
class UserListInvite extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_list_id', 'code', 'role', 'created_by', 'expires_at', 'revoked_at', 'use_count', 'created_at',
    ];

    protected $casts = [
        'expires_at' => 'integer',
        'revoked_at' => 'integer',
        'use_count' => 'integer',
        'created_at' => 'integer',
    ];

    public function userList(): BelongsTo
    {
        return $this->belongsTo(UserList::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isUsable(int $nowMs): bool
    {
        return $this->revoked_at === null && $this->expires_at > $nowMs;
    }
}
