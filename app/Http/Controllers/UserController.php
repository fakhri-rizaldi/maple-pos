<?php

namespace App\Http\Controllers;

use App\Models\ParameterValue;
use App\Models\User;
use App\Models\UserSchedule;
use App\Services\AttendanceService;
use App\Services\Audit;
use App\Services\BusinessDay;
use App\Services\Customers;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

/** Everything here needs master.users; the schedule fields (shift, days_off, effective_from) also need staff.shifts, enforced in update(). */
class UserController extends Controller
{
    public function index(Request $request): Response
    {
        $today = BusinessDay::date();
        $users = User::with(['roles', 'schedules'])->orderBy('id')->get();
        $in = AttendanceService::openUserIds();

        return Inertia::render('users/index', [
            'users' => $users->map(function (User $u) use ($today) {
                $schedule = $u->scheduleRowOn($today);

                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'username' => $u->username,
                    'since' => $u->created_at->format('j M Y'),
                    'role' => $u->roles->first()?->name,
                    'is_active' => $u->is_active,
                    'locked' => $u->isLocked(),
                    'locked_at' => $u->locked_at?->isToday() ? 'today at '.$u->locked_at->format('H:i') : $u->locked_at?->format('\o\n j M \a\t H:i'),
                    'failed_pin_attempts' => $u->failed_pin_attempts,
                    'phone' => Customers::format($u->phone),
                    'photo_url' => $u->photoUrl(),
                    // The default shift in force today ("—" when the user has none); days off are kept even on a day off.
                    'shift' => $schedule?->start ? "{$schedule->start}–{$schedule->end}" : null,
                    'days_off' => $schedule?->start ? $schedule->days_off : [],
                    'last_sign_in' => $this->lastSignIn($u->last_login_at),
                    'inactive_since' => $u->deactivated_at?->format('j M Y'),
                    'pin_changed' => $u->pin_changed_at?->format('j M Y'),
                    'must_change_pin' => $u->must_change_pin,
                ];
            }),
            // Clocked in right now: first names for the "On shift now" card.
            'on_shift' => $users->filter(fn (User $u) => in_array($u->id, $in, true))->map(fn (User $u) => strtok($u->name, ' '))->values(),
            'roles' => Role::orderByRaw("name = 'Owner' desc")->orderBy('id')->pluck('name'),
            'shifts' => ParameterValue::options('shift_template'),
            'today' => $today->toDateString(),
            'edit' => $request->integer('edit') ?: null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:50', 'alpha_dash:ascii', Rule::unique('users', 'username')],
            'role' => ['required', Rule::exists('roles', 'name')],
            'pin' => ['required', 'digits:6'],
            'phone' => $this->phoneRule(),
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        abort_unless($request->user()->canGrant(Role::findByName($data['role'])), 403);

        $photo = $request->hasFile('photo') ? $request->file('photo')->store('avatars', 'public') : null;
        try {
            $user = User::create(['name' => $data['name'], 'username' => $data['username'], 'pin' => $data['pin']]);
            $user->forceFill(['phone' => Customers::normalizePhone($data['phone'] ?? null), 'photo_path' => $photo])->save();
            $user->assignRole($data['role']);
        } catch (\Throwable $e) {
            $photo && Storage::disk('public')->delete($photo);
            throw $e;
        }
        Audit::log('user.created', $user, ['role' => $data['role']]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'User added']);

        return back();
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $schedule = $request->hasAny(['shift', 'days_off', 'effective_from']);
        abort_if($schedule && ! $request->user()->can('staff.shifts'), 403, 'You cannot change shifts.');

        $current = $user->scheduleRowOn(BusinessDay::date());
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:50', 'alpha_dash:ascii', Rule::unique('users', 'username')->ignore($user)],
            'role' => ['required', Rule::exists('roles', 'name')],
            'is_active' => ['required', 'boolean'],
            'phone' => $this->phoneRule(),
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_photo' => ['sometimes', 'boolean'],
            // All three travel together: a partial payload must not clear the shift or the days off.
            'shift' => [Rule::when($schedule, 'present'), 'nullable', 'string', 'max:20', ParameterValue::rule('shift_template', $current?->start ? "{$current->start}–{$current->end}" : null)],
            'days_off' => [Rule::when($schedule, 'present'), 'nullable', 'array', 'max:7'],
            'days_off.*' => ['integer', 'between:1,7', 'distinct'],
            'effective_from' => [Rule::requiredIf($schedule), 'date_format:Y-m-d', 'after_or_equal:'.BusinessDay::date()->toDateString()],
        ]);
        abort_unless($request->user()->canManage($user) && $request->user()->canGrant(Role::findByName($data['role'])), 403);
        abort_if($this->isLastOwner($user) && ($data['role'] !== 'Owner' || ! $data['is_active']), 403, 'Keep at least one active Owner.');

        $wasActive = $user->is_active;
        $newPhoto = $request->hasFile('photo') ? $request->file('photo')->store('avatars', 'public') : null;
        $oldPhoto = $user->photo_path;
        $photoChange = $newPhoto || ($data['remove_photo'] ?? false);
        try {
            DB::transaction(function () use ($request, $user, $data, $newPhoto, $photoChange, $schedule) {
                $user->update(['name' => $data['name'], 'username' => $data['username'], 'is_active' => $data['is_active']]);
                $user->forceFill(($request->has('phone') ? ['phone' => Customers::normalizePhone($data['phone'] ?? null)] : []) + ($photoChange ? ['photo_path' => $newPhoto] : []))->save();
                $user->syncRoles($data['role']);
                $schedule && $this->saveSchedule($user, $data);
            });
        } catch (\Throwable $e) {
            $newPhoto && Storage::disk('public')->delete($newPhoto);
            throw $e;
        }
        // The old file goes only after the commit, so a rollback never loses it.
        $photoChange && $oldPhoto && Storage::disk('public')->delete($oldPhoto);

        Audit::log('user.updated', $user, ['role' => $data['role'], 'is_active' => $data['is_active']]);
        $wasActive !== $user->is_active && Audit::log($user->is_active ? 'user.reactivated' : 'user.deactivated', $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'User saved']);

        return back();
    }

    /** Sets a new PIN and unlocks the account; optionally makes the user pick their own PIN at the next sign-in. */
    public function resetPin(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->canManage($user), 403);
        $data = $request->validate(['pin' => ['required', 'digits:6'], 'must_change' => ['sometimes', 'boolean']]);
        // Resetting your own PIN to a temporary one would only lock yourself behind a screen you already know the answer to.
        $must = ($data['must_change'] ?? false) && $user->isNot($request->user());
        $wasLocked = $user->isLocked();

        $user->forceFill(['pin' => $data['pin'], 'must_change_pin' => $must, 'failed_pin_attempts' => 0, 'pin_locks' => 0, 'locked_at' => null])->save();
        // Whoever knew the old PIN loses the sessions it opened (the Owner resetting their own PIN keeps this one).
        DB::table('sessions')->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();
        Audit::log('user.pin_reset', $user, ['must_change' => $must]);
        $wasLocked && Audit::log('user.unlocked', $user, ['via' => 'reset_pin']);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'PIN reset']);

        return back();
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->canManage($user), 403);
        abort_if($this->isLastOwner($user), 403, 'Keep at least one active Owner.');

        $user->update(['is_active' => false]);
        Audit::log('user.deactivated', $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'User deactivated']);

        return back();
    }

    /**
     * Adds (or replaces, for the same date) the history row that starts on effective_from. Earlier rows are never touched,
     * and an unchanged schedule writes nothing. Without a shift the days off are meaningless, so they are dropped.
     */
    private function saveSchedule(User $user, array $data): void
    {
        $times = ($data['shift'] ?? null) ? ParameterValue::shiftTimes($data['shift']) : null;
        $off = $times ? collect($data['days_off'] ?? [])->map(fn ($d) => (int) $d)->unique()->sort()->values()->all() : [];
        $date = CarbonImmutable::parse($data['effective_from'], 'Asia/Jakarta');

        $inForce = $user->load('schedules')->scheduleRowOn($date);
        $same = $inForce
            ? $inForce->start === ($times[0] ?? null) && $inForce->end === ($times[1] ?? null) && $inForce->days_off === $off
            : $times === null;
        if ($same) {
            return;
        }

        UserSchedule::updateOrCreate(['user_id' => $user->id, 'effective_from' => $date->toDateString()], ['start' => $times[0] ?? null, 'end' => $times[1] ?? null, 'days_off' => $off]);
        Audit::log('user.schedule_changed', $user, ['effective_from' => $date->toDateString(), 'shift' => $times ? "{$times[0]}–{$times[1]}" : null, 'days_off' => $off]);
    }

    private function phoneRule(): array
    {
        return ['nullable', 'string', 'max:30', fn ($a, $v, $fail) => $v === null || $v === '' || preg_match(Customers::PHONE_RULE, preg_replace('/[\s\-]+/', '', $v)) || $fail('Enter a valid phone number.')];
    }

    /** "Today, 07:52", "Yesterday, 15:55", otherwise "1 Nov 2026"; null when never recorded. */
    private function lastSignIn(?\Carbon\CarbonInterface $at): ?string
    {
        return match (true) {
            $at === null => null,
            $at->isToday() => 'Today, '.$at->format('H:i'),
            $at->isYesterday() => 'Yesterday, '.$at->format('H:i'),
            default => $at->format('j M Y'),
        };
    }

    private function isLastOwner(User $user): bool
    {
        return $user->hasRole('Owner') && User::role('Owner')->where('is_active', true)->whereKeyNot($user->id)->doesntExist();
    }
}
