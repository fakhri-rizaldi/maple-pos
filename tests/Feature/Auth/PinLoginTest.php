<?php

use App\Models\AuditLog;
use App\Models\User;

function staff(array $attrs = []): User
{
    return User::factory()->create(['username' => 'tazrin', ...$attrs]);
}

function signIn(string $pin, string $username = 'tazrin')
{
    return test()->post('/login', ['username' => $username, 'pin' => $pin]);
}

it('signs in with username and 6-digit PIN', function () {
    $user = staff();

    signIn('123456')->assertRedirect('/dashboard');

    $this->assertAuthenticatedAs($user);
});

it('rejects a wrong PIN and counts attempts', function () {
    $user = staff();

    signIn('000000')->assertSessionHasErrors(['pin' => 'Incorrect PIN. 4 attempts left.']);

    expect($user->fresh()->failed_pin_attempts)->toBe(1);
    $this->assertGuest();
});

it('counts down attempts left, then shows the locked message', function () {
    staff();
    $expected = ['Incorrect PIN. 4 attempts left.', 'Incorrect PIN. 3 attempts left.', 'Incorrect PIN. 2 attempts left.', 'Incorrect PIN. 1 attempt left.', 'Account locked. Ask the Owner to reset your PIN.'];

    foreach ($expected as $message) {
        signIn('000000')->assertSessionHasErrors(['pin' => $message]);
    }
});

it('shows an unknown username the same message sequence as a known one, so usernames cannot be enumerated', function () {
    staff();
    $messages = fn (string $username) => collect(range(1, 5))->map(function () use ($username) {
        $response = signIn('000000', $username)->assertRedirect();

        return $response->baseResponse->getSession()->get('errors')['pin'] ?? null;
    })->all();

    $unknown = $messages('nobody');

    expect($unknown)->toBe($messages('tazrin'))->toHaveCount(5);
});

it('locks the account after 5 wrong PINs', function () {
    $user = staff();

    foreach (range(1, 5) as $_) {
        signIn('000000');
    }

    expect($user->fresh()->locked_at)->not->toBeNull();
    expect(AuditLog::where('action', 'auth.locked')->where('subject_id', $user->id)->exists())->toBeTrue();

    signIn('123456')->assertSessionHasErrors(['pin' => 'Account locked. Ask the Owner to reset your PIN.']);
    $this->assertGuest();
});

it('resets the counter after a successful sign in', function () {
    $user = staff();

    signIn('000000');
    signIn('000000');
    signIn('123456');

    expect($user->fresh()->failed_pin_attempts)->toBe(0);
});

it('refuses inactive users', function () {
    staff(['is_active' => false]);

    signIn('123456')->assertSessionHasErrors('pin');
    $this->assertGuest();
});

it('rate limits by ip', function () {
    foreach (range(1, 10) as $_) {
        signIn('000000', 'nobody');
    }

    signIn('000000', 'nobody')->assertTooManyRequests();
});

it('requires exactly 6 digits', function (string $pin) {
    staff();

    $this->postJson('/login', ['username' => 'tazrin', 'pin' => $pin])->assertUnprocessable()->assertJsonValidationErrors('pin');
})->with(['12345', 'abcdef', '1234567']);

it('signs out', function () {
    $this->actingAs(staff())->post('/logout')->assertRedirect('/');

    $this->assertGuest();
});

it('renders the login page', function () {
    $this->get('/login')->assertOk();
});

it('signs out a signed-in user who gets locked', function () {
    $user = staff();
    $this->actingAs($user);
    $user->forceFill(['locked_at' => now()])->save();

    $this->get('/dashboard')->assertRedirect('/login')->assertSessionHasErrors('pin');
    $this->assertGuest();
});

it('signs out a signed-in user who gets deactivated', function () {
    $user = staff();
    $this->actingAs($user);
    $user->update(['is_active' => false]);

    $this->get('/dashboard')->assertRedirect('/login')->assertSessionHasErrors('pin');
    $this->assertGuest();
});
