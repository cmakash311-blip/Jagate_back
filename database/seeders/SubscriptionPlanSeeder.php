<?php

namespace Database\Seeders;

use App\Modules\Platform\Models\SubscriptionPlan;
use Illuminate\Database\Seeder;

class SubscriptionPlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'name' => 'Free',
                'slug' => 'free',
                'description' => 'Starter plan for small residential societies up to 25 flats.',
                'monthly_price_paise' => 0,
                'yearly_price_paise' => 0,
                'trial_days' => 0,
                'max_flats' => 25,
                'max_users' => 100,
                'max_storage_mb' => 250,
                'modules' => ['gatekeeper', 'resident_app', 'notices'],
                'feature_limits' => ['max_gates' => 1, 'sms_enabled' => false, 'whatsapp_enabled' => false],
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'name' => 'Standard',
                'slug' => 'standard',
                'description' => 'Core security, resident app, billing, and complaint management.',
                'monthly_price_paise' => 249900, // ₹2,499.00/mo
                'yearly_price_paise' => 2499000, // ₹24,990.00/yr
                'trial_days' => 14,
                'max_flats' => 150,
                'max_users' => 750,
                'max_storage_mb' => 2048,
                'modules' => ['gatekeeper', 'resident_app', 'billing', 'complaints', 'notices', 'parking'],
                'feature_limits' => ['max_gates' => 3, 'sms_enabled' => true, 'whatsapp_enabled' => false],
                'is_active' => true,
                'sort_order' => 2,
            ],
            [
                'name' => 'Premium',
                'slug' => 'premium',
                'description' => 'Full society operations including accounting, facilities, and community.',
                'monthly_price_paise' => 599900, // ₹5,999.00/mo
                'yearly_price_paise' => 5999000, // ₹59,990.00/yr
                'trial_days' => 14,
                'max_flats' => 500,
                'max_users' => 2500,
                'max_storage_mb' => 10240,
                'modules' => ['gatekeeper', 'resident_app', 'billing', 'complaints', 'notices', 'parking', 'facilities', 'accounting', 'community'],
                'feature_limits' => ['max_gates' => 8, 'sms_enabled' => true, 'whatsapp_enabled' => true],
                'is_active' => true,
                'sort_order' => 3,
            ],
            [
                'name' => 'Enterprise',
                'slug' => 'enterprise',
                'description' => 'Large townships and multi-tower communities with unlimited scale.',
                'monthly_price_paise' => 1499900, // ₹14,999.00/mo
                'yearly_price_paise' => 14999000, // ₹1,49,990.00/yr
                'trial_days' => 30,
                'max_flats' => null,
                'max_users' => null,
                'max_storage_mb' => 51200,
                'modules' => ['gatekeeper', 'resident_app', 'billing', 'complaints', 'notices', 'parking', 'facilities', 'accounting', 'community', 'hardware_api'],
                'feature_limits' => ['max_gates' => null, 'sms_enabled' => true, 'whatsapp_enabled' => true, 'priority_sla' => true],
                'is_active' => true,
                'sort_order' => 4,
            ],
        ];

        foreach ($plans as $plan) {
            SubscriptionPlan::query()->updateOrCreate(['slug' => $plan['slug']], $plan);
        }
    }
}
