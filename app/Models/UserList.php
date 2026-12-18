<?php

namespace App\Models;

use App\Traits\HasSyncUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

/**
 * @property int $id
 * @property int $user_id
 * @property string $string_id
 * @property string $name
 * @property string|null $description
 * @property string $sort_mode
 * @property bool $is_default
 * @property int $created_at
 * @property int $updated_at
 * @property-read \App\Models\User $user
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\UserListItem> $items
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\UserListMember> $members
 */
class UserList extends Model
{
    use HasSyncUuid;

    public const ROLE_OWNER = 'owner';
    public const ROLE_EDITOR = 'editor';
    public const ROLE_VIEWER = 'viewer';
    public const MEMBER_ROLES = [self::ROLE_EDITOR, self::ROLE_VIEWER];

    public const SORT_ADDED = 'added';
    public const SORT_TITLE = 'title';
    public const SORT_AUTHOR = 'author';
    public const SORT_MANUAL = 'manual';
    public const SORT_MODES = [self::SORT_ADDED, self::SORT_TITLE, self::SORT_AUTHOR, self::SORT_MANUAL];

    public $timestamps = false;

    protected $fillable = [
        'user_id', 'string_id', 'name', 'description', 'sort_mode', 'is_default', 'created_at', 'updated_at',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'created_at' => 'integer',
        'updated_at' => 'integer',
    ];

    /** Route-model bind on the client-generated uuid, not the internal auto-increment id. */
    public function getRouteKeyName(): string
    {
        return 'string_id';
    }

    /**
     * Prefer a list the signed-in user owns or was invited to, so another user's list that happens to
     * reuse the same client-generated id can never hide a shared list; fall back to any list with the
     * id so the policy answers 403 rather than 404 for lists the user cannot see.
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        $userId = Auth::id();
        $query = $this->newQuery()->where($field ?? $this->getRouteKeyName(), $value);

        $related = (clone $query)->relatedTo($userId)->first();

        return $related ?? $query->first();
    }

    /** @param Builder<UserList> $query */
    public function scopeRelatedTo(Builder $query, int|string|null $userId): void
    {
        $query->where(function (Builder $inner) use ($userId) {
            $inner->where('user_id', $userId)
                ->orWhereHas('members', fn (Builder $members) => $members->where('user_id', $userId));
        });
    }

    /** The user's role on this list: owner, editor, viewer, or null when not an accepted member. */
    public function roleFor(int|string|null $userId): ?string
    {
        if ($userId === null) {
            return null;
        }
        if ($this->user_id === (int) $userId) {
            return self::ROLE_OWNER;
        }

        return $this->members()->where('user_id', $userId)->where('status', UserListMember::STATUS_ACCEPTED)
            ->value('role');
    }

    /**
     * Puts the given books first in that order; books not listed keep their relative order after them.
     *
     * @param list<int> $bookIds
     */
    public function reorderItems(array $bookIds, int $nowMs): void
    {
        $current = $this->items()->orderBy('position')->orderBy('id')->pluck('id', 'book_id');
        $ordered = collect($bookIds)->merge($current->keys()->diff($bookIds))->values();

        $this->getConnection()->transaction(function () use ($ordered, $current, $nowMs) {
            foreach ($ordered as $position => $bookId) {
                UserListItem::where('id', $current[$bookId])->update(['position' => $position]);
            }
            $this->update(['updated_at' => $nowMs]);
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<UserListItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(UserListItem::class);
    }

    /** @return HasMany<UserListMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(UserListMember::class);
    }

    /** @return HasMany<UserListInvite, $this> */
    public function invites(): HasMany
    {
        return $this->hasMany(UserListInvite::class);
    }
}
