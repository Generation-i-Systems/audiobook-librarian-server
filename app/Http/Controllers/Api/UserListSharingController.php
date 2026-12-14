<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\AuthorizesListAccess;
use App\Http\Controllers\Controller;
use App\Models\BlockedEntity;
use App\Models\User;
use App\Models\UserList;
use App\Models\UserListInvite;
use App\Models\UserListMember;
use App\Models\UserNotification;
use App\Services\Community\CommunityAudience;
use App\Services\Community\CommunityNotifier;
use App\Services\Lists\UserListPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Sharing a book list with other users of this server: a pending share sent to a person (which
 * raises a notification), or a short code / QR code anyone can redeem. Both end in the same
 * explicit accept (or decline, optionally blocking the sender). Refused where community features
 * are unavailable (see EnsureCommunityAvailable).
 */
class UserListSharingController extends Controller
{
    use AuthorizesListAccess;

    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const CODE_LENGTH = 8;
    private const CODE_LIFETIME_DAYS = 7;

    public function __construct(
        private readonly UserListPresenter $presenter,
        private readonly CommunityAudience $audience,
        private readonly CommunityNotifier $notifier,
    ) {
    }

    /** POST /lists/{list}/shares — send a pending share to a user and notify them */
    public function share(Request $request, UserList $list): JsonResponse
    {
        $this->authorizeList('manage', $list);
        $owner = $this->currentUser();

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id', Rule::notIn([$owner->id])],
            'role'    => ['nullable', Rule::in(UserList::MEMBER_ROLES)],
        ]);
        if ($this->refuseDefault($list)) {
            return $this->defaultListResponse();
        }

        $recipient = User::findOrFail($validated['user_id']);
        $role = $validated['role'] ?? UserList::ROLE_EDITOR;

        $existing = $list->members()->where('user_id', $recipient->id)->first();
        if ($existing) {
            return response()->json(['member' => $this->presenter->member($existing->load('user'))]);
        }

        if (!$this->audience->canReachUser($owner, $recipient)) {
            return response()->json(['member' => $this->unrecordedShare($recipient, $role)], 201);
        }

        $member = UserListMember::create([
            'user_list_id' => $list->id,
            'user_id'      => $recipient->id,
            'role'         => $role,
            'status'       => UserListMember::STATUS_PENDING,
            'invited_by'   => $owner->id,
            'invited_via'  => UserListMember::VIA_NOTIFICATION,
            'created_at'   => self::nowMs(),
        ]);

        $this->notifier->notify($recipient, UserNotification::TYPE_LIST_SHARE, $owner, [
            'list_id'    => $list->string_id,
            'list_name'  => $list->name,
            'owner_name' => $owner->name,
            'role'       => $role,
        ]);

        return response()->json(['member' => $this->presenter->member($member->load('user'))], 201);
    }

    /** GET /lists/{list}/members — owner first; the owner also sees people who have not accepted */
    public function members(UserList $list): JsonResponse
    {
        $this->authorizeList('view', $list);

        $isOwner = $list->roleFor(Auth::id()) === UserList::ROLE_OWNER;
        $query = $list->members()->with('user')->orderBy('id');
        if (!$isOwner) {
            $query->where('status', UserListMember::STATUS_ACCEPTED);
        }

        $members = $query->get()->map(fn (UserListMember $member) => $this->presenter->member($member));

        $owner = $this->presenter->owner($list->load('user'));

        return response()->json(['members' => $members->prepend($owner)->values()]);
    }

    /** PATCH /lists/{list}/members/{userId} — owner makes a member an editor or view-only */
    public function updateMember(Request $request, UserList $list, int $userId): JsonResponse
    {
        $this->authorizeList('manage', $list);

        $validated = $request->validate(['role' => ['required', Rule::in(UserList::MEMBER_ROLES)]]);

        $member = $list->members()->where('user_id', $userId)->firstOrFail();
        $member->update(['role' => $validated['role']]);

        return response()->json(['member' => $this->presenter->member($member->load('user'))]);
    }

    /** DELETE /lists/{list}/members/{userId} — the owner removes anyone; a member can leave */
    public function removeMember(UserList $list, int $userId): JsonResponse
    {
        abort_unless(
            $userId === Auth::id() || $list->roleFor(Auth::id()) === UserList::ROLE_OWNER,
            403,
            'Forbidden',
        );

        $list->members()->where('user_id', $userId)->firstOrFail()->delete();

        return response()->json(['message' => 'Member removed']);
    }

    /** POST /lists/{list}/accept */
    public function accept(UserList $list): JsonResponse
    {
        $member = $this->ownMembership($list);
        if ($member->status === UserListMember::STATUS_ACCEPTED) {
            return response()->json(['message' => 'Already a member.'], 422);
        }

        $member->update(['status' => UserListMember::STATUS_ACCEPTED, 'accepted_at' => self::nowMs()]);

        return response()->json(['list' => $this->presenter->list($list->refresh(), (int) Auth::id())]);
    }

    /** POST /lists/{list}/decline — optionally also block the person who sent the share */
    public function decline(Request $request, UserList $list): JsonResponse
    {
        $validated = $request->validate(['block' => 'nullable|boolean']);
        $member = $this->ownMembership($list);
        if ($member->status === UserListMember::STATUS_ACCEPTED) {
            return response()->json(['message' => 'Already a member; leave the list instead.'], 422);
        }

        if (($validated['block'] ?? false) && $member->invited_by !== null) {
            $this->blockSender($this->currentUser(), User::findOrFail($member->invited_by));
        }
        $member->delete();

        return response()->json(['message' => 'Share declined']);
    }

    /** GET /lists/{list}/invites — the owner's live codes */
    public function invites(UserList $list): JsonResponse
    {
        $this->authorizeList('manage', $list);

        $invites = $list->invites()->whereNull('revoked_at')->where('expires_at', '>', self::nowMs())
            ->orderBy('id')->get()->map(fn (UserListInvite $invite) => $this->formatInvite($invite));

        return response()->json(['invites' => $invites]);
    }

    /** POST /lists/{list}/invites — mint a short code (also used inside the QR code) */
    public function createInvite(Request $request, UserList $list): JsonResponse
    {
        $this->authorizeList('manage', $list);
        $validated = $request->validate(['role' => ['nullable', Rule::in(UserList::MEMBER_ROLES)]]);
        if ($this->refuseDefault($list)) {
            return $this->defaultListResponse();
        }

        $now = self::nowMs();
        $invite = UserListInvite::create([
            'user_list_id' => $list->id,
            'code'         => $this->newCode(),
            'role'         => $validated['role'] ?? UserList::ROLE_EDITOR,
            'created_by'   => Auth::id(),
            'expires_at'   => now()->addDays(self::CODE_LIFETIME_DAYS)->getTimestampMs(),
            'use_count'    => 0,
            'created_at'   => $now,
        ]);

        return response()->json(['invite' => $this->formatInvite($invite)], 201);
    }

    /** DELETE /lists/{list}/invites/{code} */
    public function revokeInvite(UserList $list, string $code): JsonResponse
    {
        $this->authorizeList('manage', $list);

        $invite = $list->invites()->where('code', $this->normalizeCode($code))->firstOrFail();
        $invite->update(['revoked_at' => self::nowMs()]);

        return response()->json(['message' => 'Code revoked']);
    }

    /** GET /lists/join/{code} — what the code opens, without joining */
    public function preview(string $code): JsonResponse
    {
        $invite = $this->usableInvite($code);
        if ($invite instanceof JsonResponse) {
            return $invite;
        }

        return response()->json(['list' => $this->presenter->preview($invite->userList->load('user'))]);
    }

    /** POST /lists/join/{code} — ask to join; the person still has to accept the pending share */
    public function redeem(Request $request, string $code): JsonResponse
    {
        $validated = $request->validate([
            'via' => ['nullable', Rule::in([UserListMember::VIA_CODE, UserListMember::VIA_QR])],
        ]);
        $invite = $this->usableInvite($code);
        if ($invite instanceof JsonResponse) {
            return $invite;
        }

        $list = $invite->userList->load('user');
        $user = $this->currentUser();
        if ($list->user_id === $user->id) {
            return response()->json(['message' => 'This is your own list.'], 422);
        }

        $existing = $list->members()->where('user_id', $user->id)->first();
        if ($existing) {
            $status = $existing->status === UserListMember::STATUS_ACCEPTED ? 'member' : 'pending';

            return response()->json(['status' => $status, 'list' => $this->presenter->preview($list)]);
        }

        UserListMember::create([
            'user_list_id' => $list->id,
            'user_id'      => $user->id,
            'role'         => $invite->role,
            'status'       => UserListMember::STATUS_PENDING,
            'invited_by'   => $invite->created_by ?? $list->user_id,
            'invited_via'  => $validated['via'] ?? UserListMember::VIA_CODE,
            'created_at'   => self::nowMs(),
        ]);
        $invite->increment('use_count');

        return response()->json(['status' => 'pending', 'list' => $this->presenter->preview($list)], 201);
    }

    private function usableInvite(string $code): UserListInvite|JsonResponse
    {
        $invite = UserListInvite::with('userList.user')->where('code', $this->normalizeCode($code))->first();
        if (!$invite) {
            return response()->json(['message' => 'Code not found.'], 404);
        }
        if (!$invite->isUsable(self::nowMs())) {
            return response()->json(['message' => 'This code has expired or was revoked.'], 410);
        }
        $owner = $invite->userList->user;
        if ($owner->id !== Auth::id() && !$this->audience->canReachUser($owner, $this->currentUser())) {
            return response()->json(['message' => 'Code not found.'], 404);
        }

        return $invite;
    }

    private function ownMembership(UserList $list): UserListMember
    {
        $member = $list->members()->where('user_id', Auth::id())->first();
        abort_if($member === null, 403, 'Forbidden');

        return $member;
    }

    private function blockSender(User $blocker, User $sender): void
    {
        BlockedEntity::firstOrCreate(
            [
                'user_id' => $blocker->id,
                'entity_type' => BlockedEntity::TYPE_USER,
                'entity_value' => (string) $sender->id,
            ],
            [
                'string_id'     => (string) Str::uuid(),
                'entity_ref_id' => $sender->id,
                'entity_label'  => $sender->name,
                'created_at'    => self::nowMs(),
            ],
        );
    }

    /**
     * What a blocked-out share looks like to the owner: success, with nothing recorded, so a block
     * is not revealed to the person it keeps out.
     *
     * @return array<string, mixed>
     */
    private function unrecordedShare(User $recipient, string $role): array
    {
        return [
            'user_id' => $recipient->id,
            'name' => $recipient->name,
            'role' => $role,
            'status' => UserListMember::STATUS_PENDING,
            'invited_via' => UserListMember::VIA_NOTIFICATION,
        ];
    }

    private function refuseDefault(UserList $list): bool
    {
        return $list->is_default;
    }

    private function defaultListResponse(): JsonResponse
    {
        return response()->json(['message' => 'The default list cannot be shared.'], 422);
    }

    private function newCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
        } while (UserListInvite::where('code', $code)->exists());

        return $code;
    }

    private function normalizeCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    /**
     * @return array<string, mixed>
     */
    private function formatInvite(UserListInvite $invite): array
    {
        return [
            'code' => $invite->code,
            'role' => $invite->role,
            'expires_at' => $invite->expires_at,
            'use_count' => $invite->use_count,
            'created_at' => $invite->created_at,
        ];
    }

    private function currentUser(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }

    private static function nowMs(): int
    {
        return now()->getTimestampMs();
    }
}
