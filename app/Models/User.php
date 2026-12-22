<?php

namespace App\Models;

use App\Services\Audit;
use App\Services\Notify;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $name
 * @property string $username
 * @property string $pin
 * @property bool $is_active
 * @property int $failed_pin_attempts
 * @property Carbon|null $locked_at
 * @property string|null $phone
 * @property string|null $photo_path
 * @property Carbon|null $last_login_at
 * @property Carbon|null $pin_changed_at
 * @property Carbon|null $deactivated_at
 * @property bool $must_change_pin
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'username', 'pin', 'is_active'])]
#[Hidden(['pin', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    public const MAX_PIN_ATTEMPTS = 5;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pin' => 'hashed',
            'is_active' => 'boolean',
            'locked_at' => 'datetime',
            'pin_locks' => 'integer',
            'last_login_at' => 'datetime',
            'pin_changed_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'must_change_pin' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Whatever sets a PIN or flips the account on/off keeps the dates the Users page shows.
        static::saving(function (self $user) {
            $user->isDirty('pin') && $user->pin_changed_at = now();
            $user->isDirty('is_active') && $user->deactivated_at = $user->is_active ? null : now();
        });
        // Unlocked by a PIN reset, the maple:unlock command or anything else: the "Account locked" item stops asking for action.
        static::updated(fn (self $user) => $user->wasChanged('locked_at') && $user->locked_at === null && Notify::done("locked:{$user->id}"));
    }

    /** @return HasMany<UserSchedule, $this> */
    public function schedules(): HasMany
    {
        return $this->hasMany(UserSchedule::class);
    }

    /**
     * The schedule in force on a calendar day: the history row with the latest effective_from on or before it.
     * Returns null when the user has no schedule at all (Attendance shows "—", never Absent), ['off' => true] on a day off
     * (Attendance shows Off), or ['start' => 'HH:MM', 'end' => 'HH:MM'] on a working day; an end before the start is a
     * night shift that ends the next day. Reads the loaded `schedules` relation, so eager-load it (`with('schedules')`) for many users.
     *
     * @return array{off: true}|array{start: string, end: string}|null
     */
    public function scheduleOn(CarbonImmutable $date): ?array
    {
        $row = $this->scheduleRowOn($date);
        if (! $row || $row->start === null) {
            return null;
        }

        return in_array($date->dayOfWeekIso, $row->days_off, true) ? ['off' => true] : ['start' => $row->start, 'end' => $row->end];
    }

    public function scheduleRowOn(CarbonImmutable $date): ?UserSchedule
    {
        return $this->schedules->filter(fn (UserSchedule $r) => $r->effective_from->toDateString() <= $date->toDateString())->sortByDesc(fn (UserSchedule $r) => $r->effective_from->toDateString())->first();
    }

    public function photoUrl(): ?string
    {
        return $this->photo_path ? Storage::disk('public')->url($this->photo_path) : null;
    }

    public function isOwner(): bool
    {
        return $this->hasRole('Owner');
    }

    /** "You cannot give what you do not have": Owner may grant anything, others only roles within their own permissions. */
    public function canGrant(Role $role): bool
    {
        return $this->isOwner()
            || ($role->name !== 'Owner' && $role->permissions->pluck('name')->diff($this->getAllPermissions()->pluck('name'))->isEmpty());
    }

    /** Non-Owners cannot touch an Owner or anyone whose role holds more than they do. */
    public function canManage(self $target): bool
    {
        return $this->isOwner() || $target->roles->every(fn (Role $r) => $this->canGrant($r));
    }

    public function verifyPin(string $pin): bool
    {
        return Hash::check($pin, $this->pin);
    }

    /** Minutes a lock lasts: the first in a row 15, later ones an hour. */
    public static function lockMinutes(int $locks): int
    {
        return $locks > 1 ? 60 : 15;
    }

    /** Locked by wrong PINs and not yet expired. */
    public function isLocked(): bool
    {
        return $this->locked_at !== null && $this->locked_at->copy()->addMinutes(self::lockMinutes($this->pin_locks))->isFuture();
    }

    /**
     * Sign-in and approver PIN check; errors go on $field. Sign-in: the 5th wrong PIN locks the account for a while (15 minutes, then an hour).
     * Approver: its own budget per name and client, so a cashier's wrong guesses never lock the Owner out of signing in.
     * With $approver, a user who still has a temporary PIN (must_change_pin) is refused even when the PIN is right.
     * Every path does one bcrypt and answers the same words, so neither timing nor text tells which usernames exist.
     *
     * @throws ValidationException
     */
    public static function attemptPin(string $username, string $pin, string $field, string $wrongMessage, bool $approver = false): self
    {
        $result = $approver ? self::approverPin($username, $pin) : self::signInPin($username, $pin);

        if ($result instanceof self) {
            if ($approver && $result->must_change_pin) {
                throw ValidationException::withMessages([$field => "{$result->name} has a temporary PIN and must choose their own at sign-in before approving."]);
            }

            return $result;
        }

        throw ValidationException::withMessages([
            $field => $result === 'locked' ? 'Too many wrong PINs. Try again later, or ask the Owner to reset the PIN.' : "$wrongMessage.",
        ]);
    }

    private static function signInPin(string $username, string $pin): self|string
    {
        // The row lock keeps parallel guesses from slipping past the attempt limit; the count commits before we throw.
        return DB::transaction(function () use ($username, $pin) {
            $user = self::where('username', $username)->lockForUpdate()->first();
            if (! $user) {
                // Keyed by the exact submitted string, like the case-sensitive lookup; counts and locks like a real account.
                Hash::make($pin);
                if (Cache::has("pin-lock:$username")) {
                    return 'locked';
                }
                Cache::add("pin-attempts:$username", 0, now()->addDays(30));
                if ((Cache::increment("pin-attempts:$username") ?: 1) < self::MAX_PIN_ATTEMPTS) {
                    return 'wrong';
                }
                Cache::forget("pin-attempts:$username");
                $locks = (int) Cache::get("pin-locks:$username", 0) + 1;
                Cache::put("pin-locks:$username", $locks, now()->addDays(30));
                Cache::put("pin-lock:$username", true, now()->addMinutes(self::lockMinutes($locks)));

                return 'locked';
            }
            $right = $user->verifyPin($pin); // checked even while locked, for constant timing
            if ($user->isLocked()) {
                return 'locked';
            }
            if ($user->locked_at) { // an expired lock: a fresh set of attempts
                $user->forceFill(['locked_at' => null, 'failed_pin_attempts' => 0]);
            }
            if (! $right) {
                $user->failed_pin_attempts++;
                if ($user->failed_pin_attempts < self::MAX_PIN_ATTEMPTS) {
                    $user->save();

                    return 'wrong';
                }
                $user->forceFill(['locked_at' => now(), 'pin_locks' => $user->pin_locks + 1])->save();
                Audit::log('auth.locked', $user, ['minutes' => self::lockMinutes($user->pin_locks)]);
                Notify::safely(fn () => Notify::event('account_locked', ['title' => "Account locked · {$user->name}", 'detail' => self::MAX_PIN_ATTEMPTS.' wrong PINs · '.self::lockMinutes($user->pin_locks).' min',
                    'subject' => "locked:{$user->id}", 'action' => ['label' => 'Reset PIN', 'url' => "/users?edit={$user->id}"]], "locked:{$user->id}:{$user->locked_at->timestamp}"));

                return 'locked';
            }
            $user->forceFill(['failed_pin_attempts' => 0, 'pin_locks' => 0, 'locked_at' => null])->save();

            return $user;
        });
    }

    /** Approver PIN: 5 wrong tries per name and client in 15 minutes, apart from the sign-in counter. */
    private static function approverPin(string $username, string $pin): self|string
    {
        $key = 'approver-pin:'.sha1($username.'|'.request()->ip());
        $user = self::where('username', $username)->first();
        $right = $user ? $user->verifyPin($pin) : (Hash::make($pin) && false);
        if (RateLimiter::tooManyAttempts($key, self::MAX_PIN_ATTEMPTS)) {
            return 'locked';
        }
        if (! $right) {
            RateLimiter::hit($key, 15 * 60);

            return 'wrong';
        }

        return $user;
    }
}
