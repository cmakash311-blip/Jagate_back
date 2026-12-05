<?php

namespace App\Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionPlan extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'description',
        'monthly_price_paise',
        'yearly_price_paise',
        'trial_days',
        'max_flats',
        'max_users',
        'max_storage_mb',
        'modules',
        'feature_limits',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'monthly_price_paise' => 'integer',
            'yearly_price_paise' => 'integer',
            'trial_days' => 'integer',
            'max_flats' => 'integer',
            'max_users' => 'integer',
            'max_storage_mb' => 'integer',
            'modules' => 'array',
            'feature_limits' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
