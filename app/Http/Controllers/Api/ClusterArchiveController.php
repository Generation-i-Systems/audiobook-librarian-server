<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\FetchBookArchive;
use App\Models\Book;
use App\Models\ClusterPeer;
use App\Services\Cluster\BookArchive;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ClusterArchiveController extends Controller
{
    public function manifest(string $syncUuid, BookArchive $archive): JsonResponse
    {
        $manifest = $archive->manifest($this->book($syncUuid));

        return $manifest === null
            ? response()->json(['error' => 'This server has no files for that book'], 404)
            : response()->json($manifest);
    }

    public function file(Request $request, string $syncUuid, BookArchive $archive): BinaryFileResponse|JsonResponse
    {
        $path = $archive->resolveFile($this->book($syncUuid), (string) $request->query('path', ''));
        if ($path === null) {
            return response()->json(['error' => 'File not found'], 404);
        }

        return response()->file($path, ['Content-Type' => 'application/octet-stream', 'Accept-Ranges' => 'bytes']);
    }

    /**
     * Ask this server to download the book from the calling peer (the peer's "upload").
     */
    public function requestFetch(Request $request, string $syncUuid): JsonResponse
    {
        $book = $this->book($syncUuid);
        /** @var ClusterPeer $peer */
        $peer = $request->attributes->get('cluster_peer');
        FetchBookArchive::dispatch($peer->id, (int) $book->id);

        return response()->json(['queued' => true], 202);
    }

    private function book(string $syncUuid): Book
    {
        return Book::query()->where('sync_uuid', $syncUuid)->firstOrFail();
    }
}
