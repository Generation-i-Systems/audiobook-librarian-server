<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ClusterPeer;
use App\Services\Cluster\PeerSignature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyClusterPeer
{
    public function __construct(private readonly PeerSignature $signature)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('cluster.enabled')) {
            return response()->json(['error' => 'Clustering is not enabled'], 404);
        }
        if (! $request->isSecure() && ! config('cluster.allow_insecure') && ! app()->environment('local', 'testing')) {
            return response()->json(['error' => 'HTTPS is required'], 426);
        }

        $timestamp = (int) $request->header('X-Cluster-Timestamp', '0');
        $signature = (string) $request->header('X-Cluster-Signature', '');
        $path = '/' . ltrim($request->getPathInfo(), '/') . ($request->getQueryString() !== null && $request->getQueryString() !== '' ? '?' . $request->getQueryString() : '');
        $peer = ClusterPeer::query()->where('enabled', true)->get()->first(
            fn (ClusterPeer $candidate): bool => $this->signature->verify(
                $candidate->secret,
                $request->method(),
                $path,
                $timestamp,
                $request->getContent(),
                $signature
            )
        );
        if ($peer === null) {
            return response()->json(['error' => 'Invalid cluster signature'], 401);
        }

        $request->attributes->set('cluster_peer', $peer);

        return $next($request);
    }
}
