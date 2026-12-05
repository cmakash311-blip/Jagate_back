<?php

namespace App\Modules\Billing\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentTransaction extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'invoice_id',
        'payment_id',
        'gateway',
        'gateway_order_id',
        'gateway_payment_id',
        'idempotency_key',
        'amount_paise',
        'status',
        'verified_signature',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'amount_paise' => 'integer',
            'verified_signature' => 'boolean',
            'payload' => 'array',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(MaintenanceInvoice::class, 'invoice_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(MaintenancePayment::class, 'payment_id');
    }
}
