<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use App\Models\ClusterPeer;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class PeerClient
{
    public function __construct(private readonly PeerSignature $signature, private readonly ClusterClock $clock)
    {
    }

    /**
     * @param array<string, scalar> $query
     */
    public function get(ClusterPeer $peer, string $path, array $query = []): Response
    {
        ksort($query);
        $signedPath = $path . ($query === [] ? '' : '?' . http_build_query($query));
        $headers = $this->signature->headers($peer->secret, $this->clock->serverId(), 'GET', $signedPath, '');

        return Http::withHeaders($headers)
            ->acceptJson()
            ->timeout(30)
            ->get(rtrim($peer->url, '/') . $signedPath)
            ->throw();
    }
}
