<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Contracts\DocumentStoreServiceInterface;
use App\Services\AudioFileAnalyzer;
use App\Services\BookAudioDurationRefresh;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class BookAudioDurationRefreshTest extends TestCase
{
    public function testChangedAudioFilesAreRecalculatedAndUnchangedFilesAreSkipped(): void
    {
        $root = sys_get_temp_dir() . '/audio-refresh-' . uniqid();
        mkdir($root);
        file_put_contents($root . '/one.mp3', 'audio');
        config(['app.book_root' => $root]);
        Cache::flush();
        $analyzer = Mockery::mock(AudioFileAnalyzer::class);
        $analyzer->shouldReceive('getAudioDuration')->twice()->andReturn(10.0, 12.0);
        $store = Mockery::mock(DocumentStoreServiceInterface::class);
        $store->shouldReceive('updateBook')->once()->with('1', ['duration' => 10, 'audio_file_count' => 1]);
        $store->shouldReceive('updateBook')->once()->with('1', ['duration' => 12, 'audio_file_count' => 1]);
        $service = new BookAudioDurationRefresh($analyzer, $store);
        try {
            self::assertSame('updated', $service->refresh('1', '.', 5, 1));
            self::assertSame('unchanged', $service->refresh('1', '.', 10, 1));
            file_put_contents($root . '/one.mp3', 'changed audio');
            self::assertSame('updated', $service->refresh('1', '.', 10, 1));
        } finally {
            unlink($root . '/one.mp3');
            rmdir($root);
        }
    }
    public function testUnreadableAudioDoesNotOverwriteStoredLengthOrCache(): void
    {
        $root = sys_get_temp_dir() . '/audio-refresh-' . uniqid();
        mkdir($root);
        file_put_contents($root . '/one.mp3', 'audio');
        config(['app.book_root' => $root]);
        $analyzer = Mockery::mock(AudioFileAnalyzer::class);
        $analyzer->shouldReceive('getAudioDuration')->twice()->andReturn(null, 15.0);
        $store = Mockery::mock(DocumentStoreServiceInterface::class);
        $store->shouldReceive('updateBook')->once()->with('2', ['duration' => 15, 'audio_file_count' => 1]);
        $service = new BookAudioDurationRefresh($analyzer, $store);
        try {
            try {
                $service->refresh('2', '.', 20, 1);
                self::fail('Expected an unreadable audio file to fail.');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('one.mp3', $e->getMessage());
            }
            self::assertSame('updated', $service->refresh('2', '.', 20, 1));
        } finally {
            unlink($root . '/one.mp3');
            rmdir($root);
        }
    }

    public function testDryRunDoesNotSaveOrRecordFingerprint(): void
    {
        $root = sys_get_temp_dir() . '/audio-refresh-' . uniqid();
        mkdir($root);
        file_put_contents($root . '/one.mp3', 'audio');
        config(['app.book_root' => $root]);
        $analyzer = Mockery::mock(AudioFileAnalyzer::class);
        $analyzer->shouldReceive('getAudioDuration')->twice()->andReturn(15.0);
        $store = Mockery::mock(DocumentStoreServiceInterface::class);
        $store->shouldReceive('updateBook')->once()->with('3', ['duration' => 15, 'audio_file_count' => 1]);
        $service = new BookAudioDurationRefresh($analyzer, $store);
        try {
            self::assertSame('updated', $service->refresh('3', '.', 20, 1, true));
            self::assertSame('updated', $service->refresh('3', '.', 20, 1));
        } finally {
            unlink($root . '/one.mp3');
            rmdir($root);
        }
    }
}
