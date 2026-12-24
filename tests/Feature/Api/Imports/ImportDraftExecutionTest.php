<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Imports;

use App\Enums\ImportDraftState;
use App\Models\Book;
use App\Models\Imports\ImportDraft;
use App\Models\Imports\ImportEvent;
use App\Services\Imports\ImportDraftExecutionService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Finder\SplFileInfo;
use Tests\Feature\Api\ApiTestCase;

/**
 * imports.v1 final execution: a verified upload becomes a library book (or waits for a decision).
 */
class ImportDraftExecutionTest extends ApiTestCase
{
    use BuildsImportObservations;

    private const CHUNK = 64;

    private string $stagingRoot = '';

    /** @var array<string, string> file_id => content */
    private array $contents = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpImportDrafts();
        Storage::fake('trash');
        $this->stagingRoot = sys_get_temp_dir() . '/import-execution-test-' . Str::random(8);
        config([
            'import_drafts.staging_root' => $this->stagingRoot,
            'import_drafts.max_upload_chunk_bytes' => self::CHUNK,
            'import_drafts.execute' => true,
        ]);
        $this->contents = [
            'f_01' => random_bytes(200),
            'f_02' => str_repeat('liner notes ', 3),
        ];
    }

    protected function tearDown(): void
    {
        if (File::isDirectory($this->stagingRoot)) {
            File::deleteDirectory($this->stagingRoot);
        }
        $this->tearDownImportDrafts();
        parent::tearDown();
    }

    public function testVerifiedUploadStaysVerifyingWhenExecutionIsOff(): void
    {
        config(['import_drafts.execute' => false]);
        $booksBefore = Book::query()->count();

        $draft = $this->verifiedDraft();

        $this->assertSame('verifying', $draft['state']);
        $this->assertSame('verified', $draft['transfer']['state']);
        $this->assertNull($draft['import_result']);
        $this->assertSame($booksBefore, Book::query()->count());
    }

    public function testVerifiedUploadBecomesANewBookInTheApprovedFolder(): void
    {
        $draft = $this->verifiedDraft();
        $target = (string) $draft['plan']['target']['relative_directory'];

        $this->assertSame('completed', $draft['state']);
        $book = Book::query()->findOrFail($draft['import_result']['book_id']);
        $this->assertSame(
            ['outcome' => 'imported', 'book_id' => $book->id, 'directory_path' => $target],
            $draft['import_result']
        );
        $this->assertSame([$target, 'Dust Road'], [$book->directory_path, $book->title]);
        $this->assertSame($this->contents['f_01'], file_get_contents($this->booksRoot . '/' . $target . '/Dust Road.m4b'));
        $this->assertSame($this->contents['f_02'], file_get_contents($this->booksRoot . '/' . $target . '/notes.txt'));
        $this->assertDirectoryDoesNotExist($this->stagingRoot . '/' . $draft['id']);
        $this->assertSame(
            ['state_changed:queued', 'state_changed:importing', 'import_completed', 'state_changed:completed'],
            $this->executionEvents((string) $draft['id'])
        );
    }

    public function testTargetTakenAfterApprovalNeedsAttentionAndTouchesNothing(): void
    {
        [$draftId, $revision, $planRevision] = $this->approvedDraft();
        $target = (string) $this->draftJson($draftId)['plan']['target']['relative_directory'];
        $this->createLibraryDirectory($target, true);
        $booksBefore = Book::query()->count();

        $draft = $this->uploadAndVerify($draftId, $revision, $planRevision);

        $this->assertSame('needs_attention', $draft['state']);
        $this->assertSame(['outcome' => 'needs_attention', 'reason' => 'target_unavailable'], $draft['import_result']);
        $this->assertSame($booksBefore, Book::query()->count());
        $this->assertSame(['01.mp3'], $this->fileNames($this->booksRoot . '/' . $target));
        $this->assertDirectoryExists($this->stagingRoot . '/' . $draftId);
    }

    public function testDuplicateActionsOtherThanNewBookNeedAttention(): void
    {
        $this->createLibraryBook('Dust Road', 'Jane Author', 'Fantasy/Jane Author/Dust Road');
        $this->createLibraryDirectory('Fantasy/Jane Author/Dust Road', true);
        $draft = $this->createInterpretedDraft($this->observationWithNotes());
        $options = (array) collect($draft['recommendation']['required_decisions'])
            ->firstWhere('id', 'duplicate_action')['options'];
        $action = array_values(array_intersect(['replace', 'merge'], $options))[0];
        $payload = $this->approvalFromDefaults($draft);
        $payload['duplicate_action'] = $action;
        $payload['target'] = ['candidate_id' => $this->candidateFor($draft, $action)];
        $approved = (array) $this->approve((string) $draft['id'], $payload)->assertOk()->json('draft');
        $booksBefore = Book::query()->count();

        $result = $this->uploadAndVerify(
            (string) $approved['id'],
            (int) $approved['revision'],
            (int) $approved['plan_revision']
        );

        $this->assertSame('needs_attention', $result['state']);
        $this->assertSame(
            ['outcome' => 'needs_attention', 'reason' => 'duplicate_action_not_supported'],
            $result['import_result']
        );
        $this->assertSame($booksBefore, Book::query()->count());
        $this->assertSame(['01.mp3'], $this->fileNames($this->booksRoot . '/Fantasy/Jane Author/Dust Road'));
    }

    public function testSkipCompletesWithoutImportingAndDeletesStagedBytes(): void
    {
        $this->createLibraryBook('Dust Road', 'Jane Author', 'Fantasy/Jane Author/Dust Road');
        $this->createLibraryDirectory('Fantasy/Jane Author/Dust Road', true);
        $draft = $this->createInterpretedDraft($this->observationWithNotes());
        $payload = $this->approvalFromDefaults($draft);
        $payload['duplicate_action'] = 'skip';
        $approved = (array) $this->approve((string) $draft['id'], $payload)->assertOk()->json('draft');
        $booksBefore = Book::query()->count();

        $result = $this->uploadAndVerify(
            (string) $approved['id'],
            (int) $approved['revision'],
            (int) $approved['plan_revision']
        );

        $this->assertSame('completed', $result['state']);
        $this->assertSame(['outcome' => 'skipped'], $result['import_result']);
        $this->assertSame($booksBefore, Book::query()->count());
        $this->assertDirectoryDoesNotExist($this->stagingRoot . '/' . $approved['id']);
    }

    public function testFailedMoveLeavesNoBookRecordAndFailsTheDraft(): void
    {
        [$draftId, $revision, $planRevision] = $this->approvedDraft();
        $target = (string) $this->draftJson($draftId)['plan']['target']['relative_directory'];
        // A plain file where the book folder should go: not an occupied folder, but nothing can be moved there.
        File::makeDirectory(dirname($this->booksRoot . '/' . $target), 0755, true);
        File::put($this->booksRoot . '/' . $target, 'not a folder');
        $booksBefore = Book::query()->count();

        $draft = $this->uploadAndVerify($draftId, $revision, $planRevision);

        $this->assertSame('failed', $draft['state']);
        $this->assertSame(['outcome' => 'failed', 'reason' => 'import_failed'], $draft['import_result']);
        $this->assertSame($booksBefore, Book::query()->count());
        $this->assertSame(0, Book::query()->where('directory_path', $target)->count());
    }

    public function testExecutingADraftThatIsNotQueuedChangesNothing(): void
    {
        $draft = $this->verifiedDraft();
        $stored = ImportDraft::query()->where('public_id', $draft['id'])->sole();
        $revision = $stored->revision;
        $booksBefore = Book::query()->count();

        app(ImportDraftExecutionService::class)->execute($stored->id);

        $stored->refresh();
        $this->assertSame(
            [ImportDraftState::COMPLETED, $revision, $booksBefore],
            [$stored->state, $stored->revision, Book::query()->count()]
        );
    }

    public function testRepeatingVerifyQueuesADraftVerifiedWhileExecutionWasOff(): void
    {
        config(['import_drafts.execute' => false]);
        $draft = $this->verifiedDraft();
        config(['import_drafts.execute' => true]);

        $this->verify((string) $draft['id'], (int) $draft['revision'])->assertStatus(202);

        $this->assertSame('completed', $this->draftJson((string) $draft['id'])['state']);
    }

    /**
     * @return array<string, mixed>
     */
    private function verifiedDraft(): array
    {
        [$draftId, $revision, $planRevision] = $this->approvedDraft();

        return $this->uploadAndVerify($draftId, $revision, $planRevision);
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadAndVerify(string $draftId, int $revision, int $planRevision): array
    {
        $this->createUploads($draftId, $revision, $this->sessionFiles($planRevision))->assertCreated();
        foreach ($this->contents as $fileId => $content) {
            $this->uploadAll($draftId, $fileId, $content);
        }
        $this->verify($draftId, (int) $this->draftJson($draftId)['revision'])->assertStatus(202);

        return $this->draftJson($draftId);
    }

    /**
     * @return array{0: string, 1: int, 2: int} draft id, current revision, plan revision
     */
    private function approvedDraft(): array
    {
        $draft = $this->createInterpretedDraft($this->observationWithNotes());
        $approved = (array) $this->approve((string) $draft['id'], $this->approvalFromDefaults($draft))
            ->assertOk()->json('draft');

        return [(string) $approved['id'], (int) $approved['revision'], (int) $approved['plan_revision']];
    }

    /**
     * @return array<string, mixed>
     */
    private function observationWithNotes(): array
    {
        $observation = $this->dustRoadObservation();
        $observation['source']['files'][0]['bytes'] = strlen($this->contents['f_01']);
        $observation['source']['files'][] = [
            'file_id' => 'f_02', 'relative_path' => 'notes.txt', 'role' => 'other', 'bytes' => strlen($this->contents['f_02']),
        ];

        return $observation;
    }

    /**
     * @param array<string, mixed> $draft
     */
    private function candidateFor(array $draft, string $duplicateAction): string
    {
        foreach ($draft['recommendation']['target_candidates'] as $candidate) {
            if (in_array($duplicateAction, (array) ($candidate['duplicate_actions'] ?? []), true)) {
                return (string) $candidate['id'];
            }
        }
        $this->fail('No destination offers ' . $duplicateAction);
    }

    /**
     * @return array<int, string>
     */
    private function fileNames(string $directory): array
    {
        return array_map(static fn (SplFileInfo $file): string => $file->getFilename(), File::files($directory));
    }

    /**
     * @return array<int, string>
     */
    private function executionEvents(string $draftId): array
    {
        $draft = ImportDraft::query()->where('public_id', $draftId)->sole();
        $verified = ImportEvent::query()->where('draft_id', $draft->id)->where('event_type', 'transfer_verified')->sole();

        return ImportEvent::query()
            ->where('draft_id', $draft->id)
            ->where('id', '>', $verified->id)
            ->orderBy('id')
            ->get()
            ->map(static fn (ImportEvent $event): string => $event->event_type === 'state_changed'
                ? 'state_changed:' . $event->payload['state']
                : $event->event_type)
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionFiles(int $planRevision): array
    {
        $files = [];
        foreach ($this->contents as $fileId => $content) {
            $files[] = ['file_id' => $fileId, 'sha256' => hash('sha256', $content), 'bytes' => strlen($content)];
        }

        return ['plan_revision' => $planRevision, 'files' => $files];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function createUploads(string $draftId, int $revision, array $body): TestResponse
    {
        return $this->withDraftHeaders(['Idempotency-Key' => (string) Str::uuid(), 'If-Match' => '"' . $revision . '"'])
            ->postJson(self::DRAFTS_URL . '/' . $draftId . '/uploads', $body);
    }

    private function verify(string $draftId, int $revision): TestResponse
    {
        return $this->withDraftHeaders(['Idempotency-Key' => (string) Str::uuid(), 'If-Match' => '"' . $revision . '"'])
            ->postJson(self::DRAFTS_URL . '/' . $draftId . '/verify', []);
    }

    private function uploadAll(string $draftId, string $fileId, string $content): void
    {
        for ($offset = 0; $offset < strlen($content); $offset += self::CHUNK) {
            $this->call('PATCH', '/api/v1/imports/drafts/' . $draftId . '/uploads/' . $fileId, [], [], [], [
                'CONTENT_TYPE' => 'application/offset+octet-stream',
                'CONTENT_LENGTH' => (string) strlen(substr($content, $offset, self::CHUNK)),
                'HTTP_UPLOAD_OFFSET' => (string) $offset,
                'HTTP_ACCEPT' => 'application/json',
            ], substr($content, $offset, self::CHUNK))->assertNoContent();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function draftJson(string $draftId): array
    {
        return (array) $this->withDraftHeaders([])->getJson(self::DRAFTS_URL . '/' . $draftId)->assertOk()->json('draft');
    }
}
