<?php

namespace Tests\Feature\Society;

use App\Models\User;
use App\Modules\Platform\Models\Role;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\SubscriptionPlan;
use App\Modules\Platform\Models\UserSociety;
use App\Modules\Platform\Services\SubscriptionService;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Platform\CreatesPlatformUsers;

trait CreatesSocietyFixtures
{
    use CreatesPlatformUsers;

    /**
     * @return array{society: Society, admin: User}
     */
    protected function createOperationalSocietyWithAdmin(
        string $code = 'SOC1',
        string $adminEmail = 'admin@soc1.in',
        string $planSlug = 'standard',
    ): array {
        $plan = SubscriptionPlan::query()->where('slug', $planSlug)->firstOrFail();

        $society = Society::create([
            'name' => "Society {$code}",
            'code' => strtoupper($code),
            'address_line_1' => '100 Link Road',
            'city' => 'Pune',
            'state' => 'Maharashtra',
            'pin_code' => '411001',
            'contact_name' => 'Secretary',
            'contact_phone' => '+919876540001',
            'contact_email' => strtolower("contact@{$code}.in"),
            'status' => 'trial',
            'is_active' => true,
            'financial_year_start_month' => 4,
            'default_language' => 'en',
            'timezone' => 'Asia/Kolkata',
            'currency' => 'INR',
            'date_format' => 'd/m/Y',
        ]);

        app(SubscriptionService::class)->activate($society, $plan, 'monthly', null, null, false, 'Test activation', true);

        $role = Role::query()->where('scope', 'society')->where('slug', 'society_admin')->firstOrFail();

        $admin = User::create([
            'name' => "Admin {$code}",
            'email' => $adminEmail,
            'phone' => '+9198'.str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT),
            'password' => Hash::make('StrongPass!12345'),
            'user_type' => 'society',
            'is_active' => true,
        ]);

        UserSociety::create([
            'user_id' => $admin->id,
            'society_id' => $society->id,
            'role_id' => $role->id,
            'is_primary' => true,
            'status' => 'active',
        ]);

        return ['society' => $society, 'admin' => $admin];
    }
}
