<?php

namespace App\Models;

use App\Modules\Platform\Models\Permission;
use App\Modules\Platform\Models\Role;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\UserSociety;
use App\Modules\Society\Models\UserDevice;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'user_type',
        'is_active',
        'otp_enabled',
        'password_changed_at',
        'last_login_at',
        'last_login_ip',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'is_active' => 'boolean',
            'otp_enabled' => 'boolean',
            'password' => 'hashed',
        ];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles')->withTimestamps();
    }

    public function platformRoles(): BelongsToMany
    {
        return $this->roles()->where('roles.scope', 'platform')->whereNull('roles.society_id');
    }

    public function userSocieties(): HasMany
    {
        return $this->hasMany(UserSociety::class);
    }

    public function devices(): HasMany
    {
        return $this->hasMany(UserDevice::class);
    }

    public function societies(): BelongsToMany
    {
        return $this->belongsToMany(Society::class, 'user_societies')
            ->withPivot(['role_id', 'is_primary', 'status', 'assigned_by'])
            ->withTimestamps();
    }

    public function hasAnyPlatformRole(): bool
    {
        if ($this->user_type !== 'platform' || ! $this->is_active) {
            return false;
        }

        return $this->platformRoles()->exists();
    }

    public function hasPlatformPermission(string $permissionSlug): bool
    {
        if (! $this->hasAnyPlatformRole()) {
            return false;
        }

        if ($this->platformRoles()->where('slug', 'super_admin')->exists()) {
            return true;
        }

        return $this->platformRoles()
            ->whereHas('permissions', fn ($q) => $q->where('slug', $permissionSlug))
            ->exists();
    }

    /**
     * @return array<int, string>
     */
    public function getPlatformPermissionSlugs(): array
    {
        if (! $this->hasAnyPlatformRole()) {
            return [];
        }

        $roles = $this->platformRoles()->with('permissions')->get();
        if ($roles->contains('slug', 'super_admin')) {
            return Permission::query()
                ->where('scope', 'platform')
                ->pluck('slug')
                ->all();
        }

        return $roles
            ->flatMap(fn (Role $role) => $role->permissions->pluck('slug'))
            ->unique()
            ->values()
            ->all();
    }

    public function resolveSocietyRole(int $societyId): ?Role
    {
        if (! $this->is_active) {
            return null;
        }

        $membership = $this->userSocieties()
            ->with('role.permissions')
            ->where('society_id', $societyId)
            ->where('status', 'active')
            ->first();

        if ($membership === null || $membership->role === null) {
            return null;
        }

        // Check whether the society customized this role slug
        $customRole = Role::query()
            ->with('permissions')
            ->where('scope', 'society')
            ->where('society_id', $societyId)
            ->where('slug', $membership->role->slug)
            ->first();

        return $customRole ?? $membership->role;
    }

    /**
     * @return array<int, string>
     */
    public function getSocietyPermissionSlugs(int $societyId): array
    {
        $role = $this->resolveSocietyRole($societyId);
        if ($role === null) {
            return [];
        }

        if ($role->slug === 'society_admin') {
            return Permission::query()
                ->where('scope', 'society')
                ->pluck('slug')
                ->all();
        }

        return $role->permissions->pluck('slug')->unique()->values()->all();
    }

    public function hasSocietyPermission(int $societyId, string $permissionSlug): bool
    {
        $role = $this->resolveSocietyRole($societyId);
        if ($role === null) {
            return false;
        }

        if ($role->slug === 'society_admin') {
            return true;
        }

        return $role->permissions->contains('slug', $permissionSlug);
    }
}
