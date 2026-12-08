<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\AbbImportJsonService;
use Illuminate\Console\Command;

class RegisterAbbImportJson extends Command
{
    protected $signature = 'abb:register-json
                            {--source= : Directory holding the JSON files (default: config import.abb_json_path)}
                            {--dry-run : Report what would be registered without writing}';

    protected $description = 'Register exported import-metadata JSON files as pending downloads';

    public function handle(AbbImportJsonService $service): int
    {
        $source = (string) ($this->option('source') ?: config('import.abb_json_path'));
        if ($source === '' || !is_dir($source)) {
            $this->warn('No JSON directory configured (set IMPORT_ABB_JSON_PATH or pass --source).');

            return Command::SUCCESS;
        }

        $result = $service->registerDirectory($source, (bool) $this->option('dry-run'));
        foreach ($result['errors'] as $file => $error) {
            $this->error("{$file}: {$error}");
        }
        $this->info(($this->option('dry-run') ? '[dry run] ' : '') . "Registered {$result['registered']}, skipped {$result['skipped']}, failed " . count($result['errors']) . '.');

        return Command::SUCCESS;
    }
}
