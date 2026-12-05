<?php

namespace App\Modules\Accounting\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Vendor extends Model
{
    use BelongsToSociety;
    use SoftDeletes;

    protected $fillable = [
        'society_id',
        'vendor_code',
        'name',
        'contact_person',
        'phone',
        'email',
        'category',
        'pan_number',
        'gstin',
        'tds_rate_bps',
        'bank_account_last4',
        'bank_ifsc',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'tds_rate_bps' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
