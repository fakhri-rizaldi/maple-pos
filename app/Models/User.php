<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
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
}
