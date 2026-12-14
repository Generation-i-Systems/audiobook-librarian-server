<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\BlockedEntity;
use App\Models\Book;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Models\UserList;
use App\Models\UserListInvite;
use App\Models\UserListItem;
use App\Models\UserListMember;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SharedUserListTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $dana;
    protected User $lee;
    protected Book $book;
    protected UserList $list;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['email_verified_at' => now(), 'role' => 'library-user']);
        $this->dana = User::factory()->create(['email_verified_at' => now(), 'role' => 'library-user']);
        $this->lee = User::factory()->create(['email_verified_at' => now(), 'role' => 'library-user']);
        $this->book = Book::factory()->create();
        $this->list = $this->makeList($this->owner, 'Road trip');
    }

    private function makeList(User $owner, string $name, bool $default = false): UserList
    {
        return UserList::create([
            'user_id' => $owner->id,
            'string_id' => (string) Str::uuid(),
            'name' => $name,
            'is_default' => $default,
            'created_at' => 1000,
            'updated_at' => 1000,
        ]);
    }

    private function addMember(User $user, string $role = 'editor', string $status = 'accepted'): UserListMember
    {
        return UserListMember::create([
            'user_list_id' => $this->list->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => $status,
            'invited_by' => $this->owner->id,
            'invited_via' => 'notification',
            'created_at' => 1000,
            'accepted_at' => $status === 'accepted' ? 2000 : null,
        ]);
    }

    private function addBook(?Book $book = null, int $position = 0): UserListItem
    {
        return UserListItem::create([
            'user_list_id' => $this->list->id,
            'book_id' => ($book ?? $this->book)->id,
            'added_at' => 1000,
            'added_by' => $this->owner->id,
            'position' => $position,
            'updated_at' => 1000,
        ]);
    }

    private function as(User $user): static
    {
        Sanctum::actingAs($user);

        return $this;
    }

    private function url(string $suffix = ''): string
    {
        return '/api/v1/lists/' . $this->list->string_id . $suffix;
    }

    public function testListsExposeCommentSortModeAndOwnerRole(): void
    {
        $this->as($this->owner)->getJson('/api/v1/lists')->assertOk()->assertJson([
            'lists' => [[
                'id' => $this->list->string_id,
                'description' => null,
                'sort_mode' => 'added',
                'role' => 'owner',
                'shared' => false,
                'member_count' => 0,
                'owner' => ['id' => $this->owner->id, 'name' => $this->owner->name],
            ]],
            'pending_shares' => [],
        ]);
    }

    public function testOwnerCanSetCommentAndSortMode(): void
    {
        $this->as($this->owner)->patchJson($this->url(), [
            'description' => 'Books for the drive to Denver',
            'sort_mode' => 'manual',
        ])->assertOk()->assertJsonPath('list.description', 'Books for the drive to Denver')
            ->assertJsonPath('list.sort_mode', 'manual')
            ->assertJsonPath('list.name', 'Road trip');
    }

    public function testInvalidSortModeIsRejected(): void
    {
        $this->as($this->owner)->patchJson($this->url(), ['sort_mode' => 'random'])->assertStatus(422);
    }

    public function testEditorCannotRenameOrChangeSortMode(): void
    {
        $this->addMember($this->dana);

        $this->as($this->dana)->patchJson($this->url(), ['name' => 'Mine now'])->assertStatus(403);
        $this->as($this->dana)->patchJson($this->url(), ['sort_mode' => 'title'])->assertStatus(403);
        $this->as($this->dana)->deleteJson($this->url())->assertStatus(403);
    }

    public function testAddingABookRecordsWhoAddedItAndAnOptionalNote(): void
    {
        $this->addMember($this->dana);

        $this->as($this->dana)->postJson($this->url('/items'), [
            'book_id' => $this->book->id,
            'added_at' => 5000,
            'note' => 'Great narrator',
        ])->assertStatus(201)->assertJsonPath('item.note', 'Great narrator')
            ->assertJsonPath('item.added_by', ['id' => $this->dana->id, 'name' => $this->dana->name]);
    }

    public function testEditorCanEditABookNoteButViewerCannot(): void
    {
        $this->addMember($this->dana);
        $this->addMember($this->lee, 'viewer');
        $this->addBook();
        $path = $this->url('/items/' . $this->book->id);

        $this->as($this->dana)->patchJson($path, ['note' => 'Start here'])->assertOk()
            ->assertJsonPath('item.note', 'Start here');
        $this->as($this->lee)->patchJson($path, ['note' => 'Nope'])->assertStatus(403);
        $this->assertDatabaseHas('user_list_items', ['book_id' => $this->book->id, 'note' => 'Start here']);
    }

    public function testBookNoteCanBeCleared(): void
    {
        $this->addBook();

        $this->as($this->owner)->patchJson($this->url('/items/' . $this->book->id), ['note' => 'x'])->assertOk();
        $this->as($this->owner)->patchJson($this->url('/items/' . $this->book->id), ['note' => null])->assertOk()
            ->assertJsonPath('item.note', null);
    }

    public function testManualOrderIsSharedWithEveryoneAndEditorsCanReorder(): void
    {
        $second = Book::factory()->create();
        $third = Book::factory()->create();
        $this->addBook($this->book, 0);
        $this->addBook($second, 1);
        $this->addBook($third, 2);
        $this->addMember($this->dana);
        $this->addMember($this->lee, 'viewer');
        $this->list->update(['sort_mode' => 'manual']);

        $this->as($this->dana)->postJson($this->url('/reorder'), [
            'book_ids' => [$third->id, $this->book->id, $second->id],
        ])->assertOk();

        $expected = [$third->id, $this->book->id, $second->id];
        foreach ([$this->owner, $this->dana, $this->lee] as $viewer) {
            $ids = $this->as($viewer)->getJson($this->url('/items'))->assertOk()->json('items.*.book_id');
            $this->assertSame($expected, $ids);
        }
    }

    public function testViewerCannotReorder(): void
    {
        $this->addBook();
        $this->addMember($this->lee, 'viewer');
        $this->list->update(['sort_mode' => 'manual']);

        $this->as($this->lee)->postJson($this->url('/reorder'), ['book_ids' => [$this->book->id]])->assertStatus(403);
    }

    public function testReorderRequiresManualSortMode(): void
    {
        $this->addBook();

        $this->as($this->owner)->postJson($this->url('/reorder'), ['book_ids' => [$this->book->id]])
            ->assertStatus(422);
    }

    public function testReorderRejectsBooksThatAreNotInTheList(): void
    {
        $this->addBook();
        $this->list->update(['sort_mode' => 'manual']);
        $other = Book::factory()->create();

        $this->as($this->owner)->postJson($this->url('/reorder'), ['book_ids' => [$this->book->id, $other->id]])
            ->assertStatus(422);
    }

    public function testNewBooksGoToTheEndOfTheManualOrder(): void
    {
        $this->addBook($this->book, 4);
        $other = Book::factory()->create();

        $this->as($this->owner)->postJson($this->url('/items'), ['book_id' => $other->id, 'added_at' => 9])
            ->assertStatus(201)->assertJsonPath('item.position', 5);
    }

    public function testOwnerCanShareWithAUserWhichCreatesAPendingShareAndNotification(): void
    {
        $this->as($this->owner)->postJson($this->url('/shares'), ['user_id' => $this->dana->id])
            ->assertStatus(201)->assertJson(['member' => ['user_id' => $this->dana->id, 'status' => 'pending',
                'role' => 'editor']]);

        $this->assertDatabaseHas('user_list_members', [
            'user_list_id' => $this->list->id,
            'user_id' => $this->dana->id,
            'status' => 'pending',
            'invited_via' => 'notification',
            'invited_by' => $this->owner->id,
        ]);
        $notification = UserNotification::where('user_id', $this->dana->id)->firstOrFail();
        $this->assertSame('list_share', $notification->type);
        $this->assertSame($this->owner->id, $notification->actor_id);
        $this->assertSame($this->list->string_id, $notification->payload['list_id']);
        $this->assertSame('Road trip', $notification->payload['list_name']);
    }

    public function testPendingShareAppearsForTheRecipientAndGrantsNoAccessUntilAccepted(): void
    {
        $this->addBook();
        $this->addMember($this->dana, 'editor', 'pending');

        $this->as($this->dana)->getJson('/api/v1/lists')->assertOk()->assertJson([
            'lists' => [],
            'pending_shares' => [[
                'list_id' => $this->list->string_id,
                'name' => 'Road trip',
                'owner' => ['id' => $this->owner->id, 'name' => $this->owner->name],
                'invited_via' => 'notification',
            ]],
        ]);
        $this->as($this->dana)->getJson($this->url('/items'))->assertStatus(403);
        $this->as($this->dana)->postJson($this->url('/items'), ['book_id' => $this->book->id, 'added_at' => 1])
            ->assertStatus(403);
    }

    public function testAcceptingAShareGivesAccessAndShowsTheListWithTheMemberRole(): void
    {
        $this->addBook();
        $this->addMember($this->dana, 'viewer', 'pending');

        $this->as($this->dana)->postJson($this->url('/accept'))->assertOk()
            ->assertJsonPath('list.role', 'viewer');

        $this->as($this->dana)->getJson($this->url('/items'))->assertOk()->assertJsonCount(1, 'items');
        $this->as($this->dana)->getJson('/api/v1/lists')->assertJson(['lists' => [[
            'id' => $this->list->string_id, 'role' => 'viewer', 'shared' => true, 'member_count' => 1,
        ]], 'pending_shares' => []]);
    }

    public function testDecliningAShareRemovesIt(): void
    {
        $this->addMember($this->dana, 'editor', 'pending');

        $this->as($this->dana)->postJson($this->url('/decline'))->assertOk();

        $this->assertDatabaseMissing('user_list_members', ['user_id' => $this->dana->id]);
        $this->assertSame(0, BlockedEntity::count());
    }

    public function testDecliningWithBlockBlocksTheSenderAndLaterSharesAreNotRecorded(): void
    {
        $this->addMember($this->dana, 'editor', 'pending');

        $this->as($this->dana)->postJson($this->url('/decline'), ['block' => true])->assertOk();

        $this->assertDatabaseHas('blocked_entities', [
            'user_id' => $this->dana->id,
            'entity_type' => BlockedEntity::TYPE_USER,
            'entity_ref_id' => $this->owner->id,
        ]);

        $other = $this->makeList($this->owner, 'Another');
        $this->as($this->owner)->postJson('/api/v1/lists/' . $other->string_id . '/shares', [
            'user_id' => $this->dana->id,
        ])->assertStatus(201);
        $this->assertDatabaseMissing('user_list_members', ['user_list_id' => $other->id]);
        $this->assertSame(0, UserNotification::where('user_id', $this->dana->id)->count());
    }

    public function testAcceptingWithoutAPendingShareIsRejected(): void
    {
        $this->as($this->dana)->postJson($this->url('/accept'))->assertStatus(403);

        $this->addMember($this->lee);
        $this->as($this->lee)->postJson($this->url('/accept'))->assertStatus(422);
    }

    public function testTheSameListCanBeSharedWithManyPeople(): void
    {
        $this->as($this->owner)->postJson($this->url('/shares'), ['user_id' => $this->dana->id])->assertStatus(201);
        $this->as($this->owner)->postJson($this->url('/shares'), ['user_id' => $this->lee->id, 'role' => 'viewer'])
            ->assertStatus(201)->assertJsonPath('member.role', 'viewer');

        $this->assertSame(2, UserListMember::where('user_list_id', $this->list->id)->count());
    }

    public function testSharingAgainWithTheSamePersonDoesNotDuplicate(): void
    {
        $this->as($this->owner)->postJson($this->url('/shares'), ['user_id' => $this->dana->id])->assertStatus(201);
        $this->as($this->owner)->postJson($this->url('/shares'), ['user_id' => $this->dana->id])->assertStatus(200);

        $this->assertSame(1, UserListMember::where('user_list_id', $this->list->id)->count());
        $this->assertSame(1, UserNotification::where('user_id', $this->dana->id)->count());
    }

    public function testShareStillCreatesPendingShareWhenTheRecipientTurnedNotificationsOff(): void
    {
        NotificationPreference::create(['user_id' => $this->dana->id, 'type' => 'list_share', 'delivery' => 'off']);

        $this->as($this->owner)->postJson($this->url('/shares'), ['user_id' => $this->dana->id])->assertStatus(201);

        $this->assertDatabaseHas('user_list_members', ['user_id' => $this->dana->id, 'status' => 'pending']);
        $this->assertSame(0, UserNotification::where('user_id', $this->dana->id)->count());
    }

    public function testOnlyTheOwnerCanShareAndNotWithSelfOrTheDefaultList(): void
    {
        $this->addMember($this->dana);

        $this->as($this->dana)->postJson($this->url('/shares'), ['user_id' => $this->lee->id])->assertStatus(403);
        $this->as($this->owner)->postJson($this->url('/shares'), ['user_id' => $this->owner->id])->assertStatus(422);

        $default = $this->makeList($this->owner, 'Read Queue', true);
        $this->as($this->owner)->postJson('/api/v1/lists/' . $default->string_id . '/shares', [
            'user_id' => $this->dana->id,
        ])->assertStatus(422);
    }

    public function testSharingWithAUserWhoBlockedTheOwnerIsSilentlyNotRecorded(): void
    {
        BlockedEntity::create([
            'user_id' => $this->dana->id, 'string_id' => (string) Str::uuid(),
            'entity_type' => BlockedEntity::TYPE_USER, 'entity_ref_id' => $this->owner->id,
            'entity_value' => (string) $this->owner->id, 'entity_label' => 'Owner', 'created_at' => 1,
        ]);

        $this->as($this->owner)->postJson($this->url('/shares'), ['user_id' => $this->dana->id])->assertStatus(201);

        $this->assertSame(0, UserListMember::count());
    }

    public function testViewerCanReadButNotChangeTheList(): void
    {
        $this->addBook();
        $this->addMember($this->lee, 'viewer');

        $this->as($this->lee)->getJson($this->url('/items'))->assertOk()->assertJsonCount(1, 'items');
        $this->as($this->lee)->postJson($this->url('/items'), [
            'book_id' => Book::factory()->create()->id, 'added_at' => 1,
        ])->assertStatus(403);
        $this->as($this->lee)->deleteJson($this->url('/items/' . $this->book->id))->assertStatus(403);
    }

    public function testEditorCanAddAndRemoveBooks(): void
    {
        $this->addMember($this->dana);

        $this->as($this->dana)->postJson($this->url('/items'), ['book_id' => $this->book->id, 'added_at' => 1])
            ->assertStatus(201);
        $this->as($this->dana)->deleteJson($this->url('/items/' . $this->book->id))->assertOk();

        $this->assertSame(0, UserListItem::count());
    }

    public function testAStrangerCannotSeeOrChangeTheList(): void
    {
        $this->as($this->lee)->getJson($this->url('/items'))->assertStatus(403);
        $this->as($this->lee)->patchJson($this->url(), ['name' => 'x'])->assertStatus(403);
        $this->as($this->lee)->getJson($this->url('/members'))->assertStatus(403);
        $this->as($this->lee)->getJson('/api/v1/lists')->assertJson(['lists' => [], 'pending_shares' => []]);
    }

    public function testOwnerCanChangeAMembersRoleAndOthersCannot(): void
    {
        $this->addMember($this->dana);
        $this->addMember($this->lee);

        $this->as($this->owner)->patchJson($this->url('/members/' . $this->dana->id), ['role' => 'viewer'])
            ->assertOk()->assertJsonPath('member.role', 'viewer');
        $this->as($this->lee)->patchJson($this->url('/members/' . $this->dana->id), ['role' => 'editor'])
            ->assertStatus(403);
        $this->as($this->owner)->patchJson($this->url('/members/' . $this->dana->id), ['role' => 'admin'])
            ->assertStatus(422);

        $this->as($this->dana)->postJson($this->url('/items'), ['book_id' => $this->book->id, 'added_at' => 1])
            ->assertStatus(403);
    }

    public function testMembersListShowsEveryoneToOwnerAndOnlyAcceptedToMembers(): void
    {
        $this->addMember($this->dana);
        $this->addMember($this->lee, 'viewer', 'pending');

        $ownerView = $this->as($this->owner)->getJson($this->url('/members'))->assertOk();
        $this->assertSame(
            [$this->owner->id, $this->dana->id, $this->lee->id],
            $ownerView->json('members.*.user_id'),
        );
        $this->assertSame(['owner', 'editor', 'viewer'], $ownerView->json('members.*.role'));

        $memberView = $this->as($this->dana)->getJson($this->url('/members'))->assertOk();
        $this->assertSame([$this->owner->id, $this->dana->id], $memberView->json('members.*.user_id'));
    }

    public function testMembersCanLeaveAndOwnerCanRemoveAnyone(): void
    {
        $this->addMember($this->dana);
        $this->addMember($this->lee);

        $this->as($this->dana)->deleteJson($this->url('/members/' . $this->lee->id))->assertStatus(403);
        $this->as($this->dana)->deleteJson($this->url('/members/' . $this->dana->id))->assertOk();
        $this->as($this->owner)->deleteJson($this->url('/members/' . $this->lee->id))->assertOk();

        $this->assertSame(0, UserListMember::count());
    }

    public function testDeletingAListRemovesItsMembersAndInvites(): void
    {
        $this->addMember($this->dana);
        $this->as($this->owner)->postJson($this->url('/invites'))->assertStatus(201);

        $this->as($this->owner)->deleteJson($this->url())->assertOk();

        $this->assertSame(0, UserListMember::count());
        $this->assertSame(0, UserListInvite::count());
    }

    public function testOwnerCreatesAShortCodeThatExpiresInSevenDays(): void
    {
        $response = $this->as($this->owner)->postJson($this->url('/invites'))->assertStatus(201);

        $code = $response->json('invite.code');
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{8}$/', $code);
        $this->assertSame('editor', $response->json('invite.role'));
        $this->assertSame(0, $response->json('invite.use_count'));
        $expiresAt = $response->json('invite.expires_at');
        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestampMs(), $expiresAt, 5000);
    }

    public function testOnlyTheOwnerCanManageCodesAndTheDefaultListHasNone(): void
    {
        $this->addMember($this->dana);

        $this->as($this->dana)->postJson($this->url('/invites'))->assertStatus(403);
        $this->as($this->dana)->getJson($this->url('/invites'))->assertStatus(403);

        $default = $this->makeList($this->owner, 'Read Queue', true);
        $this->as($this->owner)->postJson('/api/v1/lists/' . $default->string_id . '/invites')->assertStatus(422);
    }

    public function testAnyUserCanPreviewAListByCodeWithoutJoining(): void
    {
        $this->addBook();
        $this->addMember($this->dana);
        $code = $this->as($this->owner)->postJson($this->url('/invites'))->json('invite.code');

        $this->as($this->lee)->getJson('/api/v1/lists/join/' . $code)->assertOk()->assertJson(['list' => [
            'id' => $this->list->string_id,
            'name' => 'Road trip',
            'owner' => ['id' => $this->owner->id, 'name' => $this->owner->name],
            'book_count' => 1,
            'member_count' => 1,
        ]]);
        $this->assertSame(0, UserListMember::where('user_id', $this->lee->id)->count());
    }

    public function testRedeemingACodeCreatesAPendingShareWithTheCodeRoleAndViaQr(): void
    {
        $code = $this->as($this->owner)->postJson($this->url('/invites'), ['role' => 'viewer'])->json('invite.code');

        $this->as($this->lee)->postJson('/api/v1/lists/join/' . $code, ['via' => 'qr'])->assertStatus(201)
            ->assertJsonPath('status', 'pending');

        $this->assertDatabaseHas('user_list_members', [
            'user_id' => $this->lee->id, 'role' => 'viewer', 'status' => 'pending', 'invited_via' => 'qr',
        ]);
        $this->assertSame(1, UserListInvite::where('code', $code)->value('use_count'));
    }

    public function testOneCodeWorksForManyPeopleAndCodesAreCaseInsensitive(): void
    {
        $code = $this->as($this->owner)->postJson($this->url('/invites'))->json('invite.code');

        $this->as($this->dana)->postJson('/api/v1/lists/join/' . strtolower($code))->assertStatus(201);
        $this->as($this->lee)->postJson('/api/v1/lists/join/' . $code)->assertStatus(201);

        $this->assertSame(2, UserListMember::where('user_list_id', $this->list->id)->count());
        $this->assertSame(2, UserListInvite::where('code', $code)->value('use_count'));
    }

    public function testRedeemingTwiceOrAsMemberIsIdempotent(): void
    {
        $code = $this->as($this->owner)->postJson($this->url('/invites'))->json('invite.code');
        $this->addMember($this->lee);

        $this->as($this->dana)->postJson('/api/v1/lists/join/' . $code)->assertStatus(201);
        $this->as($this->dana)->postJson('/api/v1/lists/join/' . $code)->assertStatus(200)
            ->assertJsonPath('status', 'pending');
        $this->as($this->lee)->postJson('/api/v1/lists/join/' . $code)->assertStatus(200)
            ->assertJsonPath('status', 'member');

        $this->assertSame(2, UserListMember::where('user_list_id', $this->list->id)->count());
        $this->assertSame(1, UserListInvite::where('code', $code)->value('use_count'));
    }

    public function testOwnerCannotRedeemTheirOwnCode(): void
    {
        $code = $this->as($this->owner)->postJson($this->url('/invites'))->json('invite.code');

        $this->as($this->owner)->postJson('/api/v1/lists/join/' . $code)->assertStatus(422);
    }

    public function testRevokedExpiredAndUnknownCodesAreRefused(): void
    {
        $code = $this->as($this->owner)->postJson($this->url('/invites'))->json('invite.code');
        $this->as($this->owner)->deleteJson($this->url('/invites/' . $code))->assertOk();

        $this->as($this->lee)->postJson('/api/v1/lists/join/' . $code)->assertStatus(410);
        $this->as($this->lee)->getJson('/api/v1/lists/join/' . $code)->assertStatus(410);

        $expired = UserListInvite::create([
            'user_list_id' => $this->list->id, 'code' => 'EXPIRED2', 'role' => 'editor',
            'created_by' => $this->owner->id, 'expires_at' => now()->subMinute()->getTimestampMs(),
            'use_count' => 0, 'created_at' => 1,
        ]);
        $this->as($this->lee)->postJson('/api/v1/lists/join/' . $expired->code)->assertStatus(410);
        $this->as($this->lee)->postJson('/api/v1/lists/join/ZZZZZZZZ')->assertStatus(404);
        $this->assertSame(0, UserListMember::count());
    }

    public function testOwnerCanListCodesAndNotSeeRevokedOnes(): void
    {
        $live = $this->as($this->owner)->postJson($this->url('/invites'))->json('invite.code');
        $gone = $this->as($this->owner)->postJson($this->url('/invites'))->json('invite.code');
        $this->as($this->owner)->deleteJson($this->url('/invites/' . $gone))->assertOk();

        $codes = $this->as($this->owner)->getJson($this->url('/invites'))->assertOk()->json('invites.*.code');

        $this->assertSame([$live], $codes);
    }

    public function testCodeFromAUserWhoBlockedTheRedeemerIsRefused(): void
    {
        BlockedEntity::create([
            'user_id' => $this->owner->id, 'string_id' => (string) Str::uuid(),
            'entity_type' => BlockedEntity::TYPE_USER, 'entity_ref_id' => $this->lee->id,
            'entity_value' => (string) $this->lee->id, 'entity_label' => 'Lee', 'created_at' => 1,
        ]);
        $code = $this->as($this->owner)->postJson($this->url('/invites'))->json('invite.code');

        $this->as($this->lee)->postJson('/api/v1/lists/join/' . $code)->assertStatus(404);
        $this->assertSame(0, UserListMember::count());
    }

    public function testSharingEndpointsAreRefusedWhenCommunityFeaturesAreOff(): void
    {
        config(['community.enabled' => false]);

        $this->as($this->owner)->postJson($this->url('/shares'), ['user_id' => $this->dana->id])->assertStatus(403);
        $this->as($this->owner)->postJson($this->url('/invites'))->assertStatus(403);
    }

    public function testAnotherUsersListWithTheSameStringIdDoesNotHideTheSharedList(): void
    {
        UserList::create([
            'user_id' => $this->dana->id, 'string_id' => $this->list->string_id, 'name' => 'Collision',
            'is_default' => false, 'created_at' => 1, 'updated_at' => 1,
        ]);
        $this->addBook();
        $this->addMember($this->lee);

        $this->as($this->lee)->getJson($this->url('/items'))->assertOk()->assertJsonCount(1, 'items');
    }
}
