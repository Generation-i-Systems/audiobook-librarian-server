<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Mail\EmailOtpMail;
use App\Mail\WelcomeMail;
use App\Models\EmailOtp;
use App\Models\User;
use App\Models\UserTagFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class UserControllerOtpTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    public function test_edit_page_shows_send_login_email_and_qr_buttons_when_user_has_email(): void
    {
        $this->actingAs($this->admin());
        $target = User::factory()->create(['email' => 'edituser@example.com']);

        $response = $this->get('/admin/users/' . $target->id . '/edit');

        $response->assertOk();
        $response->assertSee('Send login email');
        $response->assertSee('Show QR code');
        $response->assertSee('login-qr-modal', false);
    }

    public function test_edit_page_displays_and_updates_admin_tag_filters(): void
    {
        $this->actingAs($this->admin());
        $target = User::factory()->create([
            'name' => 'Tag Target',
            'username' => 'tag-target',
            'email' => 'tag-target@example.com',
            'role' => 'user',
        ]);
        UserTagFilter::create([
            'user_id' => $target->id,
            'tag' => 'existing-required',
            'mode' => UserTagFilter::MODE_REQUIRE,
            'scope' => UserTagFilter::SCOPE_SYSTEM,
            'owner_key' => 'account:' . $target->id,
        ]);
        UserTagFilter::create([
            'user_id' => $target->id,
            'tag' => 'personal-tag',
            'mode' => UserTagFilter::MODE_BAN,
            'scope' => UserTagFilter::SCOPE_USER,
            'owner_key' => 'user:' . $target->id,
        ]);

        $this->get('/admin/users/' . $target->id . '/edit')
            ->assertOk()
            ->assertSee('Required Tags')
            ->assertSee('Ignored Tags')
            ->assertSee('existing-required');

        $response = $this->put('/admin/users/' . $target->id, [
            'name' => 'Tag Target',
            'username' => 'tag-target',
            'email' => 'tag-target@example.com',
            'role' => 'user',
            'required_tags' => 'cozy, short',
            'ignored_tags' => 'spoilers, gore',
        ]);

        $response->assertRedirect(route('admin.users.index'));
        $this->assertDatabaseHas('user_tag_filters', [
            'user_id' => $target->id,
            'tag' => 'cozy',
            'mode' => UserTagFilter::MODE_REQUIRE,
            'scope' => UserTagFilter::SCOPE_SYSTEM,
            'owner_key' => 'account:' . $target->id,
        ]);
        $this->assertDatabaseHas('user_tag_filters', [
            'user_id' => $target->id,
            'tag' => 'gore',
            'mode' => UserTagFilter::MODE_BAN,
            'scope' => UserTagFilter::SCOPE_SYSTEM,
            'owner_key' => 'account:' . $target->id,
        ]);
        $this->assertDatabaseMissing('user_tag_filters', [
            'user_id' => $target->id,
            'tag' => 'existing-required',
        ]);
        $this->assertDatabaseHas('user_tag_filters', [
            'user_id' => $target->id,
            'tag' => 'personal-tag',
            'mode' => UserTagFilter::MODE_BAN,
            'scope' => UserTagFilter::SCOPE_USER,
            'owner_key' => 'user:' . $target->id,
        ]);
    }

    public function test_user_edit_rejects_tag_that_is_both_required_and_ignored(): void
    {
        $this->actingAs($this->admin());
        $target = User::factory()->create();

        $response = $this->from('/admin/users/' . $target->id . '/edit')
            ->put('/admin/users/' . $target->id, [
                'name' => $target->name,
                'username' => $target->username,
                'email' => $target->email,
                'role' => $target->role,
                'required_tags' => 'mature',
                'ignored_tags' => 'mature',
            ]);

        $response->assertRedirect('/admin/users/' . $target->id . '/edit');
        $response->assertSessionHasErrors('ignored_tags');
        $this->assertDatabaseMissing('user_tag_filters', ['user_id' => $target->id]);
    }

    public function test_send_otp_route_delegates_and_flashes_success(): void
    {
        Mail::fake();
        $this->actingAs($this->admin());
        $target = User::factory()->create(['email' => 'weblogin@example.com']);

        $response = $this->post('/admin/users/' . $target->id . '/send-otp');

        $response->assertRedirect();
        $response->assertSessionHas('success');

        Mail::assertSent(EmailOtpMail::class, function (EmailOtpMail $mail) {
            return $mail->hasTo('weblogin@example.com');
        });
    }

    public function test_login_qr_route_returns_json_url(): void
    {
        $this->actingAs($this->admin());
        $target = User::factory()->create(['email' => 'webqr@example.com', 'username' => 'webqruser']);

        $response = $this->postJson('/admin/users/' . $target->id . '/login-qr');

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'url',
            'server_name',
            'api_url',
            'username',
            'email',
            'code',
            'token',
            'expires_in_seconds',
        ]);

        $token = basename((string) parse_url($response->json('url'), PHP_URL_PATH));
        $this->assertSame($token, $response->json('token'));
        $this->assertTrue(
            EmailOtp::where('magic_token_hash', hash('sha256', $token))->exists()
        );

        $query = [];
        parse_str((string) parse_url($response->json('url'), PHP_URL_QUERY), $query);
        $this->assertSame('webqruser', $query['username'] ?? null);
        $this->assertSame($response->json('code'), $query['otp'] ?? null);
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $response->json('code'));
    }

    public function test_login_qr_url_can_be_redeemed_via_otp_verify(): void
    {
        $this->actingAs($this->admin());
        $target = User::factory()->create(['email' => 'redeem@example.com', 'username' => 'redeemuser']);

        $qr = $this->postJson('/admin/users/' . $target->id . '/login-qr')->assertStatus(200);
        $token = (string) $qr->json('token');

        $verify = $this->postJson('/api/v1/auth/otp/verify', ['token' => $token]);

        $verify->assertStatus(200);
        $verify->assertJsonPath('username', 'redeemuser');
        $this->assertNotEmpty($verify->json('authToken'));
    }

    public function test_login_qr_url_with_username_and_code_serves_the_magic_landing_page(): void
    {
        $this->actingAs($this->admin());
        $target = User::factory()->create(['email' => 'landing@example.com', 'username' => 'landinguser']);

        $url = (string) $this->postJson('/admin/users/' . $target->id . '/login-qr')->json('url');

        $path = (string) parse_url($url, PHP_URL_PATH) . '?' . (string) parse_url($url, PHP_URL_QUERY);
        $this->get($path)
            ->assertOk()
            ->assertSee('ablibrarian://auth/magic', false);
    }

    public function test_admin_routes_require_admin_role(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        $this->actingAs($user);

        $this->post('/admin/users/' . $user->id . '/send-otp')->assertStatus(403);
        $this->postJson('/admin/users/' . $user->id . '/login-qr')->assertStatus(403);
    }

    public function test_create_user_defaults_to_sending_welcome_email_without_a_password(): void
    {
        Mail::fake();
        $this->actingAs($this->admin());

        $response = $this->post('/admin/users', [
            'name' => 'New Guy',
            'username' => 'newguy',
            'email' => 'newguy@example.com',
            'role' => 'library-user',
        ]);

        $response->assertRedirect(route('admin.users.index'));
        $this->assertDatabaseHas('users', ['email' => 'newguy@example.com', 'must_change_password' => true]);

        Mail::assertSent(WelcomeMail::class, function (WelcomeMail $mail) {
            return $mail->hasTo('newguy@example.com');
        });
        Mail::assertNotSent(EmailOtpMail::class);
    }

    public function test_create_user_requires_password_when_otp_email_unchecked(): void
    {
        $this->actingAs($this->admin());

        $response = $this->post('/admin/users', [
            'name' => 'Password User',
            'username' => 'pwuser',
            'email' => 'pwuser@example.com',
            'role' => 'library-user',
            'send_otp_email' => '0',
        ]);

        $response->assertSessionHasErrors('password');
        $this->assertDatabaseMissing('users', ['email' => 'pwuser@example.com']);
    }

    public function test_create_user_with_password_and_otp_unchecked_skips_email(): void
    {
        Mail::fake();
        $this->actingAs($this->admin());

        $response = $this->post('/admin/users', [
            'name' => 'Password User',
            'username' => 'pwuser2',
            'email' => 'pwuser2@example.com',
            'role' => 'library-user',
            'send_otp_email' => '0',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertRedirect(route('admin.users.index'));
        $this->assertDatabaseHas('users', ['email' => 'pwuser2@example.com', 'must_change_password' => false]);
        Mail::assertNothingSent();
    }

    public function test_create_user_saves_system_tag_filters_and_admin_notes(): void
    {
        Mail::fake();
        $this->actingAs($this->admin());
        $notes = 'Cousin of the family; ask before granting more access.';

        $this->post('/admin/users', [
            'name' => 'Filtered Guy',
            'username' => 'filteredguy',
            'email' => 'filteredguy@example.com',
            'role' => 'library-user',
            'required_tags' => 'cozy, short',
            'ignored_tags' => 'gore',
            'admin_notes' => $notes,
        ])->assertRedirect(route('admin.users.index'));

        $created = User::where('email', 'filteredguy@example.com')->firstOrFail();
        $systemFilters = UserTagFilter::where('owner_key', 'account:' . $created->id)
            ->orderBy('tag')
            ->get(['tag', 'mode', 'scope'])
            ->toArray();

        $this->assertEquals([
            ['tag' => 'cozy', 'mode' => UserTagFilter::MODE_REQUIRE, 'scope' => UserTagFilter::SCOPE_SYSTEM],
            ['tag' => 'gore', 'mode' => UserTagFilter::MODE_BAN, 'scope' => UserTagFilter::SCOPE_SYSTEM],
            ['tag' => 'short', 'mode' => UserTagFilter::MODE_REQUIRE, 'scope' => UserTagFilter::SCOPE_SYSTEM],
        ], $systemFilters);
        $this->assertSame($notes, $created->admin_notes);
    }

    public function test_create_user_rejects_tag_that_is_both_required_and_ignored(): void
    {
        $this->actingAs($this->admin());

        $this->post('/admin/users', [
            'name' => 'Conflict Guy',
            'username' => 'conflictguy',
            'email' => 'conflictguy@example.com',
            'role' => 'library-user',
            'required_tags' => 'cozy',
            'ignored_tags' => 'cozy',
        ])->assertSessionHasErrors('ignored_tags');

        $this->assertDatabaseMissing('users', ['email' => 'conflictguy@example.com']);
    }

    public function test_create_page_shows_tag_filter_and_notes_fields(): void
    {
        $this->actingAs($this->admin());

        $this->get('/admin/users/create')
            ->assertOk()
            ->assertSee('name="required_tags"', false)
            ->assertSee('name="ignored_tags"', false)
            ->assertSee('name="admin_notes"', false);
    }

    public function test_edit_page_shows_and_updates_admin_notes_without_exposing_them_in_serialization(): void
    {
        $this->actingAs($this->admin());
        $target = User::factory()->create(['role' => 'user', 'admin_notes' => 'Original note']);

        $this->get('/admin/users/' . $target->id . '/edit')->assertOk()->assertSee('Original note');

        $this->put('/admin/users/' . $target->id, [
            'name' => $target->name,
            'username' => $target->username,
            'email' => $target->email,
            'role' => 'user',
            'admin_notes' => 'Updated note',
        ])->assertRedirect(route('admin.users.index'));

        $fresh = $target->fresh();
        $this->assertSame('Updated note', $fresh->admin_notes);
        $this->assertArrayNotHasKey('admin_notes', $fresh->toArray());
    }
}
