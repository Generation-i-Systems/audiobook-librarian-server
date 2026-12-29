<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Imports;

use App\Jobs\ProcessImportDraftJob;
use App\Models\Book;
use App\Models\Imports\ImportDraft;
use App\Models\Imports\ImportPlan;
use App\Services\BookImportService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Feature\Api\ApiTestCase;

class ImportDraftExecutionTest extends ApiTestCase
{
    use UploadsImportDrafts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpUploads();
        config(['import_drafts.execution.enabled' => true]);
        Queue::fake([ProcessImportDraftJob::class]);
    }

    protected function tearDown(): void
    {
        $this->tearDownUploads();
        parent::tearDown();
    }

    public function testVerifyQueuesTheImportOnce(): void
    {
        $draftId = $this->verifiedDraft();

        $this->assertSame('queued', $this->draftJson($draftId)['state']);
        $this->assertNotNull($this->stored($draftId)->queued_at);
        Queue::assertPushed(ProcessImportDraftJob::class, 1);
    }

    public function testVerifyQueuesNothingWhileExecutionIsDisabled(): void
    {
        config(['import_drafts.execution.enabled' => false]);

        $draftId = $this->verifiedDraft();

        $this->assertSame('verifying', $this->draftJson($draftId)['state']);
        Queue::assertNothingPushed();
    }

    public function testVerifyingAgainAfterEnablingQueuesAnAlreadyVerifiedDraft(): void
    {
        config(['import_drafts.execution.enabled' => false]);
        $draftId = $this->verifiedDraft();
        config(['import_drafts.execution.enabled' => true]);

        $this->verify($draftId, (int) $this->draftJson($draftId)['revision'])->assertStatus(202);

        $this->assertSame('queued', $this->draftJson($draftId)['state']);
        Queue::assertPushed(ProcessImportDraftJob::class, 1);
    }

    public function testExecutionAddsTheBookExactlyAsApproved(): void
    {
        $draftId = $this->verifiedDraft();
        $plan = $this->plan($draftId);

        $this->execute($draftId);

        $draft = $this->draftJson($draftId);
        $this->assertSame(['completed', null], [$draft['state'], $draft['interpretation_error']]);
        $book = Book::query()->sole();
        $this->assertSame(
            [
                $plan->metadata['title'],
                $plan->target['relative_directory'],
                $plan->metadata['authors'],
                $plan->metadata['genres'],
            ],
            [
                $book->title,
                $book->directory_path,
                $book->authors()->pluck('name')->all(),
                $book->genres()->pluck('name')->all(),
            ]
        );
        $target = $this->booksRoot . '/' . $plan->target['relative_directory'];
        $audio = $this->audioName($draftId);
        $this->assertSame($this->contents['f_01'], File::get($target . '/' . $audio));
        $this->assertSame($this->contents['f_02'], File::get($target . '/notes.txt'));
        $this->assertDirectoryDoesNotExist($this->stagingRoot . '/' . $draftId);
        $this->assertNotNull($this->stored($draftId)->completed_at);
    }

    public function testExecutionNeverUsesAFolderThatFilledUpAfterApproval(): void
    {
        $draftId = $this->verifiedDraft();
        $directory = $this->plan($draftId)->target['relative_directory'];
        $this->createLibraryDirectory($directory, true);

        $this->execute($draftId);

        $this->assertNeedsAttention($draftId, 'target_unavailable');
        $this->assertFileExists($this->booksRoot . '/' . $directory . '/01.mp3');
        $this->assertCount(1, File::files($this->booksRoot . '/' . $directory));
    }

    public function testExecutionNeverReusesARecordAlreadyAtTheTargetFolder(): void
    {
        $draftId = $this->verifiedDraft();
        $existing = $this->createLibraryBook('Other', 'Someone', $this->plan($draftId)->target['relative_directory']);

        $this->execute($draftId);

        $this->assertNeedsAttention($draftId, 'target_unavailable', 1);
        $this->assertSame('Other', $existing->fresh()->title);
    }

    public function testExecutionLeavesReplaceAndMergeForAPerson(): void
    {
        foreach (['replace', 'merge'] as $action) {
            $draftId = $this->verifiedDraft();
            $this->plan($draftId)->forceFill(['duplicate_action' => $action])->save();

            $this->execute($draftId);

            $this->assertNeedsAttention($draftId, 'duplicate_action_unsupported');
        }
    }

    public function testSkipCompletesWithoutAddingAnything(): void
    {
        $draftId = $this->verifiedDraft();
        $this->plan($draftId)->forceFill(['duplicate_action' => 'skip'])->save();

        $this->execute($draftId);

        $this->assertSame('completed', $this->draftJson($draftId)['state']);
        $this->assertSame(0, Book::query()->count());
        $this->assertSame([], File::allFiles($this->booksRoot));
    }

    public function testStagedBytesThatChangedAreNotImported(): void
    {
        $draftId = $this->verifiedDraft();
        File::put($this->stagedPath('f_01'), str_repeat('x', strlen($this->contents['f_01'])));

        $this->execute($draftId);

        $this->assertNeedsAttention($draftId, 'staged_files_changed');
    }

    public function testFailedCopyLeavesNoBookRecord(): void
    {
        $draftId = $this->verifiedDraft();
        $service = Mockery::mock(app(BookImportService::class))->makePartial();
        $service->shouldReceive('moveFilesToLibrary')->once()->andReturn(false);
        $this->app->instance(BookImportService::class, $service);

        $this->execute($draftId);

        $this->assertNeedsAttention($draftId, 'library_write_failed');
        $this->assertDirectoryExists($this->stagingRoot . '/' . $draftId);
    }

    public function testRunningTheJobAgainChangesNothing(): void
    {
        $draftId = $this->verifiedDraft();
        $this->execute($draftId);
        $revision = $this->draftJson($draftId)['revision'];

        $this->execute($draftId);

        $this->assertSame([1, $revision], [Book::query()->count(), $this->draftJson($draftId)['revision']]);
    }

    public function testAJobThatDiesMidImportIsReportedRatherThanRetried(): void
    {
        $draftId = $this->verifiedDraft();
        $this->stored($draftId)->forceFill(['state' => 'importing'])->save();

        (new ProcessImportDraftJob($this->stored($draftId)->id))->failed(null);

        $this->assertNeedsAttention($draftId, 'import_interrupted');
    }

    private function verifiedDraft(): string
    {
        [$draftId] = $this->uploadedDraft();
        $this->verify($draftId, (int) $this->draftJson($draftId)['revision'])->assertStatus(202);

        return $draftId;
    }

    private function execute(string $draftId): void
    {
        app()->call([new ProcessImportDraftJob($this->stored($draftId)->id), 'handle']);
    }

    private function stored(string $draftId): ImportDraft
    {
        return ImportDraft::query()->where('public_id', $draftId)->sole();
    }

    private function plan(string $draftId): ImportPlan
    {
        return ImportPlan::query()->where('draft_id', $this->stored($draftId)->id)->sole();
    }

    private function audioName(string $draftId): string
    {
        return (string) $this->stored($draftId)->files()->where('file_id', 'f_01')->value('relative_path');
    }

    private function assertNeedsAttention(string $draftId, string $code, int $books = 0): void
    {
        $draft = $this->draftJson($draftId);

        $this->assertSame(
            ['needs_attention', $code, $books],
            [$draft['state'], $draft['interpretation_error']['code'] ?? null, Book::query()->count()]
        );
    }
}
