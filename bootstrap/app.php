<?php

declare(strict_types=1);

// CRITICAL: Run database safety check BEFORE Laravel bootstrap
require_once __DIR__ . '/database-safety-check.php';

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Services\DatabaseBackupWriter;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function ($schedule): void {
        $databaseDriver = (string) config('database.connections.' . config('database.default') . '.driver');
        if (DatabaseBackupWriter::supportsDriver($databaseDriver)) {
            // Run database backup nightly at 2:00 AM
            $schedule->command('backup:database --verify')
                ->dailyAt('02:00')
                ->appendOutputTo(storage_path('logs/backup-cron.log'));

            // Run database backup weekly with extra verification on Sundays at 3:00 AM
            $schedule->command('backup:database --verify')
                ->weeklyOn(0, '03:00')
                ->appendOutputTo(storage_path('logs/backup-cron.log'));
        }

        // Cluster sync (CLUSTER_ENABLED): pull peers every minute; re-check relation sets hourly because pivot
        // attach/detach raises no model event.
        if (config('cluster.enabled')) {
            $schedule->command('cluster:pull')->everyMinute()->withoutOverlapping(10)->runInBackground()
                ->appendOutputTo(storage_path('logs/cluster-pull.log'));
            $schedule->command('cluster:push')->everyMinute()->withoutOverlapping(10)->runInBackground()
                ->appendOutputTo(storage_path('logs/cluster-push.log'));
            if (config('cluster.auto_fetch_archives')) {
                $schedule->command('cluster:archive fetch')->hourly()->withoutOverlapping(120)->runInBackground()
                    ->appendOutputTo(storage_path('logs/cluster-archive.log'));
            }
            $schedule->command('cluster:conflicts --prune=90')->daily();
            $schedule->command('cluster:pending --prune=30')->daily();
            $schedule->command('cluster:rescan')->hourly()->withoutOverlapping(60)->runInBackground()
                ->appendOutputTo(storage_path('logs/cluster-rescan.log'));
        }

        // Opt-in (AUDIT_ARCHIVE_SCHEDULED): move audits older than 30 days to archive files, Sundays 4:00 AM
        // (after the nightly 2:00 and weekly 3:00 database backups, which the command requires).
        if (config('audits.archive_scheduled')) {
            $schedule->command('audits:archive --force')
                ->weeklyOn(0, '04:00')
                ->appendOutputTo(storage_path('logs/audit-archive.log'));
        }

        // Compress log files older than 1 day, daily at 1:00 AM
        $schedule->command('logs:compress')
            ->dailyAt('01:00')
            ->appendOutputTo(storage_path('logs/log-compression.log'));

        // Rotate logs at midnight
        $schedule->command('log:rotate')
            ->dailyAt('00:00')
            ->timezone(config('app.timezone'))
            ->onOneServer()
            ->runInBackground()
            ->appendOutputTo(storage_path('logs/log-rotation.log'));

        // Clean up old log files (keep last 14 days)
        $schedule->command('log:clear --keep-last=14')
            ->daily()
            ->appendOutputTo(storage_path('logs/log-cleanup.log'));

        // NOTE: storage:fix-permissions is intentionally NOT scheduled here.
        // It must run as root (to chmod files owned by www-data), but
        // Laravel's scheduler always runs as whoever's crontab invokes
        // `php artisan schedule:run` (eric on this host). It is instead run
        // hourly directly from root's crontab. See app/Console/Commands/
        // FixStoragePermissions.php and root crontab entry.

        // Validate book directories daily at 3:00 AM
        $schedule->command('books:validate-directories')
            ->dailyAt('03:00')
            ->appendOutputTo(storage_path('logs/directory-validation.log'));

        // Scrape AudiobookBay categories for favorite authors daily at 4:00 AM
        $schedule->command('abb:scrape-categories')
            ->dailyAt('04:00')
            ->appendOutputTo(storage_path('logs/abb-scraping.log'));

        // Catch-all recompute of every user's discovery shelves, so newly-added books
        // surface even without a status-change trigger. Runs after the nightly embedding
        // backfill so recommendations reflect same-day catalog changes.
        $schedule->command('books:backfill-embeddings')
            ->dailyAt('04:30')
            ->appendOutputTo(storage_path('logs/embedding-backfill.log'));

        $schedule->command('books:refresh-recommendations')
            ->dailyAt('05:30')
            ->appendOutputTo(storage_path('logs/recommendations-refresh.log'));

        // Send daily email notifications for new books by favorite authors at 8:00 AM
        $schedule->command('favorites:send-notifications')
            ->dailyAt('08:00')
            ->appendOutputTo(storage_path('logs/favorite-notifications.log'));

        // Reconcile every repair type nightly; this detects new issues and closes ones fixed outside Library Repair.
        $schedule->command('library:repair-scan --no-attempt-fixes')
            ->dailyAt('05:00')
            ->appendOutputTo(storage_path('logs/library-repair.log'));

        // Process import queue daily at 2:30 AM (after backup, before other maintenance)
        $schedule->command('imports:process-queue --limit=50')
            ->dailyAt('02:30')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/import-queue.log'));

        // Cleanup old completed imports monthly (keep 30 days)
        $schedule->command('imports:process-queue --cleanup --cleanup-days=30')
            ->monthlyOn(1, '03:30')
            ->appendOutputTo(storage_path('logs/import-queue.log'));

        // Close orphaned listening sessions daily at 3:30 AM
        $schedule->command('sessions:close-orphaned')
            ->dailyAt('03:30')
            ->appendOutputTo(storage_path('logs/orphaned-sessions.log'));

        // Sync LibriVox catalog daily at 6:00 AM (delta after first full sync)
        $schedule->command('librivox:sync --language=English')
            ->dailyAt('06:00')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/librivox-sync.log'));

        // Delete staged import-draft uploads of cancelled/failed/expired drafts past retention
        $schedule->command('imports:purge-staging')
            ->hourly()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/imports-purge-staging.log'));

        // Expire stale pending-download records (from the ABB bridge extension) daily at 3:15 AM
        $schedule->command('pending-downloads:cleanup')
            ->dailyAt('03:15')
            ->appendOutputTo(storage_path('logs/pending-downloads-cleanup.log'));

        // Discover new releases by favorited authors/series for review daily at 5:45 AM
        $schedule->command('abb:discover-candidates')
            ->dailyAt('05:45')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/abb-discover-candidates.log'));
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(\App\Http\Middleware\ResolveLibraryProfileFromHost::class);
        $middleware->append(\App\Http\Middleware\DemoMode::class);
        $middleware->web(append: [\App\Http\Middleware\SetLocale::class]);
        $middleware->api(append: [\App\Http\Middleware\SetLocale::class]);

        // imports.v1 drafts carry checksummed inline text and user-confirmed metadata;
        // both must reach the server byte-for-byte, so never trim or null them.
        $importDraftRequest = static fn (\Illuminate\Http\Request $request): bool => $request->is(
            'api/v1/imports/drafts',
            'api/v1/imports/drafts/*'
        );
        $middleware->trimStrings(except: [$importDraftRequest]);
        $middleware->convertEmptyStringsToNull(except: [$importDraftRequest]);

        $middleware->validateCsrfTokens(except: [
            'admin/adminer*',
        ]);

        $middleware->alias([
            'admin' => \App\Http\Middleware\CheckAdminRole::class,
            'permission' => \App\Http\Middleware\CheckPermission::class,
            'standard' => \App\Http\Middleware\RequireLibraryRole::class,
            'library' => \App\Http\Middleware\RequireLibraryRole::class,
            'active' => \App\Http\Middleware\EnsureActiveUser::class,
            'api.auth' => \App\Http\Middleware\ApiAuth::class,
            'idempotency' => \App\Http\Middleware\CheckIdempotency::class,
            'imports.idempotency' => \App\Http\Middleware\RequireImportIdempotency::class,
            'device.identify' => \App\Http\Middleware\IdentifyDevice::class,
            'community' => \App\Http\Middleware\EnsureCommunityAvailable::class,
            'cluster.peer' => \App\Http\Middleware\VerifyClusterPeer::class,
            'cluster.archives' => \App\Http\Middleware\RequireArchivePeer::class,
        ]);
    })
    ->withProviders([
        \App\Providers\BookParserServiceProvider::class,
    ])
    ->withExceptions(function (Exceptions $exceptions): void {
        // audiobook-librarian-www unreachable/timed out while proxying a
        // skin/theme request — a clean 502, not the raw connection exception.
        $exceptions->render(function (\App\Exceptions\GalleryProxyUnavailableException $e, $request) {
            return response()->json([
                'error' => true,
                'message' => 'The gallery service is temporarily unavailable. Please try again shortly.',
                'code' => 502,
            ], 502);
        });

        // Ensure API routes return JSON errors
        $exceptions->render(function (\Throwable $e, $request) {
            if ($request->is('api/*') || $request->wantsJson()) {
                if ($e instanceof \Illuminate\Validation\ValidationException) {
                    return response()->json([
                        'error' => true,
                        'message' => $e->getMessage(),
                        'errors' => $e->errors(),
                    ], 422);
                }

                // Exceptions with getStatusCode() are deliberate HTTP-level responses
                // (abort($code, $message), explicit HttpException subclasses) — this
                // codebase's own abort() calls always pass a message safe to show a
                // client. Anything without it is an unexpected failure (DB error,
                // null pointer, filesystem/third-party error, etc.) whose message can
                // contain internal paths, queries, or service details, so return a
                // generic message with a correlation ID instead and keep the real
                // message only in the server log.
                if (method_exists($e, 'getStatusCode')) {
                    $statusCode = $e->getStatusCode();

                    return response()->json([
                        'error' => true,
                        'message' => $e->getMessage(),
                        'code' => $e->getCode() ?: $statusCode,
                    ], $statusCode);
                }

                $correlationId = (string) \Illuminate\Support\Str::uuid();
                \Illuminate\Support\Facades\Log::error($e->getMessage(), [
                    'correlation_id' => $correlationId,
                    'exception' => get_class($e),
                ]);

                return response()->json([
                    'error' => true,
                    'message' => 'An unexpected error occurred.',
                    'correlation_id' => $correlationId,
                    'code' => 500,
                ], 500);
            }
        });

        // Prevent infinite loops when logging fails due to permission issues
        $exceptions->report(function (\Throwable $e) {
            $message = $e->getMessage();
            $file = $e->getFile();

            // Handle Monolog StreamHandler exceptions
            if (
                $e instanceof \UnexpectedValueException &&
                (str_contains($message, 'could not be opened in append mode') ||
                    str_contains($message, 'Permission denied') ||
                    str_contains($message, 'No such file or directory')) &&
                str_contains($message, 'logs')
            ) {
                return false;
            }

            // Handle general file operation exceptions in logs directory
            if (
                (str_contains($message, 'fopen') ||
                    str_contains($message, 'Permission denied') ||
                    str_contains($message, 'No such file or directory')) &&
                (str_contains($message, 'logs') || str_contains($file, 'logs'))
            ) {
                return false;
            }

            // Handle ErrorException for file operations
            if (
                $e instanceof \ErrorException &&
                (str_contains($message, 'Permission denied') ||
                    str_contains($message, 'No such file or directory')) &&
                (str_contains($message, 'logs') || str_contains($file, 'logs'))
            ) {
                return false;
            }

            return null;
        });
    })
    ->create();
