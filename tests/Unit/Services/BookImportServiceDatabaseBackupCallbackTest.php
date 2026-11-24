<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Book;
use App\Services\BookImportService;
use App\Services\GenreMappingService;
use App\Services\SourceTrashService;
use App\Support\ConfirmedBookMetadata;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookImportServiceDatabaseBackupCallbackTest extends TestCase
{
    use RefreshDatabase;

    protected BookImportService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $genreMappingService = $this->app->make(GenreMappingService::class);
        $sourceTrashService = $this->app->make(SourceTrashService::class);
        $this->service = new BookImportService($genreMappingService, $sourceTrashService);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function persistConfirmedBookInvokesEnsureDatabaseBackupCallback(): void
    {
        $backupEnsured = false;
        $this->service->setEnsureDatabaseBackupCallback(function () use (&$backupEnsured) {
            $backupEnsured = true;
        });

        $metadata = [
            'title' => 'Test Backup Book',
            'custom_directory_path' => 'Fiction/Author/Test Backup Book',
            'author' => ['Test Author'],
            'genre' => ['Fiction'],
        ];

        $book = $this->service->persistConfirmedBook(
            ConfirmedBookMetadata::fromConfirmed($metadata),
            ['path' => '/tmp/downloads/test-backup-book', 'files' => []]
        );

        $this->assertTrue($backupEnsured, 'persistConfirmedBook must invoke the database backup callback before persisting.');
        $this->assertInstanceOf(Book::class, $book);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function persistConfirmedBookUpdateInvokesEnsureDatabaseBackupCallback(): void
    {
        $book = Book::create([
            'title' => 'Original Book',
            'directory_path' => 'Fiction/Author/Original Book',
            'language' => 'en',
        ]);

        $backupEnsured = false;
        $this->service->setEnsureDatabaseBackupCallback(function () use (&$backupEnsured) {
            $backupEnsured = true;
        });

        $metadata = [
            'title' => 'Updated Book',
            'genre' => ['Fiction'],
        ];

        $this->service->persistConfirmedBookUpdate(
            $book,
            ConfirmedBookMetadata::fromConfirmed($metadata),
            ['files' => []]
        );

        $this->assertTrue($backupEnsured, 'persistConfirmedBookUpdate must invoke the database backup callback before updating.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function backupCallbackExecutesOnlyOnceAcrossMultiplePersistCalls(): void
    {
        $callCount = 0;
        $this->service->setEnsureDatabaseBackupCallback(function () use (&$callCount) {
            $callCount++;
        });

        $metadata = [
            'title' => 'Book One',
            'custom_directory_path' => 'Fiction/Author/Book One',
            'author' => ['Test Author'],
            'genre' => ['Fiction'],
        ];

        $this->service->persistConfirmedBook(
            ConfirmedBookMetadata::fromConfirmed($metadata),
            ['path' => '/tmp/downloads/book-one', 'files' => []]
        );

        $metadata2 = [
            'title' => 'Book Two',
            'custom_directory_path' => 'Fiction/Author/Book Two',
            'author' => ['Test Author'],
            'genre' => ['Fiction'],
        ];

        $this->service->persistConfirmedBook(
            ConfirmedBookMetadata::fromConfirmed($metadata2),
            ['path' => '/tmp/downloads/book-two', 'files' => []]
        );

        $this->assertSame(1, $callCount, 'Database backup callback should only be invoked once for the first data modification.');
    }
}
