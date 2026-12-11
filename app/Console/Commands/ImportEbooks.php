<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\EbookImportService;
use Illuminate\Console\Command;

class ImportEbooks extends Command
{
    protected $signature = 'ebooks:import
                            {--source= : Directory holding ebooks (default: config import.ebooks_path)}
                            {--library= : Library root (default: the books disk root)}
                            {--loose : Also scan subfolders and match free-form names like "Author - [Series 01] - Title"}
                            {--copy : Copy ebooks into the library and leave the originals in place}
                            {--dry-run : Preview matches without moving files}';

    protected $description = 'File ebooks next to their matching audiobook folder (confident matches only)';

    public function handle(EbookImportService $ebooks): int
    {
        $source = (string) ($this->option('source') ?: config('import.ebooks_path'));
        $library = (string) ($this->option('library') ?: (config('filesystems.disks.books.root') ?? config('app.book_root')));

        if ($source === '' || !is_dir($source)) {
            $this->warn('No ebook directory configured (set IMPORT_EBOOKS_PATH or pass --source).');

            return Command::SUCCESS;
        }
        if ($library === '' || !is_dir($library)) {
            $this->error("Library directory does not exist: {$library}");

            return Command::FAILURE;
        }

        $report = $ebooks->importDirectory($source, $library, (bool) $this->option('dry-run'), null, (bool) $this->option('loose'), (bool) $this->option('copy'));
        foreach ($report as $row) {
            $line = strtoupper($row['status']) . ': ' . basename($row['file']) . ($row['target'] ? " -> {$row['target']}" : '') . " ({$row['detail']})";
            $row['status'] === 'error' ? $this->error($line) : ($this->output->isVerbose() || $row['status'] !== 'left' ? $this->line($line) : null);
        }
        $verb = $this->option('copy') ? 'copied' : 'moved';
        $done = count(array_filter($report, static fn (array $r): bool => $r['status'] === $verb));
        $this->info(($this->option('dry-run') ? "Preview complete; no files {$verb}. " : '') . ucfirst($verb) . " {$done} of " . count($report) . ' ebooks.');

        return Command::SUCCESS;
    }
}
