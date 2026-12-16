<?php

use App\Models\AuditLog;
use App\Models\ParameterValue;
use App\Models\User;
use App\Models\UserSchedule;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    CarbonImmutable::setTestNow('2026-12-14 12:00:00'); // a Monday
    $this->owner = tap(User::factory()->create(['username' => 'boss']), fn ($u) => $u->assignRole('Owner'));
    $this->actingAs($this->owner);
    $this->staff = tap(User::factory()->create(['username' => 'rafi']), fn ($u) => $u->assignRole('Kasir'));
});

afterEach(fn () => CarbonImmutable::setTestNow());

/** A full edit payload for $u; override any field. */
function editPayload(User $u, array $over = []): array
{
    return $over + ['name' => $u->name, 'username' => $u->username, 'role' => $u->roles->first()->name, 'is_active' => true];
}

function day(string $d): CarbonImmutable
{
    return CarbonImmutable::parse($d, 'Asia/Jakarta');
}

function schedule(User $u, string $from, ?string $start, ?string $end, array $off = []): void
{
    $u->schedules()->create(['effective_from' => $from, 'start' => $start, 'end' => $end, 'days_off' => $off]);
}

it('scheduleOn tells no schedule, day off and a working day apart', function () {
    expect($this->staff->fresh()->scheduleOn(day('2026-12-14')))->toBeNull();

    schedule($this->staff, '2026-12-01', '08:00', '16:00', [1]);
    $u = $this->staff->fresh();

    expect($u->scheduleOn(day('2026-12-14')))->toBe(['off' => true]) // Monday
        ->and($u->scheduleOn(day('2026-12-15')))->toBe(['start' => '08:00', 'end' => '16:00'])
        ->and($u->scheduleOn(day('2026-11-30')))->toBeNull(); // before the first row
});

it('keeps a night shift as written: an end before the start means it ends the next day', function () {
    schedule($this->staff, '2026-12-01', '22:00', '06:00');

    expect($this->staff->fresh()->scheduleOn(day('2026-12-14')))->toBe(['start' => '22:00', 'end' => '06:00']);
});

it('keeps the old schedule on days before a mid-month change (review focus 2)', function () {
    schedule($this->staff, '2026-12-01', '08:00', '16:00', [1]);

    $this->put("/users/{$this->staff->id}", editPayload($this->staff, ['shift' => '12:00–20:00', 'days_off' => [7], 'effective_from' => '2026-12-16']))->assertRedirect();

    $u = $this->staff->fresh();
    expect($u->schedules)->toHaveCount(2)
        ->and($u->scheduleOn(day('2026-12-14')))->toBe(['off' => true]) // still the old Monday off
        ->and($u->scheduleOn(day('2026-12-15')))->toBe(['start' => '08:00', 'end' => '16:00'])
        ->and($u->scheduleOn(day('2026-12-16')))->toBe(['start' => '12:00', 'end' => '20:00'])
        ->and($u->scheduleOn(day('2026-12-20')))->toBe(['off' => true]) // new Sunday off... 20 Dec is a Sunday
        ->and($u->schedules->firstWhere('effective_from', day('2026-12-01'))->start)->toBe('08:00');
    expect(AuditLog::where('action', 'user.schedule_changed')->where('subject_id', $u->id)->count())->toBe(1);
});

it('writes nothing when the submitted schedule equals the one in force, and replaces a row for the same date', function () {
    schedule($this->staff, '2026-12-01', '08:00', '16:00', [1]);
    $payload = editPayload($this->staff, ['shift' => '08:00–16:00', 'days_off' => [1], 'effective_from' => '2026-12-14']);

    $this->put("/users/{$this->staff->id}", $payload)->assertRedirect();
    expect(UserSchedule::count())->toBe(1)->and(AuditLog::where('action', 'user.schedule_changed')->count())->toBe(0);

    $this->put("/users/{$this->staff->id}", [...$payload, 'shift' => '12:00–20:00'])->assertRedirect();
    $this->put("/users/{$this->staff->id}", [...$payload, 'shift' => '16:00–23:00'])->assertRedirect();
    expect(UserSchedule::count())->toBe(2)
        ->and($this->staff->fresh()->scheduleOn(day('2026-12-15')))->toBe(['start' => '16:00', 'end' => '23:00']);
});

it('clears the shift and its days off, which counts as no schedule from then on', function () {
    schedule($this->staff, '2026-12-01', '08:00', '16:00', [1]);

    $this->put("/users/{$this->staff->id}", editPayload($this->staff, ['shift' => null, 'days_off' => [2], 'effective_from' => '2026-12-14']))->assertRedirect();

    expect($this->staff->fresh()->scheduleOn(day('2026-12-15')))->toBeNull()
        ->and($this->staff->fresh()->scheduleOn(day('2026-12-10')))->toBe(['start' => '08:00', 'end' => '16:00']);
});

it('validates the schedule: only forward dates, known shifts, real weekdays', function () {
    $put = fn (array $o) => $this->put("/users/{$this->staff->id}", editPayload($this->staff, $o + ['shift' => '08:00–16:00', 'days_off' => [], 'effective_from' => '2026-12-14']));

    $put(['effective_from' => '2026-12-13'])->assertSessionHasErrors('effective_from');
    $put(['effective_from' => '14 Dec 2026'])->assertSessionHasErrors('effective_from');
    $put(['shift' => '07:00–15:00'])->assertSessionHasErrors('shift');
    $put(['days_off' => [8]])->assertSessionHasErrors('days_off.0');
    $put(['days_off' => [1, 1]])->assertSessionHasErrors('days_off.1');
    expect(UserSchedule::count())->toBe(0);
});

it('lets a deleted template stay on the user who has it', function () {
    schedule($this->staff, '2026-12-01', '14:00', '22:00');

    $this->put("/users/{$this->staff->id}", editPayload($this->staff, ['shift' => '14:00–22:00', 'days_off' => [3], 'effective_from' => '2026-12-14']))->assertRedirect();

    expect($this->staff->fresh()->scheduleOn(day('2026-12-16')))->toBe(['off' => true]);
});

it('splits the permissions: schedule fields need staff.shifts, the rest needs master.users', function () {
    $manager = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'))->givePermissionTo('master.users');
    $shifter = tap(User::factory()->create(), fn ($u) => $u->assignRole('Kasir'))->givePermissionTo('staff.shifts');
    $schedule = ['shift' => '08:00–16:00', 'days_off' => [], 'effective_from' => '2026-12-14'];

    // master.users alone: profile yes, schedule no (each field, even without the others).
    $this->actingAs($manager)->put("/users/{$this->staff->id}", editPayload($this->staff, ['phone' => '0812 3456 7890']))->assertRedirect();
    $this->actingAs($manager)->put("/users/{$this->staff->id}", editPayload($this->staff, $schedule))->assertForbidden();
    $this->actingAs($manager)->put("/users/{$this->staff->id}", editPayload($this->staff, ['days_off' => [1]]))->assertForbidden();
    $this->actingAs($manager)->put("/users/{$this->staff->id}", editPayload($this->staff, ['shift' => null]))->assertForbidden();
    // staff.shifts alone cannot reach the Users routes.
    $this->actingAs($shifter)->put("/users/{$this->staff->id}", editPayload($this->staff, $schedule))->assertForbidden();
    $this->actingAs($shifter)->get('/users')->assertForbidden();
    // Both: ok.
    $manager->givePermissionTo('staff.shifts');
    $this->actingAs($manager->fresh())->put("/users/{$this->staff->id}", editPayload($this->staff, $schedule))->assertRedirect();

    expect(UserSchedule::count())->toBe(1)->and($this->staff->fresh()->phone)->toBe('6281234567890');
});

it('stores phone numbers normalised, shows them grouped, and rejects nonsense', function () {
    $this->put("/users/{$this->staff->id}", editPayload($this->staff, ['phone' => '+62 812-3456-7890']))->assertRedirect();
    expect($this->staff->fresh()->phone)->toBe('6281234567890');

    $this->get('/users')->assertInertia(fn (Assert $p) => $p->where('users.1.phone', '0812 3456 7890'));

    $this->put("/users/{$this->staff->id}", editPayload($this->staff, ['phone' => '12345']))->assertSessionHasErrors('phone');
    $this->put("/users/{$this->staff->id}", editPayload($this->staff, ['phone' => '']))->assertRedirect();
    expect($this->staff->fresh()->phone)->toBeNull();
});

it('uploads, replaces and removes a photo on the public disk, and shows it in the shell props', function () {
    Storage::fake('public');
    $send = fn (array $extra) => $this->post("/users/{$this->staff->id}", editPayload($this->staff, ['_method' => 'put', 'is_active' => 1] + $extra));

    $send(['photo' => UploadedFile::fake()->image('a.jpg')])->assertRedirect();
    $first = $this->staff->fresh()->photo_path;
    Storage::disk('public')->assertExists($first);

    $send(['photo' => UploadedFile::fake()->image('b.png')])->assertRedirect();
    $second = $this->staff->fresh()->photo_path;
    Storage::disk('public')->assertMissing($first);
    Storage::disk('public')->assertExists($second);

    $this->actingAs($this->staff->fresh())->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('auth.user.avatar', Storage::disk('public')->url($second)));

    $this->actingAs($this->owner);
    $send(['remove_photo' => 1])->assertRedirect();
    Storage::disk('public')->assertMissing($second);
    expect($this->staff->fresh()->photo_path)->toBeNull();

    $send(['photo' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertSessionHasErrors('photo');
});

it('records the last sign-in on a successful sign-in only', function () {
    auth()->logout();
    $this->post('/login', ['username' => $this->staff->username, 'pin' => '000000'])->assertSessionHasErrors('pin');
    expect($this->staff->fresh()->last_login_at)->toBeNull();

    $this->post('/login', ['username' => $this->staff->username, 'pin' => '123456'])->assertRedirect();
    expect($this->staff->fresh()->last_login_at->toDateTimeString())->toBe('2026-12-14 12:00:00');
});

it('lists status, last sign-in, PIN date and inactive date, with no extra queries per user', function () {
    $this->staff->forceFill(['last_login_at' => now()->subDay()])->save();
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/users')->assertOk();

        // The settings table is read once per process, whichever request comes first.
        return collect(DB::getQueryLog())->reject(fn ($q) => str_contains($q['query'], '"settings"'))->count();
    };
    $this->get('/users'); // warm the permission cache, which the first request fills
    $make = function (int $n) {
        foreach (range(1, $n) as $_) {
            $u = User::factory()->create(['is_active' => false]);
            $u->assignRole('Dapur');
            schedule($u, '2026-12-01', '08:00', '16:00');
        }
    };
    $make(3);
    $few = $count();
    $make(8);
    $many = $count();


    expect($many)->toBe($few);
    $this->get('/users')->assertInertia(fn (Assert $p) => $p
        ->where('users.1.last_sign_in', 'Yesterday, 12:00')
        ->where('users.1.pin_changed', '14 Dec 2026')
        ->where('users.1.inactive_since', null)
        ->where('users.2.inactive_since', '14 Dec 2026')
        ->where('users.2.shift', '08:00–16:00')
        ->where('users.0.last_sign_in', null)
        ->where('users.0.shift', null));
});

it('sets and clears the deactivation date, and audits both directions', function () {
    $this->put("/users/{$this->staff->id}", editPayload($this->staff, ['is_active' => false]))->assertRedirect();
    expect($this->staff->fresh()->deactivated_at->toDateString())->toBe('2026-12-14');

    $this->put("/users/{$this->staff->id}", editPayload($this->staff, ['is_active' => true]))->assertRedirect();
    expect($this->staff->fresh()->deactivated_at)->toBeNull()
        ->and(AuditLog::whereIn('action', ['user.deactivated', 'user.reactivated'])->orderBy('id')->pluck('action')->all())->toBe(['user.deactivated', 'user.reactivated']);
});

it('resets a PIN, optionally forcing a new one, audits it without the PIN, and unlocks', function () {
    $this->staff->forceFill(['failed_pin_attempts' => 5, 'locked_at' => now()])->save();

    $this->post("/users/{$this->staff->id}/reset-pin", ['pin' => '654321', 'must_change' => true])->assertRedirect();

    $u = $this->staff->fresh();
    expect($u->must_change_pin)->toBeTrue()->and($u->locked_at)->toBeNull()->and($u->pin_changed_at->toDateString())->toBe('2026-12-14');
    $log = AuditLog::whereIn('action', ['user.pin_reset', 'user.unlocked'])->get();
    expect($log->pluck('action')->sort()->values()->all())->toBe(['user.pin_reset', 'user.unlocked'])
        ->and(json_encode($log->pluck('data')))->not->toContain('654321');

    $this->post("/users/{$this->staff->id}/reset-pin", ['pin' => '111111'])->assertRedirect();
    expect($this->staff->fresh()->must_change_pin)->toBeFalse();
});

it('does not force the Owner to choose a PIN after resetting their own', function () {
    $this->post("/users/{$this->owner->id}/reset-pin", ['pin' => '777777', 'must_change' => true])->assertRedirect();

    expect($this->owner->fresh()->must_change_pin)->toBeFalse()->and($this->owner->fresh()->verifyPin('777777'))->toBeTrue();
    $this->get('/dashboard')->assertOk();
});

it('keeps the last active Owner active and an Owner, with every new field in the payload', function () {
    $this->put("/users/{$this->owner->id}", editPayload($this->owner, ['is_active' => false, 'phone' => '0812 3456 7890']))->assertForbidden();
    $this->put("/users/{$this->owner->id}", editPayload($this->owner, ['role' => 'Kasir']))->assertForbidden();
    $this->delete("/users/{$this->owner->id}")->assertForbidden();

    expect($this->owner->fresh())->is_active->toBeTrue()->phone->toBeNull();
});

it('opens the edit sheet of /users?edit=<id>', function () {
    $this->get("/users?edit={$this->staff->id}")->assertInertia(fn (Assert $p) => $p->where('edit', $this->staff->id));
    $this->get('/users')->assertInertia(fn (Assert $p) => $p->where('edit', null));
});

it('seeds three shift templates and validates new ones', function () {
    expect(ParameterValue::options('shift_template'))->toBe(['08:00–16:00', '12:00–20:00', '16:00–23:00']);

    $this->post('/parameters/shift_template', ['name' => '9:00-17:00', 'is_active' => true])->assertSessionHasErrors('name');
    $this->post('/parameters/shift_template', ['name' => '10:00-10:00', 'is_active' => true])->assertSessionHasErrors('name');
    $this->post('/parameters/shift_template', ['name' => 'morning', 'is_active' => true])->assertSessionHasErrors('name');
    $this->post('/parameters/shift_template', ['name' => '09:00-17:00', 'is_active' => true])->assertRedirect();
    $this->post('/parameters/shift_template', ['name' => '09:00 – 17:00', 'is_active' => true])->assertSessionHasErrors('name'); // same shift

    expect(ParameterValue::where('group', 'shift_template')->pluck('name'))->toContain('09:00–17:00');
    $this->get('/parameters?group=shift_template')->assertOk();
});

it('shows role descriptions and saves one with a new role', function () {
    $this->get('/access')->assertInertia(fn (Assert $p) => $p
        ->where('roles.0.description', 'Full access, cannot be changed')
        ->where('roles.1.description', 'Cashier, also serves tables'));

    $this->post('/access/roles', ['name' => 'Shift lead', 'description' => 'Kasir who can approve voids', 'copy_from' => 'Kasir'])->assertRedirect();
    expect(Role::findByName('Shift lead')->description)->toBe('Kasir who can approve voids');

    $this->post('/access/roles', ['name' => 'Plain', 'description' => '', 'copy_from' => 'Kasir'])->assertRedirect();
    expect(Role::findByName('Plain')->description)->toBeNull();
    $this->post('/access/roles', ['name' => 'Long', 'description' => str_repeat('x', 121)])->assertSessionHasErrors('description');
});

it('refuses a partial schedule payload instead of clearing the rest', function (array $partial, string $missing) {
    schedule($this->staff, '2026-12-01', '08:00', '16:00', [1]);

    $this->put("/users/{$this->staff->id}", editPayload($this->staff, $partial))->assertSessionHasErrors($missing);
    expect($this->staff->schedules()->count())->toBe(1);
})->with([
    'date only' => [['effective_from' => '2026-12-14'], 'shift'],
    'no days off' => [['effective_from' => '2026-12-14', 'shift' => '08:00–16:00'], 'days_off'],
]);
