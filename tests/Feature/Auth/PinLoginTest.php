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

    signIn('000000')->assertSessionHasErrors(['pin' => 'Incorrect PIN.']);

    expect($user->fresh()->failed_pin_attempts)->toBe(1);
    $this->assertGuest();
});

it('never says how many attempts are left, then shows the locked message', function () {
    staff();
    $expected = [...array_fill(0, 4, 'Incorrect PIN.'), 'Too many wrong PINs. Try again later, or ask the Owner to reset the PIN.'];

    foreach ($expected as $message) {
        signIn('000000')->assertSessionHasErrors(['pin' => $message]);
    }
});

it('shows an unknown username the same message sequence as a known one, so usernames cannot be enumerated', function () {
    staff();
    $messages = fn (string $username) => collect(range(1, 5))->map(function () use ($username) {
        $response = signIn('000000', $username)->assertRedirect();

        return data_get($response->baseResponse->getSession()->all(), 'errors.default.messages.pin.0');
    })->all();

    $unknown = $messages('nobody');

    expect($unknown)->toBe($messages('tazrin'))->toHaveCount(5)->and($unknown[0])->toBe('Incorrect PIN.')->and($unknown[4])->toBe('Too many wrong PINs. Try again later, or ask the Owner to reset the PIN.');
});

it('keeps unknown-username counters per exact string, like the case-sensitive lookup', function () {
    staff();
    $messages = fn (string $username, int $n) => collect(range(1, $n))->map(
        fn () => data_get(signIn('000000', $username)->baseResponse->getSession()->all(), 'errors.default.messages.pin.0')
    )->all();

    $expected = ['Incorrect PIN.', 'Incorrect PIN.'];

    // A differently-cased variant of a real username is just another unknown name: it must not share a counter with 'nobody' or leak the real one.
    expect($messages('Nobody', 2))->toBe($expected)
        ->and($messages('nobody', 2))->toBe($expected)
        ->and($messages('TAZRIN', 2))->toBe($expected)
        ->and($messages('tazrin', 2))->toBe($expected);
});

it('rejects an oversized username', function () {
    $this->postJson('/login', ['username' => str_repeat('a', 256), 'pin' => '123456'])->assertJsonValidationErrors('username');
});

it('locks the account after 5 wrong PINs', function () {
    $user = staff();

    foreach (range(1, 5) as $_) {
        signIn('000000');
    }

    expect($user->fresh()->locked_at)->not->toBeNull();
    expect(AuditLog::where('action', 'auth.locked')->where('subject_id', $user->id)->exists())->toBeTrue();

    signIn('123456')->assertSessionHasErrors(['pin' => 'Too many wrong PINs. Try again later, or ask the Owner to reset the PIN.']);
    $this->assertGuest();
});

it('lifts a lock after 15 minutes, and the next one in a row lasts an hour', function () {
    $user = staff();
    $lock = fn () => collect(range(1, 5))->each(fn () => signIn('000000'));

    $lock();
    $this->travel(14)->minutes();
    signIn('123456')->assertSessionHasErrors(['pin' => 'Too many wrong PINs. Try again later, or ask the Owner to reset the PIN.']);
    $this->travel(2)->minutes();
    $lock(); // a fresh set of 5 after the first lock ran out
    expect($user->fresh()->pin_locks)->toBe(2);
    $this->travel(59)->minutes();
    signIn('123456')->assertSessionHasErrors('pin');
    $this->travel(2)->minutes();
    signIn('123456')->assertRedirect('/dashboard');
    expect($user->fresh()->only('pin_locks', 'failed_pin_attempts', 'locked_at'))->toBe(['pin_locks' => 0, 'failed_pin_attempts' => 0, 'locked_at' => null]);
});

it('locks an unknown username for the same time as a real one', function () {
    $messages = fn () => collect(range(1, 5))->map(fn () => data_get(signIn('000000', 'nobody')->baseResponse->getSession()->all(), 'errors.default.messages.pin.0'))->last();

    expect($messages())->toBe('Too many wrong PINs. Try again later, or ask the Owner to reset the PIN.');
    $this->travel(16)->minutes();
    expect(data_get(signIn('000000', 'nobody')->baseResponse->getSession()->all(), 'errors.default.messages.pin.0'))->toBe('Incorrect PIN.');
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

it('keeps a signed-in user signed in when someone else locks their account with wrong PINs', function () {
    $user = staff();
    $this->actingAs($user);
    $user->forceFill(['locked_at' => now(), 'pin_locks' => 1])->save();

    $this->get('/dashboard')->assertOk();
    $this->assertAuthenticatedAs($user);
});

it('signs out a signed-in user who gets deactivated', function () {
    $user = staff();
    $this->actingAs($user);
    $user->update(['is_active' => false]);

    $this->get('/dashboard')->assertRedirect('/login')->assertSessionHasErrors('pin');
    $this->assertGuest();
});
