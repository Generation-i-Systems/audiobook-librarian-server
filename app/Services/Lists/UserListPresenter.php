<?php

declare(strict_types=1);

namespace App\Services\Lists;

use App\Models\UserList;
use App\Models\UserListItem;
use App\Models\UserListMember;

/**
 * The JSON shapes of shared book lists, so every list endpoint answers the same way.
 */
class UserListPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function list(UserList $list, int $viewerId): array
    {
        return [
            'id' => $list->string_id,
            'name' => $list->name,
            'description' => $list->description,
            'sort_mode' => $list->sort_mode,
            'is_default' => (bool) $list->is_default,
            'created_at' => $list->created_at,
            'updated_at' => $list->updated_at,
            'role' => $list->roleFor($viewerId),
            'owner' => $this->person($list->user),
            'shared' => $list->members()->exists(),
            'member_count' => $this->acceptedMemberCount($list),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function item(UserListItem $item): array
    {
        return [
            'book_id' => $item->book_id,
            'added_at' => $item->added_at,
            'position' => $item->position,
            'note' => $item->note,
            'added_by' => $item->addedBy ? $this->person($item->addedBy) : null,
            'updated_at' => $item->updated_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function member(UserListMember $member): array
    {
        return [
            'user_id' => $member->user_id,
            'name' => $member->user->name,
            'role' => $member->role,
            'status' => $member->status,
            'invited_via' => $member->invited_via,
            'created_at' => $member->created_at,
            'accepted_at' => $member->accepted_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function owner(UserList $list): array
    {
        return [
            'user_id' => $list->user_id,
            'name' => $list->user->name,
            'role' => UserList::ROLE_OWNER,
            'status' => UserListMember::STATUS_ACCEPTED,
            'invited_via' => null,
            'created_at' => $list->created_at,
            'accepted_at' => $list->created_at,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function pendingShare(UserListMember $member): array
    {
        $list = $member->userList;

        return [
            'list_id' => $list->string_id,
            'name' => $list->name,
            'owner' => $this->person($list->user),
            'role' => $member->role,
            'invited_via' => $member->invited_via,
            'invited_at' => $member->created_at,
        ];
    }

    /**
     * What someone sees before joining: no books, only enough to decide.
     *
     * @return array<string, mixed>
     */
    public function preview(UserList $list): array
    {
        return [
            'id' => $list->string_id,
            'name' => $list->name,
            'description' => $list->description,
            'owner' => $this->person($list->user),
            'book_count' => $list->items()->count(),
            'member_count' => $this->acceptedMemberCount($list),
        ];
    }

    /**
     * @return array{id: int, name: string}
     */
    public function person(\App\Models\User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name];
    }

    private function acceptedMemberCount(UserList $list): int
    {
        return $list->members()->where('status', UserListMember::STATUS_ACCEPTED)->count();
    }
}
