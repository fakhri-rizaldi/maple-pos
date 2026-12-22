<?php

use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    // Owner who still holds a temporary PIN: the worst case, since the Owner can reach every page.
    $this->owner = tap(User::factory()->create(['must_change_pin' => true]), fn ($u) => $u->assignRole('Owner'));
});

it('sends every page to the choose-PIN screen after sign-in', function () {
    $this->post('/login', ['username' => $this->owner->username, 'pin' => '123456'])->assertRedirect('/dashboard');

    foreach (['/dashboard', '/users', '/pos', '/orders', '/settings', '/access', '/parameters', '/kitchen', '/menu', '/stock-history'] as $url) {
        $this->get($url)->assertRedirect('/choose-pin');
    }
    $this->get('/choose-pin')->assertOk();
});

it('blocks writes, Inertia visits and JSON requests too', function () {
    $other = User::factory()->create();
    $this->actingAs($this->owner);

    // Writes through the normal web form and the Inertia client are redirected, never executed.
    $this->post('/users', ['name' => 'X', 'username' => 'xx', 'role' => 'Kasir', 'pin' => '246810'])->assertRedirect('/choose-pin');
    $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion()])->post("/users/{$other->id}/reset-pin", ['pin' => '654321'])->assertRedirect('/choose-pin');
    $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion()])->get('/users')->assertRedirect('/choose-pin');
    $this->flushHeaders();
    // Plain JSON/fetch callers get a refusal.
    $this->getJson('/users')->assertForbidden();
    $this->postJson('/orders', [])->assertForbidden();
    $this->putJson('/settings', [])->assertForbidden();

    expect(User::where('username', 'xx')->exists())->toBeFalse()->and($other->fresh()->verifyPin('654321'))->toBeFalse();
});

it('keeps broadcasting auth behind the same gate', function () {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's', 'broadcasting.connections.reverb.app_id' => '1']);
    Broadcast::purge();
    require base_path('routes/channels.php');
    $auth = fn () => $this->actingAs($this->owner)->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-kitchen']);

    $auth()->assertForbidden();
    $this->owner->forceFill(['must_change_pin' => false])->save();
    $auth()->assertOk();
});

it('leaves only the choose-PIN screen, its submit and sign-out reachable', function () {
    $this->actingAs($this->owner);

    $this->get('/choose-pin')->assertOk();
    $this->post('/choose-pin', ['current_pin' => '123456', 'pin' => '246810', 'pin_confirmation' => '135790'])->assertSessionHasErrors('pin');
    $this->post('/logout')->assertRedirect('/');
    $this->assertGuest();
});

it('needs 6 digits, confirmed, and different from the temporary PIN', function () {
    $this->actingAs($this->owner);
    $submit = fn (array $d) => $this->post('/choose-pin', $d);

    $submit(['current_pin' => '123456', 'pin' => '12345', 'pin_confirmation' => '12345'])->assertSessionHasErrors('pin');
    $submit(['current_pin' => '123456', 'pin' => 'abcdef', 'pin_confirmation' => 'abcdef'])->assertSessionHasErrors('pin');
    $submit(['current_pin' => '123456', 'pin' => '246810', 'pin_confirmation' => '246811'])->assertSessionHasErrors('pin');
    $submit(['current_pin' => '123456', 'pin' => '123456', 'pin_confirmation' => '123456'])->assertSessionHasErrors(['pin' => 'Choose a PIN different from the temporary one.']);

    expect($this->owner->fresh()->must_change_pin)->toBeTrue();
});

it('lets the user in, with the new PIN, once they have chosen one', function () {
    $this->actingAs($this->owner);

    $this->post('/choose-pin', ['current_pin' => '123456', 'pin' => '246810', 'pin_confirmation' => '246810'])->assertRedirect('/dashboard');

    $u = $this->owner->fresh();
    expect($u->must_change_pin)->toBeFalse()->and($u->verifyPin('246810'))->toBeTrue()->and($u->verifyPin('123456'))->toBeFalse();
    $this->get('/users')->assertOk();
    $this->get('/choose-pin')->assertRedirect('/dashboard');
    $this->post('/choose-pin', ['current_pin' => '123456', 'pin' => '999999', 'pin_confirmation' => '999999'])->assertForbidden();
    $log = AuditLog::where('action', 'user.pin_chosen')->sole();
    expect($log->subject_id)->toBe($u->id)->and(json_encode($log->data))->not->toContain('246810');
});

it('does not apply to a user who has not been flagged', function () {
    $this->owner->forceFill(['must_change_pin' => false])->save();

    $this->actingAs($this->owner)->get('/users')->assertOk();
    $this->get('/choose-pin')->assertRedirect('/dashboard');
});

it('never keeps a PIN in the session after a failed validation', function () {
    $this->post('/login', ['username' => $this->owner->username, 'pin' => '999999'])->assertSessionHasErrors();
    expect(session()->getOldInput())->not->toHaveKey('pin');

    $this->actingAs($this->owner)->post('/choose-pin', ['current_pin' => '123456', 'pin' => '111111', 'pin_confirmation' => '222222'])->assertSessionHasErrors('pin');
    expect(session()->getOldInput())->not->toHaveKeys(['pin', 'pin_confirmation']);
});

it('asks for the temporary PIN, so an unattended signed-in screen cannot set one', function () {
    $this->actingAs($this->owner);

    $this->post('/choose-pin', ['current_pin' => '000000', 'pin' => '246810', 'pin_confirmation' => '246810'])->assertSessionHasErrors(['current_pin' => 'The temporary PIN is incorrect.']);
    expect($this->owner->fresh()->must_change_pin)->toBeTrue();
});

it('ends the other sessions when a PIN is chosen or reset', function () {
    $session = fn (User $u, string $id) => DB::table('sessions')->insert(['id' => $id, 'user_id' => $u->id, 'payload' => '', 'last_activity' => time()]);
    $session($this->owner, 'old-device');
    $this->actingAs($this->owner)->post('/choose-pin', ['current_pin' => '123456', 'pin' => '246810', 'pin_confirmation' => '246810'])->assertRedirect('/dashboard');
    expect(DB::table('sessions')->where('id', 'old-device')->exists())->toBeFalse();

    $kasir = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'));
    $session($kasir, 'kasir-tablet');
    $this->post("/users/{$kasir->id}/reset-pin", ['pin' => '654321'])->assertRedirect();
    expect(DB::table('sessions')->where('user_id', $kasir->id)->exists())->toBeFalse();
});
