<?php

namespace App\Modules\Platform\Console;

use App\Models\User;
use App\Modules\Platform\Models\Role;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateSuperAdminCommand extends Command
{
    protected $signature = 'jagate:create-super-admin
        {--name= : Full name of the Super Admin}
        {--email= : Email address}
        {--phone= : Optional +91 mobile number}';

    protected $description = 'Create or promote a Super Admin platform user securely';

    public function handle(): int
    {
        $name = $this->option('name') ?: $this->ask('Full Name', 'Platform Owner');
        $email = strtolower(trim((string) ($this->option('email') ?: $this->ask('Email Address'))));
        $phone = $this->option('phone') ?: $this->ask('Mobile Number (optional, e.g. +919876543210)');
        $password = $this->secret('Password (min 12 characters)');

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
        ], [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:180'],
            'password' => ['required', Password::min(12)],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $role = Role::query()->where('scope', 'platform')->where('slug', 'super_admin')->first();
        if ($role === null) {
            $this->error('Platform roles not seeded. Run php artisan db:seed first.');

            return self::FAILURE;
        }

        $user = User::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'phone' => $phone ?: null,
                'password' => Hash::make($password),
                'user_type' => 'platform',
                'is_active' => true,
                'password_changed_at' => now(),
            ]
        );

        $user->roles()->syncWithoutDetaching([$role->id]);
        $this->info("Super Admin [{$user->email}] ready.");

        return self::SUCCESS;
    }
}
