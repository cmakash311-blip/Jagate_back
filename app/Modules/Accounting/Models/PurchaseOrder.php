<?php

namespace App\Modules\Accounting\Models;

use App\Core\Support\Money;
use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrder extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'vendor_id',
        'po_number',
        'order_date',
        'expected_date',
        'subtotal_paise',
        'gst_paise',
        'total_paise',
        'status',
        'grn_received_at',
        'notes',
        'created_by_user_id',
    ];

    protected $appends = ['total_inr'];

    protected function casts(): array
    {
        return [
            'order_date' => 'date:Y-m-d',
            'expected_date' => 'date:Y-m-d',
            'subtotal_paise' => 'integer',
            'gst_paise' => 'integer',
            'total_paise' => 'integer',
            'grn_received_at' => 'datetime',
        ];
    }

    public function getTotalInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->total_paise);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }
}
