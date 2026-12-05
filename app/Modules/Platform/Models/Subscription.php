<?php

namespace App\Modules\Platform\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subscription extends Model
{
    protected $fillable = [
        'society_id',
        'plan_id',
        'billing_cycle',
        'status',
        'payment_status',
        'renewal_status',
        'auto_renew',
        'amount_paise',
        'starts_at',
        'ends_at',
        'grace_period_days',
        'grace_ends_at',
        'cancelled_at',
        'suspended_at',
        'expiry_reminder_sent_at',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'auto_renew' => 'boolean',
            'amount_paise' => 'integer',
            'grace_period_days' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'grace_ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'suspended_at' => 'datetime',
            'expiry_reminder_sent_at' => 'datetime',
        ];
    }

    public function society(): BelongsTo
    {
        return $this->belongsTo(Society::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(SubscriptionInvoice::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    public function isCurrentlyUsable(): bool
    {
        if (in_array($this->status, ['suspended', 'cancelled', 'expired'], true)) {
            return false;
        }

        $now = now();
        if ($this->ends_at === null) {
            return true;
        }

        if ($this->ends_at->greaterThanOrEqualTo($now)) {
            return true;
        }

        if ($this->grace_ends_at !== null && $this->grace_ends_at->greaterThanOrEqualTo($now)) {
            return true;
        }

        return false;
    }
}
