<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Cluster\ChangeFeed;
use App\Services\Cluster\ClusterClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClusterController extends Controller
{
    public function identity(ClusterClock $clock): JsonResponse
    {
        return response()->json(['server_id' => $clock->serverId()]);
    }

    public function changes(Request $request, ChangeFeed $feed): JsonResponse
    {
        $validated = $request->validate([
            'cursor' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1'],
        ]);

        return response()->json($feed->since((int) ($validated['cursor'] ?? 0), (int) ($validated['limit'] ?? 500)));
    }

    public function users(): JsonResponse
    {
        return response()->json(['users' => User::withTrashed()->whereNotNull('sync_uuid')->orderBy('id')
            ->get(['sync_uuid', 'email'])
            ->map(fn (User $user): array => ['uuid' => (string) $user->sync_uuid, 'email' => (string) $user->email])
            ->all()]);
    }
}
