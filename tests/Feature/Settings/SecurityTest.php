<?php

namespace Tests\Feature\Settings;

use App\Enums\MembershipStatus;
use App\Livewire\Settings\Security;
use App\Livewire\Settings\TwoFactor\RecoveryCodes;
use App\Models\Activity;
use App\Models\Membership;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Laravel\Fortify\Features;
use Livewire\Livewire;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);
        Features::passkeys([
            'confirmPassword' => true,
        ]);
    }

    public function test_security_settings_page_can_be_rendered(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'));

        $response->assertOk();

        if (Features::canManagePasskeys()) {
            $response->assertSee('Passkeys');
            $response->assertSee('No passkeys yet');
        } else {
            $response->assertDontSee('Manage your passkeys for passwordless sign-in');
            $response->assertDontSee('No passkeys yet');
        }
        $response->assertSee('Two-factor authentication');
        $response->assertSee('Enable 2FA');
        $response->assertSee('At least 12 characters.');
    }

    public function test_security_settings_page_requires_password_confirmation_when_enabled(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->get(route('security.edit'));

        $response->assertRedirect(route('password.confirm'));
    }

    public function test_security_settings_page_renders_without_two_factor_when_feature_is_disabled(): void
    {
        config(['fortify.features' => []]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertOk()
            ->assertSee('Update password')
            ->assertDontSee('Manage your passkeys for passwordless sign-in')
            ->assertDontSee('Add a passkey to sign in without a password')
            ->assertDontSee('Two-factor authentication');
    }

    public function test_two_factor_authentication_disabled_when_confirmation_abandoned_between_requests(): void
    {
        $user = User::factory()->create();

        $user->forceFill([
            'two_factor_secret' => encrypt('test-secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code1', 'code2'])),
            'two_factor_confirmed_at' => null,
        ])->save();

        $this->actingAs($user);

        $component = Livewire::test(Security::class);

        $component->assertSet('twoFactorEnabled', false);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
        ]);
    }

    public function test_two_factor_setup_does_not_reveal_the_secret_when_already_enabled(): void
    {
        $user = User::factory()->create();

        $user->forceFill([
            'two_factor_secret' => encrypt('test-secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code1', 'code2'])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($user);

        Livewire::test(Security::class)
            ->call('enable')
            ->assertSet('manualSetupKey', '')
            ->assertSet('qrCodeSvg', '');

        $this->assertSame('test-secret', decrypt($user->refresh()->two_factor_secret));
    }

    public function test_recovery_codes_are_only_loaded_when_requested(): void
    {
        $user = User::factory()->create();

        $user->forceFill([
            'two_factor_secret' => encrypt('test-secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code1', 'code2'])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($user);

        Livewire::test(RecoveryCodes::class)
            ->assertSet('recoveryCodes', [])
            ->call('viewRecoveryCodes')
            ->assertSet('recoveryCodes', ['code1', 'code2']);
    }

    public function test_password_can_be_updated(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('password'),
        ]);

        $this->actingAs($user);

        $response = Livewire::test(Security::class)
            ->set('current_password', 'password')
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('updatePassword');

        $response->assertHasNoErrors();

        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
    }

    public function test_correct_password_must_be_provided_to_update_password(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('password'),
        ]);

        $this->actingAs($user);

        $response = Livewire::test(Security::class)
            ->set('current_password', 'wrong-password')
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('updatePassword');

        $response->assertHasErrors(['current_password']);
    }

    public function test_after_a_password_change_an_existing_second_session_is_logged_out_on_next_request(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('old-password'),
        ]);

        $school = School::factory()->create();
        Membership::factory()->create([
            'school_id' => $school->id,
            'user_id' => $user->id,
            'status' => MembershipStatus::Active,
        ]);

        $guardName = auth()->guard('web')->getName();

        $device2Session = [
            $guardName => $user->id,
            'password_hash_web' => $user->getAuthPassword(),
        ];

        // Device 2 is currently authenticated
        $this->withSession($device2Session)
            ->get(route('dashboard', ['school' => $school->id]))
            ->assertOk();

        // Device 1 changes the password
        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()]);

        Livewire::test(Security::class)
            ->set('current_password', 'old-password')
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('updatePassword')
            ->assertHasNoErrors();

        // Device 2 makes its next request with its old session password hash:
        // AuthenticateSession middleware refuses it and redirects to login
        $this->flushSession();
        $response = $this->withSession($device2Session)
            ->get(route('dashboard', ['school' => $school->id]));

        $response->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_updating_password_produces_exactly_one_audit_log_entry(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('old-password'),
        ]);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()]);

        Livewire::test(Security::class)
            ->set('current_password', 'old-password')
            ->set('password', 'new-password')
            ->set('password_confirmation', 'new-password')
            ->call('updatePassword')
            ->assertHasNoErrors();

        $entries = Activity::where('event', 'password_changed')
            ->where('subject_id', $user->id)
            ->get();

        $this->assertCount(1, $entries);
    }

    public function test_security_component_renders_when_two_factor_and_passkey_features_are_disabled(): void
    {
        $user = User::factory()->create();

        Config::set('fortify.features', []);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()]);

        Livewire::test(Security::class)
            ->assertOk()
            ->assertSet('canManageTwoFactor', false)
            ->assertSet('twoFactorEnabled', false)
            ->assertSet('requiresConfirmation', false)
            ->assertSet('canManagePasskeys', false)
            ->assertDontSee('Enable 2FA')
            ->assertDontSee('Passkeys');
    }
}
