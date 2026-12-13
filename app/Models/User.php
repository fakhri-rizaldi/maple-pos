<?php

namespace App\Models;

use App\Services\Audit;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
        ];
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
     *
     * @throws ValidationException
     */
    public static function attemptPin(string $username, string $pin, string $field, string $wrongMessage): self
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

                    return 'locked';
                }

                return self::MAX_PIN_ATTEMPTS - $user->failed_pin_attempts;
            }
            $user->forceFill(['failed_pin_attempts' => 0])->save();

            return $user;
        });

        if ($result instanceof self) {
            return $result;
        }

        throw ValidationException::withMessages([
            $field => $result === 'locked'
                ? 'Account locked. Ask the Owner to reset your PIN.'
                : "$wrongMessage. $result ".Str::plural('attempt', $result).' left.',
        ]);
    }
}
