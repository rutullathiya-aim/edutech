<?php

namespace Tests\Feature\Settings;

use App\Enums\BloodGroup;
use App\Enums\Gender;
use App\Enums\IndianState;
use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Livewire\Settings\Profile;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use App\Notifications\EmailChangedNotification;
use App\Notifications\VerifyEmailNotification;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $this->actingAs($user = User::factory()->create());

        $this->get('/settings/profile')->assertOk();
    }

    public function test_loading_profile_page_runs_active_schools_query_at_most_once(): void
    {
        $school = School::factory()->create(['status' => SchoolStatus::Active]);
        $user = User::factory()->create();

        Membership::factory()->create([
            'school_id' => $school->id,
            'user_id' => $user->id,
            'status' => MembershipStatus::Active,
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($user)->get('/settings/profile')->assertOk();

        $activeSchoolQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query) => str_contains($query['query'], 'schools') && str_contains($query['query'], 'memberships'));

        $this->assertSame(1, $activeSchoolQueries->count());
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        $response = Livewire::test(Profile::class)
            ->set('name', 'Test User')
            ->set('email', 'test@example.com')
            ->call('updateProfileInformation');

        $response->assertHasNoErrors();

        $user->refresh();

        $this->assertEquals('Test User', $user->name);
        $this->assertEquals('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_is_stored_in_lowercase_so_the_user_can_still_log_in(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        Livewire::test(Profile::class)
            ->set('name', 'Test User')
            ->set('email', 'Test@Example.com')
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $this->assertEquals('test@example.com', $user->refresh()->email);

        $this->post(route('logout'));

        $this->post(route('login.store'), [
            'email' => 'Test@Example.com',
            'password' => 'password',
        ]);

        $this->assertAuthenticatedAs($user);
    }

    public function test_email_must_be_unique_regardless_of_case(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()]);

        Livewire::test(Profile::class)
            ->set('name', 'Test User')
            ->set('email', 'Taken@Example.com')
            ->call('updateProfileInformation')
            ->assertHasErrors(['email']);
    }

    public function test_email_verification_status_is_unchanged_when_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = Livewire::test(Profile::class)
            ->set('name', 'Test User')
            ->set('email', $user->email)
            ->call('updateProfileInformation');

        $response->assertHasNoErrors();

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_mobile_verification_status_is_cleared_when_mobile_number_is_updated(): void
    {
        $user = User::factory()->withMobile()->create();

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        $response = Livewire::test(Profile::class)
            ->set('name', 'Test User')
            ->set('email', $user->email)
            ->set('mobile', '9876543299')
            ->call('updateProfileInformation');

        $response->assertHasNoErrors();

        $user->refresh();

        $this->assertEquals('+919876543299', $user->mobile);
        $this->assertNull($user->mobile_verified_at);
    }

    public function test_mobile_verification_status_is_unchanged_when_mobile_number_is_unchanged(): void
    {
        $user = User::factory()->withMobile()->create();

        $this->actingAs($user);

        $response = Livewire::test(Profile::class)
            ->set('name', 'Test User')
            ->set('email', $user->email)
            ->set('mobile', $user->mobile)
            ->call('updateProfileInformation');

        $response->assertHasNoErrors();

        $this->assertNotNull($user->refresh()->mobile_verified_at);
    }

    public function test_user_can_delete_their_account(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = Livewire::test('settings.delete-user-form')
            ->set('password', 'password')
            ->call('deleteUser');

        $response
            ->assertHasNoErrors()
            ->assertRedirect('/');

        $this->assertNull($user->fresh());
        $this->assertFalse(auth()->check());
    }

    public function test_correct_password_must_be_provided_to_delete_account(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = Livewire::test('settings.delete-user-form')
            ->set('password', 'wrong-password')
            ->call('deleteUser');

        $response->assertHasErrors(['password']);

        $this->assertNotNull($user->fresh());
    }

    public function test_changing_email_or_mobile_without_password_confirmation_is_refused(): void
    {
        $user = User::factory()->create([
            'email' => 'original@example.com',
            'mobile' => '+919876543210',
        ]);

        $this->actingAs($user); // No auth.password_confirmed_at session

        // Changing name only succeeds without password confirmation
        Livewire::test(Profile::class)
            ->set('name', 'Changed Name')
            ->set('email', 'original@example.com')
            ->set('mobile', '+919876543210')
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $this->assertEquals('Changed Name', $user->fresh()->name);

        // Attempting to change email without password confirmation redirects to password confirmation
        $responseEmail = Livewire::test(Profile::class)
            ->set('email', 'new-email@example.com')
            ->call('updateProfileInformation');

        $responseEmail->assertRedirect(route('password.confirm'));
        $this->assertEquals('original@example.com', $user->fresh()->email);

        // Attempting to change mobile without password confirmation redirects to password confirmation
        $responseMobile = Livewire::test(Profile::class)
            ->set('mobile', '9876543299')
            ->call('updateProfileInformation');

        $responseMobile->assertRedirect(route('password.confirm'));
        $this->assertEquals('+919876543210', $user->fresh()->mobile);
    }

    public function test_changing_email_sends_notification_to_old_email(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'old-email@example.com',
        ]);

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        Livewire::test(Profile::class)
            ->set('name', $user->name)
            ->set('email', 'new-email@example.com')
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $this->assertEquals('new-email@example.com', $user->fresh()->email);

        Notification::assertSentOnDemand(
            EmailChangedNotification::class,
            function (EmailChangedNotification $notification, array $channels, object $notifiable) {
                return $notifiable->routes['mail'] === 'old-email@example.com'
                    && $notification->oldEmail === 'old-email@example.com'
                    && $notification->newEmail === 'new-email@example.com';
            }
        );
    }

    public function test_user_with_active_membership_cannot_delete_their_account(): void
    {
        $this->seed(RoleSeeder::class);

        $school = School::factory()->create();
        $user = User::factory()->create();

        $membership = Membership::factory()->active()->create([
            'school_id' => $school->id,
            'user_id' => $user->id,
        ]);

        setPermissionsTeamId($school->id);
        $user->assignRole(SchoolRole::Teacher);

        $this->actingAs($user);

        // Form refuses deletion
        $response = Livewire::test('settings.delete-user-form')
            ->set('password', 'password')
            ->call('deleteUser');

        $response->assertStatus(403);

        // User, membership, and roles must be untouched
        $this->assertNotNull($user->fresh());
        $this->assertNotNull($membership->fresh());
        expect($user->hasRole(SchoolRole::Teacher))->toBeTrue();

        // Profile view property hides the delete form
        $profile = Livewire::test(Profile::class);
        $this->assertFalse($profile->instance()->showDeleteUser());
    }

    public function test_user_with_only_a_disabled_membership_cannot_delete_their_account(): void
    {
        $this->seed(RoleSeeder::class);

        $school = School::factory()->create();
        $user = User::factory()->create();

        $membership = Membership::factory()->disabled()->create([
            'school_id' => $school->id,
            'user_id' => $user->id,
        ]);

        $this->actingAs($user);

        // Form refuses deletion
        $response = Livewire::test('settings.delete-user-form')
            ->set('password', 'password')
            ->call('deleteUser');

        $response->assertStatus(403);

        $this->assertNotNull($user->fresh());
        $this->assertNotNull($membership->fresh());

        // Profile view property hides the delete form
        $profile = Livewire::test(Profile::class);
        $this->assertFalse($profile->instance()->showDeleteUser());
    }

    public function test_user_can_update_personal_details_address_and_avatar_without_password_confirmation(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();

        $this->actingAs($user);

        Livewire::test(Profile::class)
            ->set('gender', Gender::Female->value)
            ->set('date_of_birth', '1992-05-14')
            ->set('blood_group', BloodGroup::OPos->value)
            ->set('address_line', 'B-302, Lotus Residency')
            ->set('city', 'Noida')
            ->set('state', IndianState::UttarPradesh->value)
            ->set('pincode', '201309')
            ->set('photo', UploadedFile::fake()->image('avatar.jpg', 200, 200))
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $user->refresh();

        $this->assertSame(Gender::Female, $user->gender);
        $this->assertSame('1992-05-14', $user->date_of_birth?->toDateString());
        $this->assertSame(BloodGroup::OPos, $user->blood_group);
        $this->assertSame('B-302, Lotus Residency', $user->address_line);
        $this->assertSame('Noida', $user->city);
        $this->assertSame(IndianState::UttarPradesh, $user->state);
        $this->assertSame('201309', $user->pincode);
        $this->assertNotNull($user->avatar_path);
        Storage::disk('public')->assertExists($user->avatar_path);

        $firstAvatarPath = $user->avatar_path;

        Livewire::test(Profile::class)
            ->set('photo', UploadedFile::fake()->image('avatar-new.png', 200, 200))
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $user->refresh();

        $this->assertNotSame($firstAvatarPath, $user->avatar_path);
        Storage::disk('public')->assertMissing($firstAvatarPath);
        Storage::disk('public')->assertExists($user->avatar_path);

        $secondAvatarPath = $user->avatar_path;

        Livewire::test(Profile::class)
            ->call('removeAvatar');

        $this->assertNull($user->refresh()->avatar_path);
        Storage::disk('public')->assertMissing($secondAvatarPath);
    }

    public function test_mobile_only_user_sees_locked_mobile_without_unverified_email_banner(): void
    {
        $user = User::factory()->mobileOnly('+919876543210')->create();

        $this->actingAs($user)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertDontSee('Your email address is unverified.')
            ->assertSee('Contact your school admin to update mobile login recovery.');

        $component = Livewire::test(Profile::class)
            ->assertSet('hasUnverifiedEmail', false);

        $html = $component->html();
        $this->assertMatchesRegularExpression('/<input[^>]*wire:model="mobile"[^>]*disabled/', $html);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*wire:model="email"[^>]*required/', $html);
    }

    public function test_mobile_only_user_can_update_name_and_address_without_providing_email(): void
    {
        $user = User::factory()->mobileOnly('+919876543210')->create();
        $originalVerifiedAt = $user->mobile_verified_at;

        $this->actingAs($user);

        Livewire::test(Profile::class)
            ->set('name', 'Asha Patel')
            ->set('email', '')
            ->set('address_line', '12 Park Street')
            ->set('city', 'Surat')
            ->set('state', IndianState::Gujarat->value)
            ->set('pincode', '395007')
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $user->refresh();

        $this->assertSame('Asha Patel', $user->name);
        $this->assertNull($user->email);
        $this->assertSame('12 Park Street', $user->address_line);
        $this->assertSame('Surat', $user->city);
        $this->assertSame(IndianState::Gujarat, $user->state);
        $this->assertSame('395007', $user->pincode);
        $this->assertSame('+919876543210', $user->mobile);
        $this->assertTrue($user->mobile_verified_at?->equalTo($originalVerifiedAt) ?? false);

        Livewire::test(Profile::class)
            ->set('name', 'Asha R. Patel')
            ->set('email', '   ')
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $this->assertSame('Asha R. Patel', $user->refresh()->name);
        $this->assertNull($user->email);

        Livewire::test(Profile::class)
            ->set('name', 'Asha Null Email')
            ->set('email', null)
            ->call('updateProfileInformation')
            ->assertHasNoErrors();

        $this->assertSame('Asha Null Email', $user->refresh()->name);
        $this->assertNull($user->email);
    }

    public function test_mobile_only_user_adding_email_requires_password_confirmation_and_sends_verification_notification(): void
    {
        Notification::fake();

        $user = User::factory()->mobileOnly('+919876543210')->create();

        $this->actingAs($user);

        Livewire::test(Profile::class)
            ->set('email', 'parent.added@example.com')
            ->call('updateProfileInformation')
            ->assertRedirect(route('password.confirm'));

        $this->assertNull($user->fresh()?->email);
        Notification::assertNothingSent();

        $this->withSession(['auth.password_confirmed_at' => time()]);

        Livewire::test(Profile::class)
            ->set('email', '  Parent.Added@Example.COM  ')
            ->call('updateProfileInformation')
            ->assertHasNoErrors()
            ->assertSet('hasUnverifiedEmail', true);

        $user->refresh();

        $this->assertSame('parent.added@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
        $this->assertSame('+919876543210', $user->mobile);
        $this->assertNotNull($user->mobile_verified_at);

        Notification::assertSentTo($user, VerifyEmailNotification::class);
        Notification::assertCount(1);
    }

    public function test_email_user_cannot_clear_email_address_to_blank(): void
    {
        $user = User::factory()->withMobile('+919876543210')->create([
            'email' => 'keep@example.com',
        ]);

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        Livewire::test(Profile::class)
            ->set('email', '')
            ->call('updateProfileInformation')
            ->assertHasErrors(['email' => 'required']);

        $this->assertSame('keep@example.com', $user->fresh()?->email);
    }

    public function test_mobile_only_user_calling_resend_verification_notification_sends_nothing(): void
    {
        Notification::fake();

        $user = User::factory()->mobileOnly('+919876543210')->create();

        $this->actingAs($user);

        Livewire::test(Profile::class)
            ->call('resendVerificationNotification')
            ->assertHasNoErrors();

        Notification::assertNothingSent();
    }
}
