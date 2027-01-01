<?php

use App\Http\Middleware\EnsureSessionVersionIsCurrent;
use App\Models\User;

it('stamps the session with the user session version in the request that signs in', function () {
    $user = User::factory()->create(['session_version' => 3]);

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect('/schools');

    $this->assertAuthenticatedAs($user);
    expect(session(EnsureSessionVersionIsCurrent::SESSION_KEY))->toBe(3);
});

it('signs out a session that was signed in before the user session version changed', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession([EnsureSessionVersionIsCurrent::SESSION_KEY => 0])
        ->get(route('schools.index'))
        ->assertOk();

    $user->forceFill(['session_version' => 1])->save();

    $this->get(route('schools.index'))->assertRedirect(route('login'));
    $this->assertGuest();
});
