<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Book;
use Carbon\Carbon;

/**
 * Builds the "year in review" (Wrapped) summary of a user's listening for one calendar year from
 * the session rows derived by {@see ListeningActivityService}.
 */
class YearInReviewService
{
    private const TOP_COUNT = 5;

    private const SECONDS_PER_DAY = 86400;

    public function __construct(
        private readonly ListeningActivityService $listeningActivityService,
        private readonly BookCompletionService $bookCompletionService,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(?int $userId, string $deviceId, int $year): array
    {
        $prefix = sprintf('%04d-', $year);
        $sessions = $this->listeningActivityService->getSessions($userId, $deviceId)
            ->filter(static fn (object $session): bool => str_starts_with($session->listening_date, $prefix)
                && $session->seconds_listened > 0)
            ->values();

        $books = Book::query()
            ->with(['authors:id,name', 'genres:id,name'])
            ->whereIn('id', $sessions->pluck('book_id')->unique())
            ->get()
            ->keyBy('id');

        $secondsByDay = $sessions->groupBy('listening_date')
            ->map(static fn ($daySessions): int => min(self::SECONDS_PER_DAY, (int) $daySessions->sum('seconds_listened')));
        $secondsByMonth = $secondsByDay->groupBy(static fn (int $seconds, string $date): string => substr($date, 0, 7))
            ->map(static fn ($monthDays): int => (int) $monthDays->sum());
        $bookCountByMonth = $sessions->groupBy(static fn (object $session): string => substr($session->listening_date, 0, 7))
            ->map(static fn ($monthSessions): int => $monthSessions->pluck('book_id')->unique()->count());

        $secondsByBook = [];
        $secondsByAuthor = [];
        $secondsByGenre = [];
        foreach ($sessions as $session) {
            $book = $books->get($session->book_id);
            if (! $book instanceof Book) {
                continue;
            }
            $this->add($secondsByBook, $book->title, $session->seconds_listened);
            foreach ($book->authors->pluck('name')->unique() as $author) {
                $this->add($secondsByAuthor, (string) $author, $session->seconds_listened);
            }
            foreach ($book->genres->pluck('name')->unique() as $genre) {
                $this->add($secondsByGenre, (string) $genre, $session->seconds_listened);
            }
        }

        $secondsByHour = $sessions->groupBy(static fn (object $session): int => $session->session_start->hour)
            ->map(static fn ($hourSessions): int => (int) $hourSessions->sum('seconds_listened'));

        return [
            'year'                    => $year,
            'total_seconds'           => (int) $secondsByDay->sum(),
            'active_days'             => $secondsByDay->count(),
            'longest_streak_days'     => $this->longestStreak($secondsByDay->keys()->all()),
            'books_listened'          => $sessions->pluck('book_id')->unique()->count(),
            'books_finished'          => $this->booksFinished($userId, $year),
            'top_books'               => $this->ranked($secondsByBook),
            'top_authors'             => $this->ranked($secondsByAuthor),
            'top_genres'              => $this->ranked($secondsByGenre),
            'busiest_month_by_time'   => $this->busiest($secondsByMonth->all()),
            'busiest_month_by_books'  => $this->busiest($bookCountByMonth->all()),
            'busiest_day'             => $this->busiest($secondsByDay->all()),
            'peak_hour'               => $this->busiest($secondsByHour->all())['key'] ?? null,
        ];
    }

    /**
     * @param array<string, int> $totals
     */
    private function add(array &$totals, string $name, int $seconds): void
    {
        $totals[$name] = ($totals[$name] ?? 0) + $seconds;
    }

    /**
     * @param array<string, int> $totals
     * @return list<array{name: string, seconds: int}>
     */
    private function ranked(array $totals): array
    {
        $names = array_map('strval', array_keys($totals));
        $values = array_values($totals);
        array_multisort($values, SORT_DESC, $names, SORT_ASC);

        $ranked = [];
        foreach (array_slice($names, 0, self::TOP_COUNT) as $name) {
            $ranked[] = ['name' => $name, 'seconds' => $totals[$name]];
        }

        return $ranked;
    }

    /**
     * @param array<int|string, int> $totals
     * @return array{key: int|string, value: int}|null
     */
    private function busiest(array $totals): ?array
    {
        if ($totals === []) {
            return null;
        }
        $keys = array_keys($totals);
        $values = array_values($totals);
        array_multisort($values, SORT_DESC, $keys, SORT_ASC);

        return ['key' => $keys[0], 'value' => $values[0]];
    }

    /**
     * @param list<string> $dates Y-m-d dates with listening
     */
    private function longestStreak(array $dates): int
    {
        sort($dates);
        $longest = 0;
        $run = 0;
        $previous = null;
        foreach ($dates as $date) {
            $run = $previous !== null && Carbon::parse($previous)->addDay()->toDateString() === $date ? $run + 1 : 1;
            $longest = max($longest, $run);
            $previous = $date;
        }

        return $longest;
    }

    private function booksFinished(?int $userId, int $year): int
    {
        if ($userId === null) {
            return 0;
        }

        return $this->bookCompletionService->getCompletedBookDatesForUser($userId)
            ->filter(static fn (Carbon $finishedAt): bool => $finishedAt->year === $year)
            ->count();
    }
}
