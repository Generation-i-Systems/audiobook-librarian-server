<?php

declare(strict_types=1);

namespace App\Services\Recommendations;

use App\Contracts\AI\AIProviderInterface;
use App\Models\Book;
use App\Models\RecommendationShelfBook;
use App\Models\UserBookStatus;
use App\Services\AI\AIProviderFactory;
use App\Services\BookCompletionService;
use App\Services\ListeningActivityService;
use App\Services\UserBlockFilterService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Picks what a listener should start the new year with. The AI is asked for a long list of audiobooks
 * (so the whole library never leaves the server); only the ones that exist in this library as audio
 * are kept, then the user's precomputed discovery shelves are appended. The result holds at most one book per
 * series and, where possible, one per author.
 */
class YearInReviewRecommendationService
{
    public const AI_SUGGESTION_COUNT = 20;

    public const RESULT_LIMIT = 5;

    private const PROFILE_BOOK_LIMIT = 15;

    private const SHELF_HINT_LIMIT = 15;

    private const CACHE_HOURS = 12;

    private const MATCH_CANDIDATE_LIMIT = 10;

    public function __construct(
        private readonly ListeningActivityService $listeningActivityService,
        private readonly BookCompletionService $bookCompletionService,
        private readonly UserBlockFilterService $blockFilter,
        private readonly ?AIProviderInterface $aiProvider = null,
    ) {
    }

    /**
     * @return list<array{book_id: int, reason: string|null, source: string}>
     */
    public function recommend(int $userId, string $deviceId, int $year): array
    {
        return Cache::remember(
            sprintf('year-in-review-recommendations:%d:%d', $userId, $year),
            now()->addHours(self::CACHE_HOURS),
            fn (): array => $this->compute($userId, $deviceId, $year),
        );
    }

    /**
     * @return list<array{book_id: int, reason: string|null, source: string}>
     */
    private function compute(int $userId, string $deviceId, int $year): array
    {
        $listenedIds = $this->listenedBookIds($userId, $deviceId);
        $excluded = array_values(array_unique(array_merge($listenedIds, $this->consumedBookIds($userId))));
        $profile = $this->profile($userId, $deviceId, $year);
        $shelfBooks = $this->shelfBookIds($userId, $excluded);

        $candidates = $profile !== [] ? $this->aiPicks($profile, $shelfBooks, $excluded, $userId) : [];
        $chosenIds = array_column($candidates, 'book_id');
        $visibleShelfIds = $this->visibleAudiobookIds(array_values(array_diff($shelfBooks, $chosenIds)), $userId);
        foreach ($visibleShelfIds as $bookId) {
            $candidates[] = ['book_id' => $bookId, 'reason' => null, 'source' => 'engine'];
        }

        return $this->limitSeriesAndAuthors($candidates);
    }

    /**
     * Keeps at most one book per series and, where enough candidates exist, one per author: the first pass
     * takes only unseen authors, the second pass tops up with repeat authors (still never a repeat series).
     *
     * @param list<array{book_id: int, reason: string|null, source: string}> $candidates ranked best first
     * @return list<array{book_id: int, reason: string|null, source: string}>
     */
    private function limitSeriesAndAuthors(array $candidates): array
    {
        $books = Book::query()
            ->with(['authors:id', 'series:id'])
            ->whereIn('id', array_column($candidates, 'book_id'))
            ->get()
            ->keyBy('id');

        $seriesSeen = [];
        $authorsSeen = [];
        $chosen = [];
        foreach ([true, false] as $distinctAuthors) {
            foreach ($candidates as $candidate) {
                $bookId = $candidate['book_id'];
                $book = $books->get($bookId);
                if (count($chosen) >= self::RESULT_LIMIT) {
                    break 2;
                }
                if (!$book instanceof Book || isset($chosen[$bookId])) {
                    continue;
                }
                $seriesIds = $book->series->pluck('id')->all();
                $authorIds = $book->authors->pluck('id')->all();
                if (array_intersect($seriesIds, $seriesSeen) !== []) {
                    continue;
                }
                if ($distinctAuthors && array_intersect($authorIds, $authorsSeen) !== []) {
                    continue;
                }
                $chosen[$bookId] = $candidate;
                $seriesSeen = array_merge($seriesSeen, $seriesIds);
                $authorsSeen = array_merge($authorsSeen, $authorIds);
            }
        }

        return array_values(array_filter(
            $candidates,
            static fn (array $candidate): bool => isset($chosen[$candidate['book_id']]),
        ));
    }

    /**
     * @param list<array<string, mixed>> $profile
     * @param list<int> $shelfBooks
     * @param list<int> $excluded
     * @return list<array{book_id: int, reason: string|null, source: string}>
     */
    private function aiPicks(array $profile, array $shelfBooks, array $excluded, int $userId): array
    {
        try {
            $response = ($this->aiProvider ?? AIProviderFactory::make())->completeStructured(
                $this->prompt($profile, $this->titlesOf($shelfBooks)),
                ['required' => ['recommendations']],
            );
        } catch (\Throwable $e) {
            Log::warning('Year in review AI recommendations failed', ['error' => $e->getMessage()]);

            return [];
        }

        $suggestions = $response->isSuccess() ? ($response->getData()['recommendations'] ?? null) : null;
        if (!is_array($suggestions)) {
            return [];
        }

        $picks = [];
        $takenIds = $excluded;
        $takenTitles = [];
        foreach (array_slice($suggestions, 0, self::AI_SUGGESTION_COUNT) as $suggestion) {
            $book = is_array($suggestion) ? $this->matchInLibrary($suggestion, $takenIds, $userId) : null;
            if ($book === null || in_array(BookCompletionService::normalizeTitle($book->title), $takenTitles, true)) {
                continue;
            }
            $takenIds[] = $book->id;
            $takenTitles[] = BookCompletionService::normalizeTitle($book->title);
            $reason = trim((string) ($suggestion['reason'] ?? ''));
            $picks[] = ['book_id' => $book->id, 'reason' => $reason === '' ? null : $reason, 'source' => 'ai'];
        }

        return $picks;
    }

    /**
     * @param array<string, mixed> $suggestion
     * @param list<int> $excludedIds
     */
    private function matchInLibrary(array $suggestion, array $excludedIds, int $userId): ?Book
    {
        $title = trim((string) ($suggestion['title'] ?? ''));
        $author = trim((string) ($suggestion['author'] ?? ''));
        $normalizedTitle = BookCompletionService::normalizeTitle($title);
        if ($normalizedTitle === '') {
            return null;
        }

        $candidates = $this->audiobooks($userId)
            ->whereNotIn('id', $excludedIds ?: [0])
            ->where('title', 'like', '%' . $this->likeFragment($title) . '%')
            ->with('authors:id,name')
            ->limit(self::MATCH_CANDIDATE_LIMIT)
            ->get();

        return $candidates->first(function (Book $book) use ($normalizedTitle, $author): bool {
            if (BookCompletionService::normalizeTitle($book->title) !== $normalizedTitle) {
                return false;
            }

            return $author === '' || $book->authors->contains(
                fn ($candidate): bool => $this->sameAuthor((string) $candidate->name, $author)
            );
        });
    }

    private function sameAuthor(string $candidate, string $suggested): bool
    {
        $candidate = BookCompletionService::normalizeTitle($candidate);
        $suggested = BookCompletionService::normalizeTitle($suggested);

        return $candidate !== '' && ($candidate === $suggested || str_contains($candidate, $suggested) || str_contains($suggested, $candidate));
    }

    private function likeFragment(string $title): string
    {
        return addcslashes(trim(explode(':', $title)[0]), '%_\\');
    }

    /** @return Builder<Book> */
    private function audiobooks(int $userId): Builder
    {
        $query = Book::query()->where('audio_file_count', '>', 0);
        $this->blockFilter->applyToBookQuery($query, $userId);

        return $query;
    }

    /**
     * @param list<int> $bookIds
     * @return list<int> the given ids that are visible audiobooks, in the given order
     */
    private function visibleAudiobookIds(array $bookIds, int $userId): array
    {
        $visible = $this->audiobooks($userId)->whereKey($bookIds)->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        return array_values(array_intersect($bookIds, $visible));
    }

    /**
     * @param list<array<string, mixed>> $profile
     * @param list<string> $shelfTitles
     */
    private function prompt(array $profile, array $shelfTitles): string
    {
        return sprintf(
            "A listener is choosing audiobooks to start the new year. Here is what they listened to this past year " .
            "(JSON; series_size is how many audiobooks the series has in our library, series_position is the book's " .
            "place in it, hours is time spent):\n%s\n\n" .
            "Books our own recommender already likes for them (JSON): %s\n\n" .
            "Suggest exactly %d different audiobooks they have not listened to, matching their taste in genre, tone, " .
            "length, series appetite and narrators. Only suggest books that exist in AUDIO format (audiobook " .
            "editions), never print-only titles. Give each a one-sentence reason that mentions what they enjoyed. " .
            "Return JSON: {\"recommendations\": [{\"title\": string, \"author\": string, \"reason\": string}]}.",
            json_encode($profile, JSON_UNESCAPED_UNICODE),
            json_encode($shelfTitles, JSON_UNESCAPED_UNICODE),
            self::AI_SUGGESTION_COUNT,
        );
    }

    /**
     * What the user listened to in the year, biggest first, with the attributes the AI needs to judge taste.
     *
     * @return list<array<string, mixed>>
     */
    private function profile(int $userId, string $deviceId, int $year): array
    {
        $prefix = sprintf('%04d-', $year);
        $secondsByBook = $this->listeningActivityService->getSessions($userId, $deviceId)
            ->filter(static fn (object $session): bool => str_starts_with($session->listening_date, $prefix))
            ->groupBy('book_id')
            ->map(static fn (Collection $sessions): int => (int) $sessions->sum('seconds_listened'))
            ->filter(static fn (int $seconds): bool => $seconds > 0)
            ->sortDesc()
            ->take(self::PROFILE_BOOK_LIMIT);

        if ($secondsByBook->isEmpty()) {
            return [];
        }

        $books = Book::query()
            ->with(['authors:id,name', 'narrators:id,name', 'genres:id,name', 'series:id,name'])
            ->whereIn('id', $secondsByBook->keys())
            ->get()
            ->keyBy('id');
        $completed = $this->bookCompletionService->getCompletedBookIdsForUser($userId);
        $seriesSizes = $this->seriesSizes($books->flatMap(fn (Book $book) => $book->series->pluck('id'))->unique()->all());

        $profile = [];
        foreach ($secondsByBook->all() as $bookId => $seconds) {
            $book = $books->get($bookId);
            if (!$book instanceof Book) {
                continue;
            }
            $series = $book->series->first();
            $profile[] = [
                'title' => $book->title,
                'authors' => $book->authors->pluck('name')->all(),
                'narrators' => $book->narrators->pluck('name')->all(),
                'genres' => $book->genres->pluck('name')->all(),
                'series' => $series?->name,
                'series_position' => $series->pivot->series_number ?? null,
                'series_size' => $series ? ($seriesSizes[$series->id] ?? null) : null,
                'book_hours' => $book->duration ? round($book->duration / 3600, 1) : null,
                'hours' => round($seconds / 3600, 1),
                'finished' => in_array($book->id, $completed, true),
            ];
        }

        return $profile;
    }

    /**
     * @param list<int> $seriesIds
     * @return array<int, int> audiobooks per series
     */
    private function seriesSizes(array $seriesIds): array
    {
        if ($seriesIds === []) {
            return [];
        }

        return DB::table('book_series')
            ->join('books', 'books.id', '=', 'book_series.book_id')
            ->whereIn('book_series.series_id', $seriesIds)
            ->where('books.audio_file_count', '>', 0)
            ->groupBy('book_series.series_id')
            ->selectRaw('book_series.series_id as series_id, count(*) as size')
            ->pluck('size', 'series_id')
            ->map(static fn ($size): int => (int) $size)
            ->all();
    }

    /** @return list<int> every book the user has ever listened to, in any year */
    private function listenedBookIds(int $userId, string $deviceId): array
    {
        return $this->listeningActivityService->getSessions($userId, $deviceId)
            ->pluck('book_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** @return list<int> */
    private function consumedBookIds(int $userId): array
    {
        $markedRead = UserBookStatus::where('user_id', $userId)
            ->whereNotNull('marked_read_at')
            ->whereNotNull('book_id')
            ->pluck('book_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return array_values(array_unique(array_merge($markedRead, $this->bookCompletionService->getCompletedBookIdsForUser($userId))));
    }

    /**
     * @param list<int> $excluded
     * @return list<int>
     */
    private function shelfBookIds(int $userId, array $excluded): array
    {
        return RecommendationShelfBook::query()
            ->whereHas('shelf', fn ($query) => $query->where('user_id', $userId))
            ->whereNotIn('book_id', $excluded ?: [0])
            ->orderByDesc('score')
            ->orderBy('rank')
            ->pluck('book_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param list<int> $bookIds
     * @return list<string>
     */
    private function titlesOf(array $bookIds): array
    {
        return Book::query()
            ->whereIn('id', array_slice($bookIds, 0, self::SHELF_HINT_LIMIT))
            ->with('authors:id,name')
            ->get()
            ->map(static fn (Book $book): string => $book->title . ' — ' . $book->authors->pluck('name')->join(', '))
            ->values()
            ->all();
    }
}
