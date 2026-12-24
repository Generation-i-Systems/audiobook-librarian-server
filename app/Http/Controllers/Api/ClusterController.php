<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Cluster\ChangeFeed;
use App\Services\Cluster\ChangeApplier;
use App\Services\Cluster\ClusterClock;
use App\Services\Cluster\PendingChanges;
use App\Services\Cluster\SyncSchema;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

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

    public function apply(Request $request): JsonResponse
    {
        $request->validate([
            'changes' => ['required', 'array', 'max:' . ChangeFeed::MAX_LIMIT],
            'changes.*.entity' => ['required', 'string', Rule::in(SyncSchema::names())],
            'changes.*.uuid' => ['required', 'string'],
        ]);

        $applier = app(ChangeApplier::class);
        $applied = DB::transaction(static function () use ($request, $applier): int {
            $count = 0;
            foreach ((array) $request->input('changes') as $packet) {
                $applier->apply((array) $packet);
                $count++;
            }
            app(PendingChanges::class)->retry();

            return $count;
        });

        return response()->json(['applied' => $applied]);
    }

    public function identities(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'entity' => ['required', 'string', Rule::in(SyncSchema::linkableEntities())],
            'cursor' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1'],
        ]);
        $entity = (string) $validated['entity'];
        $column = (string) SyncSchema::linkColumn($entity);
        $limit = max(1, min((int) ($validated['limit'] ?? 1000), ChangeFeed::MAX_LIMIT));

        $rows = (new (SyncSchema::model($entity))())->newQuery()->withoutGlobalScope(SoftDeletingScope::class)
            ->whereNotNull('sync_uuid')->where('id', '>', (int) ($validated['cursor'] ?? 0))
            ->orderBy('id')->limit($limit + 1)->get(['id', 'sync_uuid', $column]);
        $page = $rows->take($limit);

        return response()->json([
            'records' => $page->map(fn ($row): array => ['uuid' => (string) $row->getAttribute('sync_uuid'), 'key' => (string) $row->getAttribute($column)])->all(),
            'next_cursor' => (int) ($page->last()?->getKey() ?? ($validated['cursor'] ?? 0)),
            'has_more' => $rows->count() > $limit,
        ]);
    }

    public function users(): JsonResponse
    {
        return response()->json(['users' => User::withTrashed()->whereNotNull('sync_uuid')->orderBy('id')
            ->get(['sync_uuid', 'email'])
            ->map(fn (User $user): array => ['uuid' => (string) $user->sync_uuid, 'email' => (string) $user->email])
            ->all()]);
    }
}
