<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\BookCompletionService;
use App\Services\BookTagService;
use Illuminate\Support\Facades\Auth;

class UserLibraryController extends Controller
{
    public function __construct(
        private readonly BookTagService $bookTagService,
        private readonly BookCompletionService $bookCompletionService,
    ) {
    }

    /**
     * Show the user's book queue.
     */
    public function queue()
    {
        /** @var User $user */
        $user = Auth::user();
        $queuedBooks = $user->queuedBooks()->with('book')->get();

        return view('user.library.queue', compact('queuedBooks'));
    }

    /**
     * Show the user's wishlist.
     */
    public function wishlist()
    {
        /** @var User $user */
        $user = Auth::user();
        $wishlist = $user->bookStatuses()
            ->with('book')
            ->where('status', 'wishlist')
            ->get();

        return view('user.library.wishlist', compact('wishlist'));
    }

    /**
     * Show the user's reading history (completed books).
     */
    public function history()
    {
        /** @var User $user */
        $user = Auth::user();
        $history = $this->bookCompletionService->getFinishedHistoryForUser((int) $user->id);

        return view('user.library.history', compact('history'));
    }

    /**
     * Show books other users have recommended to this user.
     */
    public function recommendations()
    {
        /** @var User $user */
        $user = Auth::user();
        $recommendations = $user->recommendationsReceived()
            ->with(['book', 'sender'])
            ->latest()
            ->get();

        return view('user.library.recommendations', compact('recommendations'));
    }

    /**
     * Show the user's reading goals (queue with target dates).
     */
    public function goals()
    {
        /** @var User $user */
        $user = Auth::user();
        $goals = $user->bookStatuses()
            ->with('book')
            ->whereIn('status', ['queue', 'in_progress'])
            ->whereNotNull('target_date')
            ->orderBy('target_date')
            ->get();

        return view('user.library.goals', compact('goals'));
    }

    /**
     * Show the user's own tags plus tags shared within their groups.
     */
    public function tags()
    {
        /** @var User $user */
        $user = Auth::user();
        $tags = $this->bookTagService->myTagsOverview($user);

        return view('user.library.tags', compact('tags'));
    }
}
