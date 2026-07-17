<?php

namespace Tests\Feature\Api\V1;

use App\Models\City;
use App\Models\ChildProfile;
use App\Models\ParentRequest;
use App\Models\OrganizerGrant;
use App\Models\Province;
use App\Models\Region;
use App\Models\Tournament;
use App\Models\TournamentRequest;
use App\Models\User;
use App\Models\UserAddress;
use Database\Seeders\RbacSeeder;
use Illuminate\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    private function frontendOrigin(): string
    {
        return (string) config('app.frontend_url', 'http://localhost:5173');
    }

    public function test_can_register_and_receives_verification_notification(): void
    {
        Notification::fake();
        [$region, $province, $city] = $this->createLocationHierarchy();

        $response = $this->postJson('/api/v1/auth/register', [
            'first_name' => 'New',
            'last_name' => 'Player',
            'gender' => 'do_not_specify',
            'birthday' => '2012-03-22',
            'blader_name' => 'newplayer',
            'email' => 'newplayer@example.com',
            'region_id' => $region->id,
            'province_id' => $province->id,
            'city_id' => $city->id,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertCreated()
            ->assertJsonPath('user.email', 'newplayer@example.com')
            ->assertJsonPath('user.first_name', 'New')
            ->assertJsonPath('user.last_name', 'Player')
            ->assertJsonPath('user.gender', 'do_not_specify')
            ->assertJsonPath('user.birthday', '2012-03-22')
            ->assertJsonPath('user.roles', ['player'])
            ->assertJsonPath('user.address.city_id', $city->id)
            ->assertJsonPath('user.email_verified_at', null);

        $user = User::query()->where('email', 'newplayer@example.com')->firstOrFail();
        $this->assertTrue($user->hasRole('player'));
        $this->assertFalse($user->hasRole('parent'));
        $this->assertDatabaseHas('user_addresses', [
            'user_id' => $user->id,
            'region_id' => $region->id,
            'province_id' => $province->id,
            'city_id' => $city->id,
        ]);

        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_unverified_user_cannot_login(): void
    {
        $password = 'password123';
        $user = User::factory()->unverified()->create([
            'email' => 'pending@example.com',
            'blader_name' => 'pending-player',
            'password' => bcrypt($password),
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'login' => $user->email,
            'password' => $password,
            'device_name' => 'test-suite',
        ]);

        $response->assertForbidden()
            ->assertJsonPath('verification_required', true);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_register_requires_manual_location_fields(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'first_name' => 'No',
            'last_name' => 'Location',
            'gender' => 'male',
            'birthday' => '2011-04-10',
            'blader_name' => 'no-location-user',
            'email' => 'noloc@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['region_id', 'province_id', 'city_id']);
    }

    public function test_verified_user_can_login_with_username(): void
    {
        $password = 'password123';
        $user = User::factory()->create([
            'email' => 'verified@example.com',
            'blader_name' => 'verified-player',
            'password' => bcrypt($password),
            'email_verified_at' => now(),
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'login' => $user->blader_name,
            'password' => $password,
            'device_name' => 'test-suite',
        ]);

        $response->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.capabilities.can_request_organizer', true)
            ->assertJsonPath('user.capabilities.can_access_admin_panel', false)
            ->assertJsonPath('user.capabilities.can_access_member_surface', true)
            ->assertJsonPath('user.capabilities.can_create_tournament', false)
            ->assertJsonStructure([
                'user' => [
                    'id',
                    'blader_name',
                    'first_name',
                    'last_name',
                    'gender',
                    'email',
                    'email_verified_at',
                    'capabilities' => [
                        'can_access_admin_panel',
                        'can_access_member_surface',
                        'can_create_tournament',
                        'can_request_organizer',
                        'has_pending_organizer_request',
                    ],
                ],
            ]);
    }

    public function test_verified_user_can_login_with_legacy_email_payload_key(): void
    {
        $password = 'password123';
        $user = User::factory()->create([
            'email' => 'legacy@example.com',
            'blader_name' => 'legacy-player',
            'password' => bcrypt($password),
            'email_verified_at' => now(),
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => $password,
            'device_name' => 'legacy-client',
        ]);

        $response->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_login_defaults_to_account_profile_even_when_active_profile_header_is_sent(): void
    {
        $password = 'password123';
        $user = User::factory()->create([
            'email' => 'parent-login@example.com',
            'blader_name' => 'parent-login-player',
            'password' => bcrypt($password),
            'email_verified_at' => now(),
        ]);

        $childProfile = ChildProfile::factory()->create([
            'parent_user_id' => $user->id,
            'blader_name' => 'child-login-player',
        ]);

        $response = $this
            ->withHeader('X-Active-Player-Profile', '999999')
            ->postJson('/api/v1/auth/login', [
                'login' => $user->email,
                'password' => $password,
                'device_name' => 'test-suite',
            ]);

        $response->assertOk()
            ->assertJsonPath('account.id', $user->id)
            ->assertJsonPath('active_profile.kind', 'account')
            ->assertJsonPath('active_profile.user_id', $user->id)
            ->assertJsonPath('profiles.0.kind', 'account');

        $profileKinds = array_map(
            static fn (array $profile): ?string => $profile['kind'] ?? null,
            $response->json('profiles', []),
        );

        $this->assertContains('child', $profileKinds);
        $this->assertSame('child-login-player', $childProfile->blader_name);
    }

    public function test_auth_session_returns_guest_payload_without_cookie_session(): void
    {
        $this
            ->withHeader('Origin', $this->frontendOrigin())
            ->getJson('/api/v1/auth/session')
            ->assertOk()
            ->assertJsonPath('authenticated', false)
            ->assertJsonPath('account', null)
            ->assertJsonPath('active_profile', null)
            ->assertJsonPath('user', null)
            ->assertJsonPath('profiles', []);
    }

    public function test_frontend_login_establishes_cookie_session_for_follow_up_profile_requests(): void
    {
        $password = 'password123';
        $user = User::factory()->create([
            'email' => 'session-user@example.com',
            'blader_name' => 'session-player',
            'password' => bcrypt($password),
            'email_verified_at' => now(),
        ]);

        $loginResponse = $this
            ->withHeader('Origin', $this->frontendOrigin())
            ->postJson('/api/v1/auth/login', [
                'login' => $user->email,
                'password' => $password,
            ]);

        $loginResponse->assertOk()
            ->assertJsonMissingPath('access_token')
            ->assertJsonMissingPath('token_type')
            ->assertJsonPath('user.id', $user->id);

        $this
            ->withHeader('Origin', $this->frontendOrigin())
            ->getJson('/api/v1/auth/profile')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);

        $this
            ->withHeader('Origin', $this->frontendOrigin())
            ->getJson('/api/v1/auth/session')
            ->assertOk()
            ->assertJsonPath('authenticated', true)
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('account.id', $user->id);
    }

    public function test_frontend_logout_invalidates_cookie_session(): void
    {
        config()->set('session.driver', 'file');
        $this->app['session']->setDefaultDriver('file');
        $this->app['session']->forgetDrivers();

        $password = 'password123';
        $user = User::factory()->create([
            'email' => 'session-logout@example.com',
            'blader_name' => 'session-logout-player',
            'password' => bcrypt($password),
            'email_verified_at' => now(),
        ]);

        $sessionCookieName = (string) config('session.cookie');

        $loginResponse = $this
            ->withHeader('Origin', $this->frontendOrigin())
            ->postJson('/api/v1/auth/login', [
                'login' => $user->email,
                'password' => $password,
            ]);

        $loginResponse->assertOk();

        $authenticatedSessionId = $this->app['session.store']->getId();
        $this->assertNotSame('', $authenticatedSessionId, 'Expected login request to establish a session id.');

        $this
            ->withHeader('Origin', $this->frontendOrigin())
            ->withCookie($sessionCookieName, $authenticatedSessionId)
            ->getJson('/api/v1/auth/profile')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);

        $logoutResponse = $this
            ->withHeader('Origin', $this->frontendOrigin())
            ->withCookie($sessionCookieName, $authenticatedSessionId)
            ->postJson('/api/v1/auth/logout');

        $logoutResponse
            ->assertOk()
            ->assertJsonPath('message', 'Logged out successfully.');

        $this->refreshApplication();
        config()->set('session.driver', 'file');
        $this->app['session']->setDefaultDriver('file');
        $this->app['session']->forgetDrivers();

        $this
            ->withHeader('Origin', $this->frontendOrigin())
            ->withCookie($sessionCookieName, $authenticatedSessionId)
            ->getJson('/api/v1/auth/profile')
            ->assertUnauthorized();

        $this
            ->withHeader('Origin', $this->frontendOrigin())
            ->withCookie($sessionCookieName, $authenticatedSessionId)
            ->getJson('/api/v1/auth/session')
            ->assertOk()
            ->assertJsonPath('authenticated', false)
            ->assertJsonPath('user', null);
    }

    public function test_resend_verification_uses_generic_message_and_only_notifies_unverified_users(): void
    {
        Notification::fake();
        $verified = User::factory()->create([
            'email' => 'verified-resend@example.com',
            'email_verified_at' => now(),
        ]);
        $unverified = User::factory()->unverified()->create([
            'email' => 'pending-resend@example.com',
        ]);

        $missingResponse = $this->postJson('/api/v1/auth/resend-verification', [
            'email' => 'missing@example.com',
        ]);
        $verifiedResponse = $this->postJson('/api/v1/auth/resend-verification', [
            'email' => $verified->email,
        ]);
        $unverifiedResponse = $this->postJson('/api/v1/auth/resend-verification', [
            'email' => $unverified->email,
        ]);

        $expectedMessage = 'If an unverified account exists for this email address, a verification email has been sent.';

        $missingResponse->assertOk()
            ->assertJsonPath('message', $expectedMessage);
        $verifiedResponse->assertOk()
            ->assertJsonPath('message', $expectedMessage);
        $unverifiedResponse->assertOk()
            ->assertJsonPath('message', $expectedMessage);

        Notification::assertSentTo($unverified, VerifyEmail::class);
        Notification::assertNotSentTo($verified, VerifyEmail::class);
    }

    public function test_forgot_password_returns_generic_message_for_existing_and_missing_emails(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'forgot-password@example.com',
            'email_verified_at' => now(),
        ]);

        $existingResponse = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $user->email,
        ]);
        $missingResponse = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'not-found@example.com',
        ]);

        $expectedMessage = 'If an account exists for this email address, a password reset link has been sent.';

        $existingResponse->assertOk()
            ->assertJsonPath('message', $expectedMessage);
        $missingResponse->assertOk()
            ->assertJsonPath('message', $expectedMessage);

        Notification::assertSentTo($user, ResetPasswordNotification::class);
    }

    public function test_forgot_password_notification_links_to_frontend_reset_route(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'reset-link@example.com',
            'email_verified_at' => now(),
        ]);

        $response = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $user->email,
        ]);

        $response->assertOk()
            ->assertJsonPath('message', 'If an account exists for this email address, a password reset link has been sent.');

        Notification::assertSentTo(
            $user,
            ResetPasswordNotification::class,
            function (ResetPasswordNotification $notification) use ($user): bool {
                $mailMessage = $notification->toMail($user);
                $actionUrl = (string) $mailMessage->actionUrl;
                $expectedBaseUrl = rtrim($this->frontendOrigin(), '/');

                $this->assertStringStartsWith($expectedBaseUrl.'/reset-password?', $actionUrl);

                $parsedUrl = parse_url($actionUrl);
                $this->assertSame('/reset-password', $parsedUrl['path'] ?? null);

                parse_str($parsedUrl['query'] ?? '', $query);

                $this->assertSame($user->email, $query['email'] ?? null);
                $this->assertNotSame('', trim((string) ($query['token'] ?? '')));

                return true;
            }
        );
    }

    public function test_forgot_password_notification_uses_bleyd_branded_mail_copy(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'reset-branding@example.com',
            'email_verified_at' => now(),
        ]);

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $user->email,
        ])->assertOk();

        Notification::assertSentTo(
            $user,
            ResetPasswordNotification::class,
            function (ResetPasswordNotification $notification) use ($user): bool {
                $mailMessage = $notification->toMail($user);

                $this->assertSame('Reset your Bleyd password', $mailMessage->subject);
                $this->assertSame('Reset your Bleyd password', $mailMessage->greeting);
                $this->assertSame('Reset Password', $mailMessage->actionText);
                $this->assertSame('Regards, Bleyd PH', $mailMessage->salutation);

                return true;
            }
        );
    }

    public function test_reset_password_updates_credentials_with_valid_token(): void
    {
        $user = User::factory()->create([
            'email' => 'reset-password@example.com',
            'password' => 'password123',
        ]);

        $token = Password::broker()->createToken($user);

        $response = $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'new-password123',
            'password_confirmation' => 'new-password123',
        ]);

        $response->assertOk()
            ->assertJsonPath('message', 'Password reset successful. You can now sign in.');

        $this->assertTrue(Hash::check('new-password123', (string) $user->fresh()?->password));
    }

    public function test_reset_password_rejects_invalid_token(): void
    {
        $user = User::factory()->create([
            'email' => 'invalid-reset@example.com',
        ]);

        $response = $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email,
            'token' => 'invalid-token',
            'password' => 'new-password123',
            'password_confirmation' => 'new-password123',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_verification_link_marks_email_as_verified(): void
    {
        $user = User::factory()->unverified()->create([
            'email' => 'verifyme@example.com',
        ]);

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->getEmailForVerification()),
            ]
        );

        $response = $this->getJson($verificationUrl);

        $response->assertOk()
            ->assertJsonPath('message', 'Email verified successfully.');

        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_unverified_user_is_blocked_on_verified_protected_routes(): void
    {
        $organizer = User::factory()->create();
        $unverifiedPlayer = User::factory()->unverified()->create();

        $tournament = Tournament::query()->create([
            'organizer_user_id' => $organizer->id,
            'title' => 'Verified Gate Cup',
            'status' => 'registration_open',
        ]);

        Sanctum::actingAs($unverifiedPlayer);

        $response = $this->postJson("/api/v1/tournaments/{$tournament->id}/players", []);

        $response->assertForbidden()
            ->assertJsonPath('message', 'Your email address is not verified.');
    }

    public function test_can_register_with_optional_profile_image(): void
    {
        Notification::fake();
        Storage::fake('public');
        [$region, $province, $city] = $this->createLocationHierarchy();

        $response = $this->post('/api/v1/auth/register', [
            'first_name' => 'Image',
            'last_name' => 'Player',
            'gender' => 'female',
            'birthday' => '2010-08-14',
            'blader_name' => 'image-player',
            'email' => 'imageplayer@example.com',
            'region_id' => $region->id,
            'province_id' => $province->id,
            'city_id' => $city->id,
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'profile_image' => UploadedFile::fake()->image('avatar.jpg'),
        ], [
            'Accept' => 'application/json',
        ]);

        $response->assertCreated()
            ->assertJsonPath('user.blader_name', 'image-player');

        $user = User::query()->where('email', 'imageplayer@example.com')->firstOrFail();
        $this->assertNotNull($user->profile_image_path);
        $this->assertStringContainsString('/storage/profile-images/', (string) $response->json('user.profile_image_url'));
        Storage::disk('public')->assertExists((string) $user->profile_image_path);
    }

    public function test_profile_payload_degrades_safely_when_child_profiles_table_is_missing(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);

        Schema::dropIfExists('child_profiles');
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/auth/profile');

        $response->assertOk()
            ->assertJsonPath('user.capabilities.is_parent', false)
            ->assertJsonPath('user.capabilities.can_view_children', false)
            ->assertJsonPath('user.capabilities.can_request_parent', true)
            ->assertJsonPath('user.capabilities.can_request_additional_child_slot', false)
            ->assertJsonPath('user.capabilities.has_pending_additional_child_slot_request', false)
            ->assertJsonPath('user.capabilities.child_profile_slot_limit', 0)
            ->assertJsonPath('user.children_count', null);
    }

    public function test_profile_payload_stays_safe_when_schema_check_is_stale_for_child_profiles(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);

        Schema::dropIfExists('child_profiles');
        Schema::shouldReceive('hasTable')
            ->with('child_profiles')
            ->andReturn(true);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/auth/profile');

        $response->assertOk()
            ->assertJsonPath('user.capabilities.is_parent', false)
            ->assertJsonPath('user.capabilities.can_view_children', false)
            ->assertJsonPath('user.capabilities.can_request_parent', true)
            ->assertJsonPath('user.capabilities.can_request_additional_child_slot', false)
            ->assertJsonPath('user.capabilities.has_pending_additional_child_slot_request', false)
            ->assertJsonPath('user.capabilities.child_profile_slot_limit', 0)
            ->assertJsonPath('user.children_count', null);
    }

    public function test_parent_profile_payload_reports_managed_children_count(): void
    {
        $this->seed(RbacSeeder::class);

        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);
        $user->assignRole(['player', 'parent']);

        ChildProfile::factory()->count(2)->create([
            'parent_user_id' => $user->id,
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/auth/profile');

        $response->assertOk()
            ->assertJsonPath('user.capabilities.is_parent', true)
            ->assertJsonPath('user.capabilities.can_view_children', true)
            ->assertJsonPath('user.capabilities.can_request_additional_child_slot', true)
            ->assertJsonPath('user.capabilities.has_pending_additional_child_slot_request', false)
            ->assertJsonPath('user.capabilities.child_profile_slot_limit', 1)
            ->assertJsonPath('user.children_count', 2);
    }

    public function test_verified_user_can_view_profile_settings_payload(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);
        [$region, $province, $city] = $this->createLocationHierarchy();
        UserAddress::query()->create([
            'user_id' => $user->id,
            'region_id' => $region->id,
            'province_id' => $province->id,
            'city_id' => $city->id,
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/auth/profile');

        $response->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.address.city_id', $city->id)
            ->assertJsonPath('user.profile_image_url', null)
            ->assertJsonPath('user.birthday', null)
            ->assertJsonPath('user.capabilities.can_request_organizer', true)
            ->assertJsonPath('user.capabilities.has_pending_organizer_request', false)
            ->assertJsonPath('user.capabilities.can_request_parent', true)
            ->assertJsonPath('user.capabilities.has_pending_parent_request', false)
            ->assertJsonPath('user.capabilities.can_request_additional_child_slot', false)
            ->assertJsonPath('user.capabilities.has_pending_additional_child_slot_request', false)
            ->assertJsonPath('user.capabilities.child_profile_slot_limit', 0);
    }

    public function test_profile_capabilities_reflect_pending_organizer_request(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);

        TournamentRequest::query()->create([
            'requester_user_id' => $user->id,
            'status' => 'for_verification',
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/auth/profile');

        $response->assertOk()
            ->assertJsonPath('user.capabilities.can_request_organizer', false)
            ->assertJsonPath('user.capabilities.has_pending_organizer_request', true);
    }

    public function test_profile_capabilities_reflect_pending_parent_request(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);

        ParentRequest::query()->create([
            'requester_user_id' => $user->id,
            'status' => 'for_verification',
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/auth/profile');

        $response->assertOk()
            ->assertJsonPath('user.capabilities.can_request_parent', false)
            ->assertJsonPath('user.capabilities.has_pending_parent_request', true)
            ->assertJsonPath('user.capabilities.pending_parent_request_id', 1);
    }

    public function test_profile_capabilities_reflect_pending_additional_child_slot_request(): void
    {
        $this->seed(RbacSeeder::class);

        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);
        $user->assignRole(['player', 'parent']);

        ChildProfile::factory()->create([
            'parent_user_id' => $user->id,
        ]);

        ParentRequest::query()->create([
            'requester_user_id' => $user->id,
            'request_type' => ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT,
            'requested_additional_slots' => 1,
            'status' => ParentRequest::STATUS_FOR_VERIFICATION,
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/auth/profile');

        $response->assertOk()
            ->assertJsonPath('user.capabilities.can_request_additional_child_slot', false)
            ->assertJsonPath('user.capabilities.has_pending_additional_child_slot_request', true)
            ->assertJsonPath('user.capabilities.pending_additional_child_slot_request_id', 1)
            ->assertJsonPath('user.capabilities.child_profile_slot_limit', 1)
            ->assertJsonPath('user.children_count', 1);
    }

    public function test_profile_capabilities_reflect_approved_additional_child_slot_request(): void
    {
        $this->seed(RbacSeeder::class);

        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);
        $user->assignRole(['player', 'parent']);

        ChildProfile::factory()->create([
            'parent_user_id' => $user->id,
        ]);

        ParentRequest::query()->create([
            'requester_user_id' => $user->id,
            'request_type' => ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT,
            'requested_additional_slots' => 1,
            'status' => ParentRequest::STATUS_APPROVED,
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/auth/profile');

        $response->assertOk()
            ->assertJsonPath('user.capabilities.can_request_additional_child_slot', false)
            ->assertJsonPath('user.capabilities.has_pending_additional_child_slot_request', false)
            ->assertJsonPath('user.capabilities.child_profile_slot_limit', 2)
            ->assertJsonPath('user.children_count', 1);
    }

    public function test_moderator_profile_can_review_parent_requests(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);

        Role::findOrCreate('moderator', 'sanctum');
        $user->assignRole('moderator');

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/auth/profile');

        $response->assertOk()
            ->assertJsonPath('user.capabilities.can_review_parent_requests', true)
            ->assertJsonPath('user.capabilities.can_request_parent', false);
    }

    public function test_admin_capabilities_cannot_create_tournament(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);

        Role::findOrCreate('admin', 'sanctum');
        Role::findOrCreate('organizer', 'sanctum');
        $user->assignRole('admin');
        $user->assignRole('organizer');

        OrganizerGrant::query()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'valid_until' => now()->addDays(365)->toDateString(),
            'last_renewed_at' => now(),
            'free_tournament_creations_remaining' => 5,
        ]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/auth/profile');

        $response->assertOk()
            ->assertJsonPath('user.capabilities.can_access_admin_panel', true)
            ->assertJsonPath('user.capabilities.can_access_member_surface', false)
            ->assertJsonPath('user.capabilities.can_create_tournament', false)
            ->assertJsonPath('user.capabilities.free_tournament_creations_remaining', 5);
    }

    public function test_organizer_capabilities_require_active_organizer_grant(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);

        Role::findOrCreate('organizer', 'sanctum');
        $user->assignRole('organizer');

        Sanctum::actingAs($user);

        $withoutGrant = $this->getJson('/api/v1/auth/profile');
        $withoutGrant->assertOk()
            ->assertJsonPath('user.capabilities.can_create_tournament', false);

        OrganizerGrant::query()->create([
            'user_id' => $user->id,
            'status' => 'active',
            'valid_until' => now()->addDays(365)->toDateString(),
            'last_renewed_at' => now(),
            'free_tournament_creations_remaining' => 5,
        ]);

        $withGrant = $this->getJson('/api/v1/auth/profile');
        $withGrant->assertOk()
            ->assertJsonPath('user.capabilities.can_create_tournament', true)
            ->assertJsonPath('user.capabilities.free_tournament_creations_remaining', 5)
            ->assertJsonPath('user.capabilities.tournament_creation_fee_bz', 25);
    }

    public function test_verified_user_can_update_profile_fields_location_and_image(): void
    {
        Storage::fake('public');
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'profile_image_path' => "profile-images/999/old-avatar.jpg",
        ]);
        Storage::disk('public')->put((string) $user->profile_image_path, 'old-image');

        [$regionA, $provinceA, $cityA] = $this->createLocationHierarchy('Region A', 'Province A', 'City A');
        [$regionB, $provinceB, $cityB] = $this->createLocationHierarchy('Region B', 'Province B', 'City B');

        UserAddress::query()->create([
            'user_id' => $user->id,
            'region_id' => $regionA->id,
            'province_id' => $provinceA->id,
            'city_id' => $cityA->id,
        ]);

        Sanctum::actingAs($user);

        $response = $this->post('/api/v1/auth/profile', [
            '_method' => 'PATCH',
            'first_name' => 'Updated',
            'last_name' => 'Player',
            'gender' => 'male',
            'birthday' => '2013-07-09',
            'region_id' => $regionB->id,
            'province_id' => $provinceB->id,
            'city_id' => $cityB->id,
            'profile_image' => UploadedFile::fake()->image('new-avatar.png'),
        ], [
            'Accept' => 'application/json',
        ]);

        $response->assertOk()
            ->assertJsonPath('user.first_name', 'Updated')
            ->assertJsonPath('user.last_name', 'Player')
            ->assertJsonPath('user.gender', 'male')
            ->assertJsonPath('user.birthday', '2013-07-09')
            ->assertJsonPath('user.address.city_id', $cityB->id);

        $user->refresh();
        $this->assertNotNull($user->profile_image_path);
        $this->assertNotSame("profile-images/999/old-avatar.jpg", $user->profile_image_path);
        Storage::disk('public')->assertMissing("profile-images/999/old-avatar.jpg");
        Storage::disk('public')->assertExists((string) $user->profile_image_path);

        $this->assertDatabaseHas('user_addresses', [
            'user_id' => $user->id,
            'region_id' => $regionB->id,
            'province_id' => $provinceB->id,
            'city_id' => $cityB->id,
        ]);
    }

    public function test_verified_user_can_set_birthday_from_profile_update_when_currently_null(): void
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'birthday' => null,
        ]);

        Sanctum::actingAs($user);

        $response = $this->patchJson('/api/v1/auth/profile', [
            'birthday' => '2014-05-06',
        ]);

        $response->assertOk()
            ->assertJsonPath('user.birthday', '2014-05-06');

        $user->refresh();
        $this->assertSame('2014-05-06', $user->birthday?->toDateString());
    }

    public function test_register_requires_birthday(): void
    {
        [$region, $province, $city] = $this->createLocationHierarchy();

        $response = $this->postJson('/api/v1/auth/register', [
            'first_name' => 'Missing',
            'last_name' => 'Birthday',
            'gender' => 'male',
            'blader_name' => 'missing-birthday',
            'email' => 'missing-birthday@example.com',
            'region_id' => $region->id,
            'province_id' => $province->id,
            'city_id' => $city->id,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['birthday']);
    }

    public function test_verified_user_can_remove_profile_image(): void
    {
        Storage::fake('public');
        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);
        $path = "profile-images/{$user->id}/avatar.jpg";
        $user->profile_image_path = $path;
        $user->save();

        Storage::disk('public')->put($path, 'existing-image');

        Sanctum::actingAs($user);

        $response = $this->patchJson('/api/v1/auth/profile', [
            'remove_profile_image' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('user.profile_image_url', null)
            ->assertJsonPath('user.profile_image_path', null);

        Storage::disk('public')->assertMissing($path);
        $this->assertNull($user->fresh()?->profile_image_path);
    }

    /**
     * @return array{Region, Province, City}
     */
    private function createLocationHierarchy(
        string $regionName = 'Region One',
        string $provinceName = 'Province One',
        string $cityName = 'City One'
    ): array {
        $region = Region::query()->create([
            'name' => $regionName,
        ]);

        $province = Province::query()->create([
            'region_id' => $region->id,
            'name' => $provinceName,
        ]);

        $city = City::query()->create([
            'region_id' => $region->id,
            'province_id' => $province->id,
            'name' => $cityName,
        ]);

        return [$region, $province, $city];
    }
}
