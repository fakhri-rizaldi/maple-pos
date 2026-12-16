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
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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

    /**
     * Sign-in and approver PIN check: a wrong PIN counts, the 5th locks the account; errors go on $field.
     * With $approver, a user who still has a temporary PIN (must_change_pin) is refused even when the PIN is right.
     *
     * @throws ValidationException
     */
    public static function attemptPin(string $username, string $pin, string $field, string $wrongMessage, bool $approver = false): self
    {
        // The row lock keeps parallel guesses from slipping past the attempt limit; the count commits before we throw.
        $result = DB::transaction(function () use ($username, $pin) {
            $user = self::where('username', $username)->lockForUpdate()->first();
            if (! $user) {
                // The key is the exact submitted string, matching the case-sensitive lookup above. Same bcrypt cost, counter and wording as a wrong PIN, so neither timing nor text reveals which usernames exist.
                Hash::make($pin);
                $key = 'pin-attempts:'.$username;
                Cache::add($key, 0, now()->addDay());
                $failed = Cache::increment($key) ?: 1; // false if the key expired between add and increment

                return $failed >= self::MAX_PIN_ATTEMPTS ? 'locked' : self::MAX_PIN_ATTEMPTS - $failed;
            }
            if ($user->locked_at) {
                return 'locked';
            }
            if (! $user->verifyPin($pin)) {
                $user->increment('failed_pin_attempts');
                if ($user->failed_pin_attempts >= self::MAX_PIN_ATTEMPTS) {
                    $user->forceFill(['locked_at' => now()])->save();
                    Audit::log('auth.locked', $user);
                    Notify::safely(fn () => Notify::event('account_locked', ['title' => "Account locked · {$user->name}", 'detail' => self::MAX_PIN_ATTEMPTS.' wrong PINs',
                        'subject' => "locked:{$user->id}", 'action' => ['label' => 'Reset PIN', 'url' => "/users?edit={$user->id}"]], "locked:{$user->id}:{$user->locked_at->timestamp}"));

                    return 'locked';
                }

                return self::MAX_PIN_ATTEMPTS - $user->failed_pin_attempts;
            }
            $user->forceFill(['failed_pin_attempts' => 0])->save();

            return $user;
        });

        if ($result instanceof self) {
            if ($approver && $result->must_change_pin) {
                throw ValidationException::withMessages([$field => "{$result->name} has a temporary PIN and must choose their own at sign-in before approving."]);
            }

            return $result;
        }

        throw ValidationException::withMessages([
            $field => $result === 'locked'
                ? 'Account locked. Ask the Owner to reset your PIN.'
                : "$wrongMessage. $result ".Str::plural('attempt', $result).' left.',
        ]);
    }
}
