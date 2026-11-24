<?php

declare(strict_types=1);

namespace Tests\Unit\Commands;

use App\Console\Commands\ImportBooksFromDownloads;
use App\Contracts\ImportUIInterface;
use Illuminate\Support\Facades\File;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ImportBooksFromDownloadsDatabaseBackupTest extends TestCase
{
    private string $backupDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backupDir = sys_get_temp_dir() . '/backup_test_' . uniqid('', true);
        File::makeDirectory($this->backupDir, 0775, true);
        config(['app.database_backup_path' => $this->backupDir]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->backupDir);
        parent::tearDown();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function backgroundBackupStartsAndWaitsBeforeFirstDataChange(): void
    {
        $mockProcess = Mockery::mock(Process::class);
        $mockProcess->shouldReceive('start')->once();
        $mockProcess->shouldReceive('isRunning')->andReturn(true, false);
        $mockProcess->shouldReceive('wait')->once()->andReturn(0);
        $mockProcess->shouldReceive('isSuccessful')->once()->andReturn(true);

        $uiService = Mockery::mock(ImportUIInterface::class);
        $uiService->shouldReceive('logMessage')->atLeast()->once();

        $command = new class ($uiService, $mockProcess) extends ImportBooksFromDownloads {
            public function __construct($ui, private Process $process)
            {
                parent::__construct($ui);
            }

            public function option($key = null): ?bool
            {
                if ($key === 'no-backup') {
                    return false;
                }
                return null;
            }

            protected function createDatabaseBackupProcess(): Process
            {
                return $this->process;
            }
        };

        // 1. Start backup in background
        $command->startDatabaseBackupInBackground();

        // 2. Ensure complete waits for running process
        $command->ensureDatabaseBackupComplete();

        // 3. Subsequent calls should not wait again
        $command->ensureDatabaseBackupComplete();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function noBackupOptionSkipsDatabaseBackup(): void
    {
        $mockProcess = Mockery::mock(Process::class);
        $mockProcess->shouldNotReceive('start');

        $uiService = Mockery::mock(ImportUIInterface::class);

        $command = new class ($uiService, $mockProcess) extends ImportBooksFromDownloads {
            public function __construct($ui, private Process $process)
            {
                parent::__construct($ui);
            }

            public function option($key = null): ?bool
            {
                if ($key === 'no-backup') {
                    return true;
                }
                return null;
            }

            protected function createDatabaseBackupProcess(): Process
            {
                return $this->process;
            }
        };

        $command->startDatabaseBackupInBackground();
        $command->ensureDatabaseBackupComplete();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function recentBackupSkipsStartingProcess(): void
    {
        // Create a recent backup file
        $recentFile = $this->backupDir . '/backup_test_recent_' . date('Ymd_His') . '.sql.gz';
        File::put($recentFile, 'x');
        touch($recentFile, time() - 300); // 5 minutes ago

        $mockProcess = Mockery::mock(Process::class);
        $mockProcess->shouldNotReceive('start');

        $uiService = Mockery::mock(ImportUIInterface::class);
        $uiService->shouldReceive('logMessage')->atLeast()->once();

        $command = new class ($uiService, $mockProcess) extends ImportBooksFromDownloads {
            public function __construct($ui, private Process $process)
            {
                parent::__construct($ui);
            }

            public function option($key = null): ?bool
            {
                if ($key === 'no-backup') {
                    return false;
                }
                return null;
            }

            protected function createDatabaseBackupProcess(): Process
            {
                return $this->process;
            }
        };

        $command->startDatabaseBackupInBackground();
        $command->ensureDatabaseBackupComplete();
    }
}
