<?php

declare(strict_types=1);

namespace App\Services\Cluster;

class PeerSignature
{
    public const WINDOW_SECONDS = 300;

    public function sign(string $secret, string $method, string $path, int $timestamp, string $body): string
    {
        return hash_hmac('sha256', strtoupper($method) . "\n" . $path . "\n" . $timestamp . "\n" . hash('sha256', $body), $secret);
    }

    public function verify(
        string $secret,
        string $method,
        string $path,
        int $timestamp,
        string $body,
        string $signature,
        ?int $now = null
    ): bool {
        if (abs(($now ?? time()) - $timestamp) > self::WINDOW_SECONDS) {
            return false;
        }

        return hash_equals($this->sign($secret, $method, $path, $timestamp, $body), $signature);
    }

    /**
     * @return array<string, string>
     */
    public function headers(string $secret, string $serverId, string $method, string $path, string $body, ?int $now = null): array
    {
        $timestamp = $now ?? time();

        return [
            'X-Cluster-Server' => $serverId,
            'X-Cluster-Timestamp' => (string) $timestamp,
            'X-Cluster-Signature' => $this->sign($secret, $method, $path, $timestamp, $body),
        ];
    }
}
