<?php

namespace App\Modules\Accounting\Models;

use App\Core\Support\Money;
use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Asset extends Model
{
    use BelongsToSociety;
    use SoftDeletes;

    protected $fillable = [
        'society_id',
        'vendor_id',
        'asset_code',
        'name',
        'category',
        'location',
        'purchase_date',
        'purchase_cost_paise',
        'warranty_until',
        'amc_valid_until',
        'amc_amount_paise',
        'next_service_date',
        'status',
        'notes',
    ];

    protected $appends = ['purchase_cost_inr', 'amc_amount_inr'];

    protected function casts(): array
    {
        return [
            'purchase_date' => 'date:Y-m-d',
            'warranty_until' => 'date:Y-m-d',
            'amc_valid_until' => 'date:Y-m-d',
            'next_service_date' => 'date:Y-m-d',
            'purchase_cost_paise' => 'integer',
            'amc_amount_paise' => 'integer',
        ];
    }

    public function getPurchaseCostInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->purchase_cost_paise);
    }

    public function getAmcAmountInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->amc_amount_paise);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }
}
