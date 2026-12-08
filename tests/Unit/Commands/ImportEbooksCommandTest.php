<?php

declare(strict_types=1);

namespace Tests\Unit\Commands;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ImportEbooksCommandTest extends TestCase
{
    public function testDryRunReportsMatchWithoutMovingAndUnconfiguredIsANoOp(): void
    {
        $root = sys_get_temp_dir() . '/ebook_cmd_' . uniqid();
        File::makeDirectory($root . '/library/Fantasy/Jane Doe/Standalone Tale', 0775, true);
        File::makeDirectory($root . '/in', 0775, true);
        file_put_contents($root . '/in/Standalone_Tale_-_Jane_Doe.epub', 'x');
        config(['import.ebooks_path' => null, 'import.ebooks_filename_prefix' => '']);

        try {
            $this->artisan('ebooks:import', ['--library' => $root . '/library'])
                ->expectsOutputToContain('No ebook directory configured')
                ->assertExitCode(0);

            $this->artisan('ebooks:import', ['--source' => $root . '/in', '--library' => $root . '/library', '--dry-run' => true])
                ->expectsOutputToContain('PREVIEW: Standalone_Tale_-_Jane_Doe.epub')
                ->assertExitCode(0);
            $this->assertFileExists($root . '/in/Standalone_Tale_-_Jane_Doe.epub');
        } finally {
            File::deleteDirectory($root);
        }
    }
}
