<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements \Filament\Models\Contracts\FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, \Spatie\Permission\Traits\HasRoles;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
    public const MANAGER_ROLES = ['Super Admin', 'Branch Manager'];

    /**
     * Manager/admin access. Granted by role or by ADMIN_EMAILS.
     * Bootstrap: while no account holds a manager role yet, staff with no role at all
     * keep access so the owner is not locked out; run `php artisan staff:make-admin`.
     */
    public function isManager(): bool
    {
        if ($this->hasAnyRole(self::MANAGER_ROLES)) {
            return true;
        }
        if (in_array(strtolower((string) $this->email), config('auth.admin_emails', []), true)) {
            return true;
        }
        if ($this->roles()->count() === 0
            && !\Spatie\Permission\Models\Role::whereIn('name', self::MANAGER_ROLES)->whereHas('users')->exists()
            && empty(config('auth.admin_emails'))) {
            \Illuminate\Support\Facades\Log::warning('Admin bootstrap access used: assign the Super Admin role', ['user_id' => $this->id]);
            return true;
        }

        return false;
    }

    /** Filament admin panel (/admin): managers only. */
    public function canAccessPanel(\Filament\Panel $panel): bool
    {
        return $this->isManager();
    }
}
