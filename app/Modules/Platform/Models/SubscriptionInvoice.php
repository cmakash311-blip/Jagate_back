<?php

namespace App\Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionInvoice extends Model
{
    protected $fillable = [
        'invoice_number',
        'society_id',
        'subscription_id',
        'plan_id',
        'billing_period_start',
        'billing_period_end',
        'issue_date',
        'due_date',
        'subtotal_paise',
        'discount_paise',
        'tax_rate_bps',
        'tax_paise',
        'total_paise',
        'currency',
        'status',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'billing_period_start' => 'date',
            'billing_period_end' => 'date',
            'issue_date' => 'date',
            'due_date' => 'date',
            'subtotal_paise' => 'integer',
            'discount_paise' => 'integer',
            'tax_rate_bps' => 'integer',
            'tax_paise' => 'integer',
            'total_paise' => 'integer',
        ];
    }

    public function society(): BelongsTo
    {
        return $this->belongsTo(Society::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }
}
