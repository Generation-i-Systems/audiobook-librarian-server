<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Cluster;

use App\Services\Cluster\PeerSignature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PeerSignatureTest extends TestCase
{
    private const SECRET = 'shared-secret-for-tests';

    private const NOW = 1_800_000_000;

    /**
     * @return array<string, array{0: string, 1: string, 2: int, 3: string}>
     */
    public static function tamperedRequests(): array
    {
        return [
            'other method' => ['POST', '/api/v1/cluster/changes?cursor=5', self::NOW, ''],
            'other path' => ['GET', '/api/v1/cluster/changes?cursor=6', self::NOW, ''],
            'other body' => ['GET', '/api/v1/cluster/changes?cursor=5', self::NOW, '{"x":1}'],
        ];
    }

    public function testVerifyAcceptsTheSignatureItIssued(): void
    {
        $signature = new PeerSignature();
        $signed = $signature->sign(self::SECRET, 'get', '/api/v1/cluster/changes?cursor=5', self::NOW, '');

        $this->assertTrue($signature->verify(
            self::SECRET,
            'GET',
            '/api/v1/cluster/changes?cursor=5',
            self::NOW,
            '',
            $signed,
            self::NOW + 10
        ));
    }

    #[DataProvider('tamperedRequests')]
    public function testVerifyRejectsAnyChangeToTheSignedRequest(string $method, string $path, int $timestamp, string $body): void
    {
        $signature = new PeerSignature();
        $signed = $signature->sign(self::SECRET, 'GET', '/api/v1/cluster/changes?cursor=5', self::NOW, '');

        $this->assertFalse($signature->verify(self::SECRET, $method, $path, $timestamp, $body, $signed, self::NOW));
    }

    public function testVerifyRejectsAnotherSecret(): void
    {
        $signature = new PeerSignature();
        $signed = $signature->sign('other-secret', 'GET', '/x', self::NOW, '');

        $this->assertFalse($signature->verify(self::SECRET, 'GET', '/x', self::NOW, '', $signed, self::NOW));
    }

    public function testVerifyEnforcesTheFiveMinuteWindowInBothDirections(): void
    {
        $signature = new PeerSignature();
        $signed = $signature->sign(self::SECRET, 'GET', '/x', self::NOW, '');
        $edge = PeerSignature::WINDOW_SECONDS;

        $this->assertSame(
            [true, false, true, false],
            [
                $signature->verify(self::SECRET, 'GET', '/x', self::NOW, '', $signed, self::NOW + $edge),
                $signature->verify(self::SECRET, 'GET', '/x', self::NOW, '', $signed, self::NOW + $edge + 1),
                $signature->verify(self::SECRET, 'GET', '/x', self::NOW, '', $signed, self::NOW - $edge),
                $signature->verify(self::SECRET, 'GET', '/x', self::NOW, '', $signed, self::NOW - $edge - 1),
            ]
        );
    }

    public function testHeadersCarryServerTimestampAndTheMatchingSignature(): void
    {
        $signature = new PeerSignature();

        $headers = $signature->headers(self::SECRET, 'srv-1', 'GET', '/x', '', self::NOW);

        $this->assertSame(
            [
                'X-Cluster-Server' => 'srv-1',
                'X-Cluster-Timestamp' => (string) self::NOW,
                'X-Cluster-Signature' => $signature->sign(self::SECRET, 'GET', '/x', self::NOW, ''),
            ],
            $headers
        );
    }
}
