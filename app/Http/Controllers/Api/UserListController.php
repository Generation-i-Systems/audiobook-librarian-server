<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\AuthorizesListAccess;
use App\Http\Controllers\Controller;
use App\Models\UserList;
use App\Models\UserListItem;
use App\Models\UserListMember;
use App\Services\Lists\UserListPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * User-created book lists (e.g. the client's default "Read Queue" plus arbitrary custom
 * lists), which the owner can share with other users. A list carries an optional comment and the
 * owner's sort mode; each book carries an optional note, who added it and its manual position.
 * `{list}` route params bind on `UserList.string_id` (the client-generated uuid) rather than the
 * internal auto-increment id - see UserList::resolveRouteBinding(). Access follows AuthorizesListAccess.
 */
class UserListController extends Controller
{
    use AuthorizesListAccess;

    public function __construct(private readonly UserListPresenter $presenter)
    {
    }

    /** GET /lists — the user's own lists, lists shared with them, and shares waiting to be accepted */
    public function index(): JsonResponse
    {
        $userId = (int) Auth::id();

        $lists = UserList::with('user')
            ->where('user_id', $userId)
            ->orWhereHas('members', fn ($members) => $members->where('user_id', $userId)
                ->where('status', UserListMember::STATUS_ACCEPTED))
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(fn (UserList $list) => $this->presenter->list($list, $userId));

        $pending = UserListMember::with('userList.user')
            ->where('user_id', $userId)
            ->where('status', UserListMember::STATUS_PENDING)
            ->orderBy('id')
            ->get()
            ->map(fn (UserListMember $member) => $this->presenter->pendingShare($member));

        return response()->json(['lists' => $lists, 'pending_shares' => $pending]);
    }

    /** POST /lists — create a list, or update it if string_id already exists (idempotent retry) */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'string_id'   => 'required|uuid',
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'sort_mode'   => ['nullable', Rule::in(UserList::SORT_MODES)],
            'is_default'  => 'nullable|boolean',
            'created_at'  => 'required|integer',
            'updated_at'  => 'required|integer',
        ]);

        $list = UserList::where('user_id', Auth::id())->where('string_id', $validated['string_id'])->first();

        if ($list) {
            $list->update([
                'name'        => $validated['name'],
                'description' => $validated['description'] ?? $list->description,
                'sort_mode'   => $validated['sort_mode'] ?? $list->sort_mode,
                'is_default'  => $validated['is_default'] ?? false,
                'updated_at'  => $validated['updated_at'],
            ]);
        } else {
            $list = UserList::create([
                'user_id'     => Auth::id(),
                'string_id'   => $validated['string_id'],
                'name'        => $validated['name'],
                'description' => $validated['description'] ?? null,
                'sort_mode'   => $validated['sort_mode'] ?? UserList::SORT_ADDED,
                'is_default'  => $validated['is_default'] ?? false,
                'created_at'  => $validated['created_at'],
                'updated_at'  => $validated['updated_at'],
            ]);
        }

        return response()->json(['list' => $this->presenter->list($list, (int) Auth::id())], 201);
    }

    /** PATCH /lists/{list} — owner only: rename, comment, sort mode */
    public function update(Request $request, UserList $list): JsonResponse
    {
        $this->authorizeList('manage', $list);

        $validated = $request->validate([
            'name'        => 'sometimes|required|string|max:255',
            'description' => 'sometimes|nullable|string|max:2000',
            'sort_mode'   => ['sometimes', Rule::in(UserList::SORT_MODES)],
        ]);

        $list->update([...$validated, 'updated_at' => self::nowMs()]);

        return response()->json(['list' => $this->presenter->list($list->refresh(), (int) Auth::id())]);
    }

    /** DELETE /lists/{list} — owner only; members, invites and items go with it */
    public function destroy(UserList $list): JsonResponse
    {
        $this->authorizeList('manage', $list);
        $list->delete();

        return response()->json(['message' => 'List deleted']);
    }

    /** GET /lists/{list}/items — in the owner's sort mode when it is manual, newest first otherwise */
    public function items(UserList $list): JsonResponse
    {
        $this->authorizeList('view', $list);

        $query = $list->items()->with('addedBy');
        if ($list->sort_mode === UserList::SORT_MANUAL) {
            $query->orderBy('position')->orderBy('id');
        } else {
            $query->orderByDesc('added_at');
        }
        $items = $query->get();

        return response()->json(['items' => $items->map(fn ($item) => $this->presenter->item($item))]);
    }

    /** POST /lists/{list}/items — add a book, or refresh it if already present (idempotent retry) */
    public function addItem(Request $request, UserList $list): JsonResponse
    {
        $this->authorizeList('edit', $list);

        $validated = $request->validate([
            'book_id'  => 'required|integer|exists:books,id',
            'added_at' => 'required|integer',
            'note'     => 'nullable|string|max:2000',
        ]);

        $item = UserListItem::where('user_list_id', $list->id)->where('book_id', $validated['book_id'])->first();

        if ($item) {
            $item->update(array_filter([
                'added_at'   => $validated['added_at'],
                'note'       => $validated['note'] ?? null,
                'updated_at' => self::nowMs(),
            ], fn ($value) => $value !== null));
        } else {
            $item = UserListItem::create([
                'user_list_id' => $list->id,
                'book_id'      => $validated['book_id'],
                'added_at'     => $validated['added_at'],
                'position'     => $this->nextPosition($list),
                'added_by'     => Auth::id(),
                'note'         => $validated['note'] ?? null,
                'updated_at'   => self::nowMs(),
            ]);
        }

        return response()->json(['item' => $this->presenter->item($item->load('addedBy'))], 201);
    }

    /** PATCH /lists/{list}/items/{bookId} — set or clear the note on a book */
    public function updateItem(Request $request, UserList $list, int $bookId): JsonResponse
    {
        $this->authorizeList('edit', $list);

        $validated = $request->validate(['note' => 'present|nullable|string|max:2000']);

        $item = UserListItem::where('user_list_id', $list->id)->where('book_id', $bookId)->firstOrFail();
        $item->update(['note' => $validated['note'], 'updated_at' => self::nowMs()]);

        return response()->json(['item' => $this->presenter->item($item->load('addedBy'))]);
    }

    /** DELETE /lists/{list}/items/{bookId} */
    public function removeItem(UserList $list, int $bookId): JsonResponse
    {
        $this->authorizeList('edit', $list);

        UserListItem::where('user_list_id', $list->id)->where('book_id', $bookId)->delete();

        return response()->json(['message' => 'Item removed']);
    }

    /** POST /lists/{list}/reorder — the listed books go first in that order; unlisted ones follow */
    public function reorder(Request $request, UserList $list): JsonResponse
    {
        $this->authorizeList('edit', $list);

        if ($list->sort_mode !== UserList::SORT_MANUAL) {
            return response()->json(['message' => 'The list is not in manual order.'], 422);
        }

        $validated = $request->validate([
            'book_ids'   => 'required|array|min:1',
            'book_ids.*' => 'integer|distinct',
        ]);

        $unknown = array_diff($validated['book_ids'], $list->items()->pluck('book_id')->all());
        if ($unknown !== []) {
            return response()->json([
                'message' => 'Some books are not in this list.',
                'book_ids' => array_values($unknown),
            ], 422);
        }

        $list->reorderItems($validated['book_ids'], self::nowMs());

        return response()->json(['message' => 'List reordered']);
    }

    private function nextPosition(UserList $list): int
    {
        $max = $list->items()->max('position');

        return $max === null ? 0 : (int) $max + 1;
    }

    private static function nowMs(): int
    {
        return (int) round(microtime(true) * 1000);
    }
}
