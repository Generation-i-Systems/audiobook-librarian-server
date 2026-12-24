<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\ApiHealthController;
use App\Http\Controllers\Api\ApiRootController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AuthorController;
use App\Http\Controllers\Api\BadgeController;
use App\Http\Controllers\Api\BookApiController;
use App\Http\Controllers\Api\BookAuthorController;
use App\Http\Controllers\Api\BookContributionController;
use App\Http\Controllers\Api\BookCoverController;
use App\Http\Controllers\Api\BookDownloadController;
use App\Http\Controllers\Api\BookImportApiController;
use App\Http\Controllers\Api\ImportDraftController;
use App\Http\Controllers\Api\BookTagController;
use App\Http\Controllers\Api\BookSeriesGenreController;
use App\Http\Controllers\Api\DiscoveryController;
use App\Http\Controllers\Api\BookmarkApiController;
use App\Http\Controllers\Api\BookmarkSyncController;
use App\Http\Controllers\Api\BookMatchController;
use App\Http\Controllers\Api\BookRequestApiController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\DownloadCandidateController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\ExternalReadApiController;
use App\Http\Controllers\Api\FollowApiController;
use App\Http\Controllers\Api\MessageApiController;
use App\Http\Controllers\Api\AdminGroupController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AdminUserTagFilterController;
use App\Http\Controllers\Api\AccountTagFilterController;
use App\Http\Controllers\Api\UserTagFilterController;
use App\Http\Controllers\Api\EmailOtpController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PendingDownloadController;
use App\Http\Controllers\Api\PositionSyncController;
use App\Http\Controllers\Api\ProgressController;
use App\Http\Controllers\Api\ReadingProgressApiController;
use App\Http\Controllers\Api\ReadingStatsApiController;
use App\Http\Controllers\Api\RecommendationController;
use App\Http\Controllers\Api\CommunityController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\SeriesController;
use App\Http\Controllers\Api\SkinController;
use App\Http\Controllers\Api\ListeningGoalController;
use App\Http\Controllers\Api\BlockedEntityController;
use App\Http\Controllers\Api\PlaylistController;
use App\Http\Controllers\Api\UserListController;
use App\Http\Controllers\Api\UserListSharingController;
use App\Http\Controllers\Api\StatisticsController;
use App\Http\Controllers\Api\ThemeController;
use App\Http\Controllers\Api\TranscriptionController;
use App\Http\Controllers\Api\UserApiController;
use App\Http\Controllers\Api\UserStatusController;
use App\Http\Controllers\Api\LocalTransferController;
use App\Http\Controllers\Api\FeedbackController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // API Root
    Route::get('/', [ApiRootController::class, 'index'])->name('api.v1.root');

    // Health check endpoints (no authentication required - for uptime monitors)
    Route::get('/health/ping', [ApiHealthController::class, 'ping']);
    Route::get('/health', [ApiHealthController::class, 'health']);
    Route::get('/health/validate', [ApiHealthController::class, 'validateSpec']);
    Route::get('/health/capabilities', [ApiHealthController::class, 'capabilities']);

    Route::get('/openapi.json', function () {
        $path = base_path('docs/openapi.json');
        if (! file_exists($path)) {
            return response()->json(['error' => 'OpenAPI spec not found'], 404);
        }
        return response()->file($path, ['Content-Type' => 'application/json']);
    })->name('api.v1.openapi');

    // Server-to-server cluster sync (HMAC-signed by a registered peer, see docs/CLUSTER_SYNC.md)
    Route::prefix('cluster')->middleware('cluster.peer')->group(function () {
        Route::get('/identity', [\App\Http\Controllers\Api\ClusterController::class, 'identity'])->name('api.v1.cluster.identity');
        Route::get('/changes', [\App\Http\Controllers\Api\ClusterController::class, 'changes'])->name('api.v1.cluster.changes');
        Route::get('/identities', [\App\Http\Controllers\Api\ClusterController::class, 'identities'])->name('api.v1.cluster.identities');
        Route::post('/apply', [\App\Http\Controllers\Api\ClusterController::class, 'apply'])->name('api.v1.cluster.apply');
        Route::get('/users', [\App\Http\Controllers\Api\ClusterController::class, 'users'])->name('api.v1.cluster.users');

        Route::middleware('cluster.archives')->prefix('books/{syncUuid}')->group(function () {
            Route::get('/manifest', [\App\Http\Controllers\Api\ClusterArchiveController::class, 'manifest'])->name('api.v1.cluster.archive.manifest');
            Route::get('/file', [\App\Http\Controllers\Api\ClusterArchiveController::class, 'file'])->name('api.v1.cluster.archive.file');
            Route::post('/fetch', [\App\Http\Controllers\Api\ClusterArchiveController::class, 'requestFetch'])->name('api.v1.cluster.archive.fetch');
        });
    });

    Route::get('/books/{book}/cover', [BookCoverController::class, 'cover']);

    // Public Skin Routes (no authentication required)
    Route::get('/skins', [SkinController::class, 'index'])->name('api.v1.skins.index');
    Route::get('/skins/{id}', [SkinController::class, 'show'])->whereNumber('id')->name('api.v1.skins.show');
    Route::get('/skins/{id}/download', [SkinController::class, 'download'])
        ->whereNumber('id')
        ->name('api.v1.skins.download');
    Route::get('/skins/{id}/customizations', [SkinController::class, 'getCustomizations'])
        ->whereNumber('id')
        ->name('api.v1.skins.customizations');

    // Public Theme Routes (no authentication required)
    Route::get('/themes', [ThemeController::class, 'index'])->name('api.v1.themes.index');
    Route::get('/themes/{id}', [ThemeController::class, 'show'])->whereNumber('id')->name('api.v1.themes.show');
    Route::get('/themes/{id}/download', [ThemeController::class, 'download'])
        ->whereNumber('id')
        ->name('api.v1.themes.download');

    Route::middleware(['api.auth', 'standard'])->group(function () {
        Route::get('/local-transfer', [LocalTransferController::class, 'show'])->name('api.local-transfer');
        Route::get('/user', [UserApiController::class, 'show']);
        Route::put('/user', [UserApiController::class, 'update']);

        Route::get('/me', [UserApiController::class, 'me']);

        // Status and Queue Routes (New unified system)
        Route::prefix('status')->group(function () {
            Route::get('/list/{statusType}', [UserStatusController::class, 'list']);
            Route::get('/history', [UserStatusController::class, 'history']);
            Route::get('/goals', [UserStatusController::class, 'goals']);
            Route::post('/{book}/set', [UserStatusController::class, 'set']);
            Route::post('/{book}/read', [UserStatusController::class, 'markRead']);
            Route::post('/non-library/set', [UserStatusController::class, 'setNonLibrary']);
            Route::post('/queue/reorder', [UserStatusController::class, 'reorder']);
        });

        // Playlist Routes
        Route::prefix('playlists')->group(function () {
            Route::get('/', [PlaylistController::class, 'index']);
            Route::post('/', [PlaylistController::class, 'store']);
            Route::get('/{playlist}', [PlaylistController::class, 'show']);
            Route::put('/{playlist}', [PlaylistController::class, 'update']);
            Route::delete('/{playlist}', [PlaylistController::class, 'destroy']);
            Route::post('/{playlist}/books', [PlaylistController::class, 'addBook']);
            Route::delete('/{playlist}/books/{bookId}', [PlaylistController::class, 'removeBook']);
            Route::post('/{playlist}/reorder', [PlaylistController::class, 'reorder']);
        });

        // User-created book lists (e.g. the client's default "Read Queue")
        Route::prefix('lists')->group(function () {
            Route::get('/', [UserListController::class, 'index']);
            Route::post('/', [UserListController::class, 'store']);
            Route::patch('/{list}', [UserListController::class, 'update']);
            Route::delete('/{list}', [UserListController::class, 'destroy']);
            Route::get('/{list}/items', [UserListController::class, 'items']);
            Route::post('/{list}/items', [UserListController::class, 'addItem']);
            Route::patch('/{list}/items/{bookId}', [UserListController::class, 'updateItem']);
            Route::delete('/{list}/items/{bookId}', [UserListController::class, 'removeItem']);
            Route::post('/{list}/reorder', [UserListController::class, 'reorder']);
        });

        // Blocked books/authors/series/tags (hidden from browse/search/discovery/library)
        Route::prefix('blocks')->group(function () {
            Route::get('/', [BlockedEntityController::class, 'index']);
            Route::post('/', [BlockedEntityController::class, 'store']);
            Route::delete('/{block}', [BlockedEntityController::class, 'destroy']);
        });

        // Listening Goals Routes
        Route::prefix('goals/listening')->group(function () {
            Route::get('/', [ListeningGoalController::class, 'index']);
            Route::get('/history', [ListeningGoalController::class, 'history']);
            Route::post('/', [ListeningGoalController::class, 'store']);
            Route::put('/{goal}', [ListeningGoalController::class, 'update']);
            Route::delete('/{goal}', [ListeningGoalController::class, 'destroy']);
            Route::get('/{goal}/breakdown', [ListeningGoalController::class, 'breakdown']);
        });

        // Sync Routes
        Route::prefix('sync')->middleware('idempotency')->group(function () {
            Route::post('/progress', [\App\Http\Controllers\Api\SyncController::class, 'progress']);
        });

        // Device Management Routes
        Route::middleware('device.identify')->group(function () {
            Route::get('/devices', [DeviceController::class, 'index']);
            Route::put('/devices/{deviceId}', [DeviceController::class, 'update']);
            Route::delete('/devices/{deviceId}', [DeviceController::class, 'destroy']);
            Route::put('/devices/{deviceId}/sync-enabled', [DeviceController::class, 'updateSyncEnabled']);
            Route::put('/devices/{deviceId}/push-token', [DeviceController::class, 'updatePushToken']);

            // Position Sync Routes
            Route::prefix('sync')->group(function () {
                Route::get('/positions', [PositionSyncController::class, 'index']);
                Route::get('/positions/{bookId}', [PositionSyncController::class, 'show']);
                Route::post('/positions', [PositionSyncController::class, 'store'])->middleware('idempotency');

                // Bookmark Sync Routes
                Route::get('/bookmarks', [BookmarkSyncController::class, 'index']);
                Route::get('/bookmarks/{bookId}', [BookmarkSyncController::class, 'show']);
                Route::post('/bookmarks', [BookmarkSyncController::class, 'store'])->middleware('idempotency');
                Route::delete('/bookmarks/{stringId}', [BookmarkSyncController::class, 'destroy']);

                // Event Sync Routes
                Route::post('/events', [EventController::class, 'sync'])->middleware('idempotency');
                Route::get('/events/book/{bookId}', [EventController::class, 'getBookEvents']);
                Route::get('/events/stats', [EventController::class, 'getStats']);
            });
        });

        // Book Match Routes
        Route::prefix('books/match')->group(function () {
            Route::post('/search', [BookMatchController::class, 'search']);
            Route::get('/{bookId}/details', [BookMatchController::class, 'details']);
            Route::post('/reassign-events', [BookMatchController::class, 'reassignEvents']);
        });

        // Book Routes
        Route::get('/books', [BookApiController::class, 'index']);
        Route::post('/books/batch', [BookApiController::class, 'batch']);
        Route::get('/books/browse', [BookApiController::class, 'browse']);
        Route::get('/books/search', [BookApiController::class, 'search']);
        Route::post('/books/queue/download', [BookDownloadController::class, 'queueDownload']);
        Route::get('/books/queue/download/{zipId}', [BookDownloadController::class, 'downloadQueuedZip']);
        Route::post('/books/queue/download/{zipId}/mark-downloaded', [
            BookDownloadController::class,
            'markZipDownloaded',
        ]);
        Route::get('/books/{book}', [BookApiController::class, 'show']);
        Route::get('/books/{book}/tags', [BookTagController::class, 'show']);
        Route::put('/books/{book}/tags', [BookTagController::class, 'update']);
        Route::get('/tags/popular', [BookTagController::class, 'popular']);
        Route::get('/tags/all', [BookTagController::class, 'all']);
        Route::get('/books/{book}/download', [BookDownloadController::class, 'download']);
        Route::get('/books/{book}/download/{file}/chunks', [BookDownloadController::class, 'downloadFileChunks'])
            ->where('file', '.*')
            ->name('api.books.downloadFileChunks');
        Route::get('/books/{book}/download/{file}', [BookDownloadController::class, 'downloadFile'])
            ->where('file', '.*')
            ->name('api.books.downloadFile');

        // Speech-to-text for text sync (optional Whisper sidecar); one shared per-user limit.
        Route::middleware('throttle:transcriptions')->group(function () {
            Route::post('/books/{book}/files/{file}/transcriptions', [
                TranscriptionController::class,
                'transcribeBookFile',
            ])
                ->where('file', '.*')
                ->name('api.books.files.transcriptions');
            Route::post('/transcriptions', [TranscriptionController::class, 'transcribeUpload'])
                ->name('api.transcriptions.upload');
        });
        Route::get('/books/{book}/download-url', [BookDownloadController::class, 'downloadUrl']);
        Route::get('/download/remote', [BookDownloadController::class, 'remoteDownload'])->name('api.download.remote');

        // Series Books Route
        Route::get('/series/{seriesId}/books', [BookSeriesGenreController::class, 'booksBySeries']);

        // Series Routes - with author filtering and pagination
        Route::get('/series', [BookSeriesGenreController::class, 'series']);
        // Series Autocomplete
        Route::get('/series/autocomplete', [BookSeriesGenreController::class, 'autocompleteSeries']);

        // Series search and management (moved up to avoid conflict with {seriesId})
        Route::get('/series/search', [BookImportApiController::class, 'searchSeries']);
        Route::post('/series', [BookImportApiController::class, 'createSeries']);

        Route::get('/series/{seriesId}', [BookSeriesGenreController::class, 'seriesDetails']);
        // Toggle Series Favorite
        Route::post('/series/{series}/favorite', [SeriesController::class, 'toggleFavorite']);

        // Authors Route - with genre filtering and pagination
        Route::get('/authors', [BookAuthorController::class, 'authors']);
        // Author Autocomplete
        Route::get('/authors/autocomplete', [BookAuthorController::class, 'autocompleteAuthors']);

        // Author search and management (moved up to avoid conflict with {authorId})
        Route::get('/authors/search', [BookImportApiController::class, 'searchAuthors']);
        Route::post('/authors', [BookImportApiController::class, 'createAuthor']);

        Route::get('/authors/{authorId}', [BookAuthorController::class, 'authorDetails']);
        // Toggle Author Favorite
        Route::post('/authors/{author}/favorite', [AuthorController::class, 'toggleFavorite']);
        // Narrator Autocomplete
        Route::get('/narrators/autocomplete', [BookSeriesGenreController::class, 'autocompleteNarrators']);

        // Author Books Route
        Route::get('/authors/{authorId}/books', [BookAuthorController::class, 'booksByAuthor']);
        // Author Books by Genre Route
        Route::get('/authors/{authorId}/genres/{genreId}/books', [
            BookAuthorController::class,
            'booksByAuthorAndGenre',
        ]);

        // Author Series Route
        Route::get('/authors/{authorId}/series', [BookAuthorController::class, 'seriesByAuthor']);

        // Genre Routes
        Route::get('/genres', [BookSeriesGenreController::class, 'listGenres']);
        Route::get('/genres/{genre}/authors', [BookSeriesGenreController::class, 'authorsByGenre']);
        Route::get('/genres/{genreId}/authors', [BookSeriesGenreController::class, 'authorsByGenreSimple']);
        Route::get('/genres/{genre}/books', [BookSeriesGenreController::class, 'booksByGenre']);
        Route::get('/genres/{genre}/series', [BookSeriesGenreController::class, 'seriesByGenre']);

        // Discovery (recommendation shelves) Routes
        Route::get('/discovery/shelves', [DiscoveryController::class, 'shelves']);
        Route::post('/discovery/refresh', [DiscoveryController::class, 'refresh'])->middleware('throttle:6,1');
        Route::delete('/discovery/shelves/{shelfKey}', [DiscoveryController::class, 'dismissShelf']);
        Route::get('/discovery/shelves/{shelfKey}/books', [DiscoveryController::class, 'shelfBooks']);
        Route::get('/discovery/surprise', [DiscoveryController::class, 'surprise']);

        // Self-service content filter (require/ban a tag)
        Route::get('/users/me/tag-filters', [UserTagFilterController::class, 'index']);
        Route::post('/users/me/tag-filters', [UserTagFilterController::class, 'store']);
        Route::delete('/users/me/tag-filters/{id}', [UserTagFilterController::class, 'destroy']);

        // Account-wide (system) tag filters — usable by a non-admin account parent or a
        // designated filter manager for that account (an admin may also use these).
        Route::get('/users/{id}/tag-filters/system', [AccountTagFilterController::class, 'index']);
        Route::post('/users/{id}/tag-filters/system', [AccountTagFilterController::class, 'store']);
        Route::delete('/users/{id}/tag-filters/system/{filterId}', [AccountTagFilterController::class, 'destroy']);

        // Book Request Route
        Route::post('/book-requests', [BookRequestApiController::class, 'store']);

        // Follow and Unfollow routes
        Route::post('/follow/{followableType}/{followableId}', [FollowApiController::class, 'follow']);
        Route::delete('/unfollow/{followableType}/{followableId}', [FollowApiController::class, 'unfollow']);

        // Reading Progress Routes
        Route::post('/reading-progress/reset', [ReadingProgressApiController::class, 'reset']);
        Route::post('/reading-progress/{book}', [ReadingProgressApiController::class, 'update']);
        Route::get('/reading-progress/{book}', [ReadingProgressApiController::class, 'get']);

        // OpenAPI spec bookmark routes
        Route::get('/bookmarks/{book}', [BookmarkApiController::class, 'getBookmarksOpenApi']);
        Route::post('/bookmarks/{book}', [BookmarkApiController::class, 'createBookmarkOpenApi']);
        // Client compatibility bookmark route (delete by ID)
        Route::delete('/bookmarks/{bookmark}', [BookmarkApiController::class, 'deleteBookmarkById']);

        // Legacy bookmark routes
        Route::get('/books/{book}/bookmarks', [BookmarkApiController::class, 'getBookmarks']);
        Route::post('/books/{book}/bookmarks', [BookmarkApiController::class, 'createBookmark']);
        Route::get('/books/{book}/bookmarks/{bookmark}', [BookmarkApiController::class, 'getBookmark']);
        Route::put('/books/{book}/bookmarks/{bookmark}', [BookmarkApiController::class, 'updateBookmark']);
        Route::patch('/books/{book}/bookmarks/{bookmark}', [BookmarkApiController::class, 'updateBookmark']);
        Route::delete('/books/{book}/bookmarks/{bookmark}', [BookmarkApiController::class, 'deleteBookmark']);

        // External/Previously Read Routes
        Route::get('/books/{book}/external-reads', [ExternalReadApiController::class, 'getExternalReads']);
        Route::post('/external-reads', [ExternalReadApiController::class, 'createExternalReadNonLibrary']);
        Route::post('/books/{book}/external-reads', [ExternalReadApiController::class, 'createExternalRead']);
        Route::get('/books/{book}/external-reads/{externalRead}', [
            ExternalReadApiController::class,
            'getExternalRead',
        ]);
        Route::put('/books/{book}/external-reads/{externalRead}', [
            ExternalReadApiController::class,
            'updateExternalRead',
        ]);
        Route::patch('/books/{book}/external-reads/{externalRead}', [
            ExternalReadApiController::class,
            'updateExternalRead',
        ]);
        Route::delete('/books/{book}/external-reads/{externalRead}', [
            ExternalReadApiController::class,
            'deleteExternalRead',
        ]);

        // Reading Stats Routes
        Route::post('/books/{book}/reading-stats/sessions', [ReadingStatsApiController::class, 'recordSession']);
        Route::get('/reading-stats/daily', [ReadingStatsApiController::class, 'getDaily']);
        Route::get('/books/{book}/reading-stats', [ReadingStatsApiController::class, 'getBookStats']);
        Route::get('/reading-stats/user', [ReadingStatsApiController::class, 'getUserStats']);
        Route::get('/reading-stats/streaks', [ReadingStatsApiController::class, 'getStreaks']);

        // OpenAPI spec progress routes - specific routes must come before dynamic ones
        Route::get('/progress/device', [ProgressController::class, 'getDeviceProgress']);
        Route::get('/progress/device/{deviceId}', [
            ProgressController::class,
            'getDeviceProgressByPath',
        ]); // Client compatibility
        Route::get('/progress', [ProgressController::class, 'getAllProgress']);
        Route::post('/progress/{book}/mark-completed', [
            ProgressController::class,
            'markCompletedByPath',
        ]); // Client compatibility
        Route::get('/progress/{book}', [ProgressController::class, 'getBookProgress']);
        Route::put('/progress/{book}', [ProgressController::class, 'updateBookProgress'])->middleware('idempotency');

        // Book Progress Routes (cross-device listening continuity) - legacy routes
        Route::get('/books/{book}/progress', [ProgressController::class, 'getProgress']);
        Route::put('/books/{book}/progress', [ProgressController::class, 'updateProgress']);
        Route::post('/books/{book}/progress/complete', [ProgressController::class, 'markCompleted']);
        Route::delete('/books/{book}/progress', [ProgressController::class, 'resetProgress']);

        // OpenAPI spec statistics routes
        Route::get('/statistics/overview', [StatisticsController::class, 'getOverview']);
        Route::get('/statistics/year-in-review', [StatisticsController::class, 'getYearInReview']);
        Route::get('/statistics/year-in-review/recommendations', [StatisticsController::class, 'getYearInReviewRecommendations']);
        Route::get('/statistics/daily', [StatisticsController::class, 'getDailyStatsOpenApi']);
        Route::get('/statistics/timeline', [StatisticsController::class, 'getTimelineStats']);
        Route::get('/statistics/timeline/day', [StatisticsController::class, 'getDayTimeline']);
        Route::get('/statistics/reading-history', [StatisticsController::class, 'getReadingHistoryStats']);
        Route::get('/statistics/diagnostics', [StatisticsController::class, 'getDiagnostics']);
        Route::post('/statistics/report', [StatisticsController::class, 'reportSession']);

        // Legacy statistics routes
        Route::post('/statistics/sessions', [StatisticsController::class, 'recordSession']);
        Route::get('/statistics/legacy-daily', [StatisticsController::class, 'getDailyStats']);
        Route::get('/statistics/weekly', [StatisticsController::class, 'getWeeklyStats']);
        Route::get('/statistics/trends', [StatisticsController::class, 'getListeningTrends']);
        Route::get('/statistics/top-books', [StatisticsController::class, 'getTopBooks']);
        Route::get('/statistics/dashboard', [StatisticsController::class, 'getDashboardStats']);
        Route::get('/books/{book}/statistics', [StatisticsController::class, 'getBookStats']);

        // Community: recommendations between users of this server, the people/groups they can
        // reach, and sync-delivered notifications. Refused on demo installs (EnsureCommunityAvailable).
        Route::middleware('community')->group(function () {
            Route::prefix('recommendations')->group(function () {
                Route::get('/inbox', [RecommendationController::class, 'inbox']);
                Route::get('/sent', [RecommendationController::class, 'sent']);
                Route::post('/{book}', [RecommendationController::class, 'send'])->whereNumber('book');
                Route::patch('/{recommendation}', [RecommendationController::class, 'update'])
                    ->whereNumber('recommendation');
                Route::post('/{recommendation}/acknowledge', [RecommendationController::class, 'acknowledge']);
            });

            Route::post('/books/{book}/recommend', [RecommendationController::class, 'send']);

            Route::prefix('community')->group(function () {
                Route::get('/people', [CommunityController::class, 'people']);
                Route::get('/settings', [CommunityController::class, 'settings']);
                Route::put('/settings', [CommunityController::class, 'updateSettings']);
                Route::put('/members/{member}/family-only', [CommunityController::class, 'setFamilyOnly'])
                    ->whereNumber('member');
            });

            // Sharing book lists with other users (pending share, short code / QR, accept or decline)
            Route::prefix('lists')->group(function () {
                Route::middleware('throttle:30,1')->group(function () {
                    Route::get('/join/{code}', [UserListSharingController::class, 'preview']);
                    Route::post('/join/{code}', [UserListSharingController::class, 'redeem']);
                });
                Route::post('/{list}/shares', [UserListSharingController::class, 'share']);
                Route::get('/{list}/members', [UserListSharingController::class, 'members']);
                Route::patch('/{list}/members/{userId}', [UserListSharingController::class, 'updateMember'])
                    ->whereNumber('userId');
                Route::delete('/{list}/members/{userId}', [UserListSharingController::class, 'removeMember'])
                    ->whereNumber('userId');
                Route::post('/{list}/accept', [UserListSharingController::class, 'accept']);
                Route::post('/{list}/decline', [UserListSharingController::class, 'decline']);
                Route::get('/{list}/invites', [UserListSharingController::class, 'invites']);
                Route::post('/{list}/invites', [UserListSharingController::class, 'createInvite']);
                Route::delete('/{list}/invites/{code}', [UserListSharingController::class, 'revokeInvite']);
            });

            Route::prefix('notifications')->group(function () {
                Route::get('/', [NotificationController::class, 'index']);
                Route::post('/read', [NotificationController::class, 'markRead']);
                Route::get('/preferences', [NotificationController::class, 'preferences']);
                Route::put('/preferences', [NotificationController::class, 'updatePreferences']);
            });
        });

        // Badge routes
        Route::prefix('badges')->group(function () {
            // Core badge endpoints
            Route::get('/', [BadgeController::class, 'index']);
            Route::get('/user', [BadgeController::class, 'userBadges']);
            Route::get('/stats', [BadgeController::class, 'userStats']);
            Route::get('/categories', [BadgeController::class, 'byCategory']);
            Route::get('/progress', [BadgeController::class, 'progress']);
            Route::get('/unnotified', [BadgeController::class, 'unnotified']);
            Route::post('/mark-notified', [BadgeController::class, 'markNotified']);
            Route::get('/leaderboard', [BadgeController::class, 'leaderboard']);
        });

        // Analytics Routes
        Route::post('/analytics/event', [AnalyticsController::class, 'recordEvent']);

        // Skin Routes (authenticated)
        Route::post('/skins/upload', [SkinController::class, 'store']);
        Route::post('/skins/{id}/customizations', [SkinController::class, 'uploadCustomization']);
        Route::post('/skins/{id}/rate', [SkinController::class, 'rate']);
        Route::get('/skins/my-skins', [SkinController::class, 'mySkins']);
        Route::post('/skins/{id}/fork', [SkinController::class, 'fork']);
        Route::patch('/skins/{id}', [SkinController::class, 'update']);
        Route::delete('/skins/{id}', [SkinController::class, 'destroy']);

        // Theme Routes (authenticated)
        Route::post('/themes/upload', [ThemeController::class, 'store']);
        Route::post('/themes/{id}/rate', [ThemeController::class, 'rate']);
        Route::get('/themes/my-themes', [ThemeController::class, 'myThemes']);
        Route::post('/themes/{id}/fork', [ThemeController::class, 'fork']);
        Route::patch('/themes/{id}', [ThemeController::class, 'update']);
        Route::delete('/themes/{id}', [ThemeController::class, 'destroy']);

        // Message Routes
        Route::get('/messages', [MessageApiController::class, 'index']);
        Route::get('/messages/history', [MessageApiController::class, 'history']);
        Route::post('/messages', [MessageApiController::class, 'store']);
        Route::post('/messages/{id}/acknowledge', [MessageApiController::class, 'acknowledge']);

        // Import Support Routes (for NativePHP desktop app)
        Route::prefix('imports')->group(function () {
            Route::post('/check-duplicate', [BookImportApiController::class, 'checkDuplicate']);
            Route::get('/queue/stats', [BookImportApiController::class, 'getQueueStats']);
            Route::get('/queue/pending', [BookImportApiController::class, 'getPendingImports']);
            Route::get('/genres', [BookImportApiController::class, 'getGenres']);

            // imports.v1 draft workflow (Kotlin desktop/terminal importer)
            Route::get('/capabilities', [ImportDraftController::class, 'capabilities']);
            Route::get('/drafts', [ImportDraftController::class, 'index']);
            Route::post('/drafts', [ImportDraftController::class, 'store'])
                ->middleware(['imports.idempotency', 'throttle:30,1']);
            Route::get('/drafts/{draftId}', [ImportDraftController::class, 'show'])
                ->where('draftId', 'imp_[A-Za-z0-9]+');
            Route::post('/drafts/{draftId}/cancel', [ImportDraftController::class, 'cancel'])
                ->where('draftId', 'imp_[A-Za-z0-9]+')
                ->middleware('imports.idempotency');
            Route::get('/drafts/{draftId}/events', [ImportDraftController::class, 'events'])
                ->where('draftId', 'imp_[A-Za-z0-9]+');
            Route::patch('/drafts/{draftId}', [ImportDraftController::class, 'update'])
                ->where('draftId', 'imp_[A-Za-z0-9]+')
                ->middleware('imports.idempotency');
            Route::post('/drafts/{draftId}/recheck', [ImportDraftController::class, 'recheck'])
                ->where('draftId', 'imp_[A-Za-z0-9]+')
                ->middleware(['imports.idempotency', 'throttle:10,1']);
            // Stateless: decides what counts as a book from a names-and-sizes listing (no persistence).
            Route::post('/discoveries', [\App\Http\Controllers\Api\ImportDiscoveryController::class, 'store'])
                ->middleware('throttle:60,1');
            Route::get('/drafts/{draftId}/duplicates/{bookId}/files', [ImportDraftController::class, 'duplicateFiles'])
                ->where(['draftId' => 'imp_[A-Za-z0-9]+', 'bookId' => '[0-9]+']);
            Route::post('/drafts/{draftId}/enrichment', [ImportDraftController::class, 'enrichment'])
                ->where('draftId', 'imp_[A-Za-z0-9]+')
                ->middleware('throttle:10,1');
            Route::post('/drafts/{draftId}/approve', [ImportDraftController::class, 'approve'])
                ->where('draftId', 'imp_[A-Za-z0-9]+')
                ->middleware('imports.idempotency');
            Route::post('/drafts/{draftId}/uploads', [ImportDraftController::class, 'createUploads'])
                ->where('draftId', 'imp_[A-Za-z0-9]+')
                ->middleware(['imports.idempotency', 'throttle:import-upload-sessions']);
            Route::match(['HEAD'], '/drafts/{draftId}/uploads/{fileId}', [ImportDraftController::class, 'uploadOffset'])
                ->where(['draftId' => 'imp_[A-Za-z0-9]+', 'fileId' => '.+'])
                ->middleware('throttle:import-upload-chunks');
            Route::patch('/drafts/{draftId}/uploads/{fileId}', [ImportDraftController::class, 'appendUpload'])
                ->where(['draftId' => 'imp_[A-Za-z0-9]+', 'fileId' => '.+'])
                ->middleware('throttle:import-upload-chunks');
            Route::post('/drafts/{draftId}/evidence/{requestId}', [ImportDraftController::class, 'answerEvidence'])
                ->where(['draftId' => 'imp_[A-Za-z0-9]+', 'requestId' => 'ev_[A-Za-z0-9]+'])
                ->middleware(['imports.idempotency', 'throttle:import-upload-sessions']);
            Route::post('/drafts/{draftId}/verify', [ImportDraftController::class, 'verify'])
                ->where('draftId', 'imp_[A-Za-z0-9]+')
                ->middleware(['imports.idempotency', 'throttle:import-upload-sessions']);

            Route::get('/{importId}/status', [BookImportApiController::class, 'getImportStatus']);
        });

        // Pending Download Routes (for the ABB bridge browser extension)
        Route::prefix('pending-downloads')->group(function () {
            Route::post('/', [PendingDownloadController::class, 'store']);
            Route::get('/', [PendingDownloadController::class, 'index']);
            Route::get('/{pendingDownload}', [PendingDownloadController::class, 'show']);
            Route::post('/{pendingDownload}/consume', [PendingDownloadController::class, 'consume']);
        });

        // Download Candidate Routes (discovery/approval queue for the ABB bridge extension)
        Route::prefix('download-candidates')->group(function () {
            Route::get('/', [DownloadCandidateController::class, 'index']);
            Route::post('/{downloadCandidate}/approve', [DownloadCandidateController::class, 'approve']);
            Route::post('/{downloadCandidate}/reject', [DownloadCandidateController::class, 'reject']);
            Route::post('/{downloadCandidate}/mark-sent', [DownloadCandidateController::class, 'markSent']);
        });

        // Book Contribution Routes
        Route::post('/books/{book}/contributions', [BookContributionController::class, 'store']);
        Route::get('/contributions', [BookContributionController::class, 'mine']);
        Route::delete('/contributions/{contribution}', [BookContributionController::class, 'destroy']);

        // Admin: Contribution review routes
        Route::middleware('admin')->prefix('admin/contributions')->group(function () {
            Route::get('/', [BookContributionController::class, 'pending']);
            Route::post('/{contribution}/approve', [BookContributionController::class, 'approve']);
            Route::post('/{contribution}/reject', [BookContributionController::class, 'reject']);
        });

        // Admin: Group management routes
        Route::middleware('admin')->prefix('admin/groups')->group(function () {
            Route::get('/', [AdminGroupController::class, 'index']);
            Route::get('/{group}', [AdminGroupController::class, 'show']);
            Route::post('/', [AdminGroupController::class, 'store']);
            Route::post('/{group}/members', [AdminGroupController::class, 'addMember']);
            Route::delete('/{group}/members/{user}', [AdminGroupController::class, 'removeMember']);
        });

        // Admin: User management routes
        Route::middleware('admin')->prefix('admin/users')->group(function () {
            Route::get('/', [AdminUserController::class, 'index']);
            Route::post('/', [AdminUserController::class, 'store']);
            Route::post('/{id}/send-otp', [AdminUserController::class, 'sendOtp']);
            Route::post('/{id}/send-welcome', [AdminUserController::class, 'sendWelcome']);
            Route::post('/{id}/login-qr', [AdminUserController::class, 'generateLoginQr']);
            Route::post('/{id}/verify', [AdminUserController::class, 'verify']);
            Route::get('/{id}/tag-filters', [AdminUserTagFilterController::class, 'index']);
            Route::post('/{id}/tag-filters', [AdminUserTagFilterController::class, 'store']);
            Route::delete('/{id}/tag-filters/{filterId}', [AdminUserTagFilterController::class, 'destroy']);
        });

        // Authenticated: set initial password (used after OTP login when must_change_password=true)
        Route::post('/auth/set-initial-password', [EmailOtpController::class, 'setInitialPassword']);

        // Feedback / Bug Reports
        Route::post('/feedback', [FeedbackController::class, 'submit']);

        // Logout
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/account', [AuthController::class, 'requestAccountDeletionVerification']);
        Route::delete('/account', [AuthController::class, 'deleteAccount']);
        Route::delete('/auth/account', [AuthController::class, 'deleteAccount']);
    });

    // Authentication Routes (outside the auth:sanctum middleware)
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/check-status', [AuthController::class, 'checkStatus']);
        Route::post('/forgot-password', [PasswordResetController::class, 'forgotPassword']);
        Route::post('/reset-password', [PasswordResetController::class, 'resetPassword']);
        Route::post('/auth/otp/request', [EmailOtpController::class, 'request']);
        Route::post('/auth/otp/verify', [EmailOtpController::class, 'verify']);
        Route::post('/auth/google', [AuthController::class, 'googleLogin']);
        Route::post('/auth/facebook', [AuthController::class, 'facebookLogin']);
        Route::post('/auth/apple', [AuthController::class, 'appleLogin']);
        Route::post('/auth/discord', [AuthController::class, 'discordLogin']);
    });

    // Backwards compatible auth-prefixed routes (mobile clients expect /auth/* paths).
    // Must carry the same throttle as the primary routes above — these hit the same
    // controllers and are just as exploitable for credential guessing/OTP abuse.
    Route::prefix('auth')->middleware('throttle:10,1')->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/refresh', [AuthController::class, 'refresh']);
        Route::post('/check-status', [AuthController::class, 'checkStatus']);
        Route::post('/forgot-password', [PasswordResetController::class, 'forgotPassword']);
        Route::post('/reset-password', [PasswordResetController::class, 'resetPassword']);
        Route::post('/otp/request', [EmailOtpController::class, 'request']);
        Route::post('/otp/verify', [EmailOtpController::class, 'verify']);
        Route::post('/google', [AuthController::class, 'googleLogin']);
        Route::post('/facebook', [AuthController::class, 'facebookLogin']);
        Route::post('/apple', [AuthController::class, 'appleLogin']);
        Route::post('/discord', [AuthController::class, 'discordLogin']);
    });
});
