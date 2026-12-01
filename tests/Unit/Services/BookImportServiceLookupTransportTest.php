<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\BookImportService;
use Tests\TestCase;

class BookImportServiceLookupTransportTest extends TestCase
{
    public function testBinaryCoverDataSurvivesJsonRoundTrip(): void
    {
        $service = app(BookImportService::class);
        $binary = "\xFF\xD8\xFF\xE0" . random_bytes(64);
        $data = [
            'title' => 'Sharp Allies',
            'cover_data' => $binary,
            'cover_sources' => [['type' => 'embedded', 'data' => $binary, 'label' => 'Embedded']],
        ];

        $json = json_encode($service->encodeLookupResultForTransport($data));

        $this->assertIsString($json);
        $this->assertSame($data, $service->decodeLookupResultFromTransport(json_decode($json, true)));
    }
}
