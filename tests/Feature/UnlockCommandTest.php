<?php

use App\Models\AuditLog;
use App\Models\User;

it('unlocks a locked user and audits it', function () {
    $u = User::factory()->create(['username' => 'owner1', 'locked_at' => now(), 'failed_pin_attempts' => 5]);

    $this->artisan('maple:unlock', ['username' => 'owner1'])->expectsOutputToContain('unlocked')->assertSuccessful();

    expect($u->fresh()->locked_at)->toBeNull()->and($u->fresh()->failed_pin_attempts)->toBe(0)
        ->and(AuditLog::where('action', 'user.unlocked')->count())->toBe(1);
});

it('fails for an unknown username', function () {
    $this->artisan('maple:unlock', ['username' => 'ghost'])->expectsOutputToContain('No user')->assertFailed();
});
