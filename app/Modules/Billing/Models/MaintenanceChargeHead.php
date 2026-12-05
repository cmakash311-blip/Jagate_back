<?php

namespace App\Modules\Billing\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;

class MaintenanceChargeHead extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'name',
        'code',
        'calculation_mode',
        'amount_paise',
        'gst_applicable',
        'gst_rate_bps',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'amount_paise' => 'integer',
            'gst_applicable' => 'boolean',
            'gst_rate_bps' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
