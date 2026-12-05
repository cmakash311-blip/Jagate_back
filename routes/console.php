<?php

use App\Models\User;
use App\Modules\Platform\Models\Role;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('jagate:bootstrap-admin', function () {
    $email = env('BOOTSTRAP_SUPER_ADMIN_EMAIL');
    $password = env('BOOTSTRAP_SUPER_ADMIN_PASSWORD');

    if (empty($email) || empty($password)) {
        return;
    }

    if (User::query()->where('user_type', 'platform')->exists()) {
        return;
    }

    $role = Role::query()->where('scope', 'platform')->where('slug', 'super_admin')->first();
    if ($role === null) {
        return;
    }

    $user = User::create([
        'name' => env('BOOTSTRAP_SUPER_ADMIN_NAME', 'Platform Owner'),
        'email' => $email,
        'phone' => env('BOOTSTRAP_SUPER_ADMIN_PHONE', '+919999999999'),
        'password' => Hash::make($password),
        'user_type' => 'platform',
        'is_active' => true,
    ]);

    $user->roles()->attach($role->id);
    $this->info("Bootstrapped Super Admin account: {$email}");
})->purpose('Bootstrap initial Super Admin user from environment variables when none exists');
