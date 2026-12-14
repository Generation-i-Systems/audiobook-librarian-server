<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Concerns;

use App\Models\UserList;
use Illuminate\Support\Facades\Auth;

/**
 * Access to a book list: view = owner or accepted member, edit = owner or accepted editor,
 * manage = owner only. Checked directly instead of through Gate because admins bypass Gate checks,
 * and a user's lists stay private from admins too.
 */
trait AuthorizesListAccess
{
    protected function authorizeList(string $ability, UserList $list): void
    {
        $role = $list->roleFor(Auth::id());
        $allowed = match ($ability) {
            'view' => $role !== null,
            'edit' => in_array($role, [UserList::ROLE_OWNER, UserList::ROLE_EDITOR], true),
            'manage' => $role === UserList::ROLE_OWNER,
            default => false,
        };

        abort_unless($allowed, 403, 'Forbidden');
    }
}
