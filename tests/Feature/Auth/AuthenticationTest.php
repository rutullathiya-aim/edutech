<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Fortify\Features;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get(route('login'));

        $response->assertOk();

        if (! Features::canManagePasskeys()) {
            $response->assertDontSee('Sign in with a passkey');
            $response->assertDontSee('passkeys');
        }
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/schools');

        $this->assertAuthenticated();
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $response->assertSessionHasErrorsIn('email');

        $this->assertGuest();
    }

    public function test_failed_logins_from_one_ipv6_network_share_a_rate_limit(): void
    {
        $user = User::factory()->create();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => "2401:4900:1c3a:abcd::{$attempt}"])
                ->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password'])
                ->assertRedirect()
                ->assertSessionHasErrors('email');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '2401:4900:1c3a:abcd::ffff'])
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertTooManyRequests();

        $this->assertGuest();

        $this->withServerVariables(['REMOTE_ADDR' => '2401:4900:1c3a:abce::1'])
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/schools');

        $this->assertAuthenticatedAs($user);
    }

    public function test_failed_logins_never_store_the_email_address_in_the_cache(): void
    {
        $user = User::factory()->create(['email' => 'private.owner@school.org']);

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertSessionHasErrors('email');

        /** @var ArrayStore $limiterStore */
        $limiterStore = Cache::store('array')->getStore();
        $cachedKeys = implode("\n", array_keys($limiterStore->all()));

        $this->assertNotSame('', $cachedKeys);
        $this->assertStringNotContainsString('private.owner', $cachedKeys);
    }

    public function test_login_with_a_non_text_email_is_rejected_without_a_server_error(): void
    {
        $this->post(route('login.store'), ['email' => ['owner@school.org'], 'password' => 'password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_passkey_sign_in_attempts_from_one_ipv6_network_share_a_rate_limit(): void
    {
        $this->skipUnlessFortifyHas(Features::passkeys());

        $assertion = ['credential' => ['id' => 'same-credential-id']];

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => "2401:4900:1c3a:abcd::{$attempt}"])
                ->postJson(route('passkey.login'), $assertion)
                ->assertUnprocessable();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '2401:4900:1c3a:abcd::ffff'])
            ->postJson(route('passkey.login'), $assertion)
            ->assertTooManyRequests();

        $this->withServerVariables(['REMOTE_ADDR' => '2401:4900:1c3a:abce::1'])
            ->postJson(route('passkey.login'), $assertion)
            ->assertUnprocessable();
    }

    public function test_passkey_sign_in_with_a_non_text_credential_id_is_rejected_without_a_server_error(): void
    {
        $this->skipUnlessFortifyHas(Features::passkeys());

        $this->postJson(route('passkey.login'), ['credential' => ['id' => ['not-a-string']]])
            ->assertUnprocessable();
    }

    public function test_users_with_two_factor_enabled_are_redirected_to_two_factor_challenge(): void
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);

        $user = User::factory()->withTwoFactor()->create();

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('logout'));

        $response->assertRedirect(route('app.home'));

        $this->assertGuest();
    }
}
