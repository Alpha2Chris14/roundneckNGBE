<?php

namespace App\Models;

use App\Services\Access\PermissionService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens, Notifiable, SoftDeletes;

    // type/status/google_id/etc are deliberately NOT mass-assignable.
    protected $fillable = ['name', 'email', 'password', 'phone', 'locale', 'marketing_opt_in'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'google_id'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'marketing_opt_in' => 'boolean',
            'must_change_password' => 'boolean',
            'two_factor_secret' => 'encrypted',
        ];
    }

    public function isStaff(): bool
    {
        return $this->type === 'staff';
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function hasPermission(string $permission): bool
    {
        if (! $this->isStaff()) {
            return false;
        }
        return app(PermissionService::class)->userHas($this, $permission);
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }
}
