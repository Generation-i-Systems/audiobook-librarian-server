<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_list_id
 * @property int $user_id
 * @property string $role
 * @property string $status
 * @property int|null $invited_by
 * @property string $invited_via
 * @property int $created_at
 * @property int|null $accepted_at
 * @property-read \App\Models\UserList $userList
 * @property-read \App\Models\User $user
 */
class UserListMember extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACCEPTED = 'accepted';

    public const VIA_NOTIFICATION = 'notification';
    public const VIA_CODE = 'code';
    public const VIA_QR = 'qr';
    public const VIA_CHANNELS = [self::VIA_NOTIFICATION, self::VIA_CODE, self::VIA_QR];

    public $timestamps = false;

    protected $fillable = [
        'user_list_id', 'user_id', 'role', 'status', 'invited_by', 'invited_via', 'created_at', 'accepted_at',
    ];

    protected $casts = ['created_at' => 'integer', 'accepted_at' => 'integer'];

    public function userList(): BelongsTo
    {
        return $this->belongsTo(UserList::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
