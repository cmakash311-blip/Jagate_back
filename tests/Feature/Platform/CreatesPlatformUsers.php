<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Platform\Models\Role;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Hash;

trait CreatesPlatformUsers
{
    protected function seedPlatform(): void
    {
        $this->seed(DatabaseSeeder::class);
    }

    protected function createSuperAdmin(string $email = 'owner@jagate.in', string $password = 'StrongPass!12345'): User
    {
        $role = Role::query()->where('scope', 'platform')->where('slug', 'super_admin')->firstOrFail();

        $user = User::create([
            'name' => 'Platform Owner',
            'email' => $email,
            'phone' => '+919876543210',
            'password' => Hash::make($password),
            'user_type' => 'platform',
            'is_active' => true,
        ]);

        $user->roles()->attach($role->id);

        return $user;
    }

    protected function createPlatformStaff(string $roleSlug, string $email): User
    {
        $role = Role::query()->where('scope', 'platform')->where('slug', $roleSlug)->firstOrFail();

        $user = User::create([
            'name' => 'Staff '.$roleSlug,
            'email' => $email,
            'password' => Hash::make('StrongPass!12345'),
            'user_type' => 'platform',
            'is_active' => true,
        ]);

        $user->roles()->attach($role->id);

        return $user;
    }

    protected function createSocietyUser(string $email = 'resident@society.in'): User
    {
        return User::create([
            'name' => 'Society User',
            'email' => $email,
            'phone' => '+919988776655',
            'password' => Hash::make('StrongPass!12345'),
            'user_type' => 'society',
            'is_active' => true,
        ]);
    }
}
