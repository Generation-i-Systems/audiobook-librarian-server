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
     * Stream a (possibly partial) file into an open, writable handle, asking only for the bytes after $offset.
     *
     * @param array<string, scalar> $query
     * @param resource $sink
     */
    public function download(ClusterPeer $peer, string $path, array $query, $sink, int $offset = 0): Response
    {
        ksort($query);
        $signedPath = $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $headers = $this->signature->headers($peer->secret, $this->clock->serverId(), 'GET', $signedPath, '');
        if ($offset > 0) {
            $headers['Range'] = 'bytes=' . $offset . '-';
        }

        return Http::withHeaders($headers)
            ->timeout(3600)
            ->sink($sink)
            ->get(rtrim($peer->url, '/') . $signedPath)
            ->throw();
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function post(ClusterPeer $peer, string $path, array $payload): Response
    {
        $body = (string) json_encode($payload);
        $headers = $this->signature->headers($peer->secret, $this->clock->serverId(), 'POST', $path, $body);

        return Http::withHeaders($headers)
            ->acceptJson()
            ->timeout(60)
            ->withBody($body, 'application/json')
            ->post(rtrim($peer->url, '/') . $path)
            ->throw();
    }

    /**
     * @param array<string, scalar> $query
     */
    public function get(ClusterPeer $peer, string $path, array $query = []): Response
    {
        ksort($query);
        $signedPath = $path . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $headers = $this->signature->headers($peer->secret, $this->clock->serverId(), 'GET', $signedPath, '');

        return Http::withHeaders($headers)
            ->acceptJson()
            ->timeout(30)
            ->get(rtrim($peer->url, '/') . $signedPath)
            ->throw();
    }
}
