<?php

namespace Database\Seeders;

use App\Modules\Platform\Models\PlatformSetting;
use Illuminate\Database\Seeder;

class PlatformSettingsSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            ['group' => 'general', 'key' => 'platform_name', 'value' => 'JAGate', 'value_type' => 'string', 'description' => 'Platform display name'],
            ['group' => 'general', 'key' => 'default_timezone', 'value' => 'Asia/Kolkata', 'value_type' => 'string', 'description' => 'Default timezone'],
            ['group' => 'general', 'key' => 'default_currency', 'value' => 'INR', 'value_type' => 'string', 'description' => 'Default currency'],
            ['group' => 'general', 'key' => 'default_date_format', 'value' => 'd/m/Y', 'value_type' => 'string', 'description' => 'Default Indian date format'],
            ['group' => 'auth', 'key' => 'platform_otp_required', 'value' => 'false', 'value_type' => 'boolean', 'description' => 'Require OTP verification for Super Admin login'],
            ['group' => 'auth', 'key' => 'otp_expiry_minutes', 'value' => '10', 'value_type' => 'integer', 'description' => 'OTP validity duration in minutes'],
            ['group' => 'billing', 'key' => 'default_grace_period_days', 'value' => '7', 'value_type' => 'integer', 'description' => 'Default subscription grace period in days'],
            ['group' => 'billing', 'key' => 'subscription_gst_rate_bps', 'value' => '1800', 'value_type' => 'integer', 'description' => 'Default GST rate in basis points (1800 = 18%)'],
            ['group' => 'billing', 'key' => 'expiry_reminder_days_before', 'value' => '7', 'value_type' => 'integer', 'description' => 'Days before subscription expiry to send reminders'],
            ['group' => 'general', 'key' => 'maintenance_mode', 'value' => 'false', 'value_type' => 'boolean', 'description' => 'Global platform maintenance flag'],
        ];

        foreach ($settings as $setting) {
            PlatformSetting::query()->updateOrCreate(['key' => $setting['key']], $setting);
        }
    }
}
