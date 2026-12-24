<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ClusterPeer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireArchivePeer
{
    public function handle(Request $request, Closure $next): Response
    {
        $peer = $request->attributes->get('cluster_peer');
        if (! $peer instanceof ClusterPeer || ! $peer->acceptsArchives()) {
            return response()->json(['error' => 'This peer is not registered for archive transfer'], 403);
        }

        return $next($request);
    }
}
