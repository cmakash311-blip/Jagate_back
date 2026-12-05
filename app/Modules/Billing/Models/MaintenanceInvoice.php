<?php

namespace App\Modules\Billing\Models;

use App\Core\Traits\BelongsToSociety;
use App\Modules\Society\Models\Flat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MaintenanceInvoice extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'flat_id',
        'invoice_number',
        'billing_month',
        'period_start',
        'period_end',
        'issue_date',
        'due_date',
        'subtotal_paise',
        'tax_paise',
        'late_fee_paise',
        'discount_paise',
        'total_paise',
        'paid_paise',
        'balance_paise',
        'status',
        'line_items',
        'notes',
        'generated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'issue_date' => 'date',
            'due_date' => 'date',
            'subtotal_paise' => 'integer',
            'tax_paise' => 'integer',
            'late_fee_paise' => 'integer',
            'discount_paise' => 'integer',
            'total_paise' => 'integer',
            'paid_paise' => 'integer',
            'balance_paise' => 'integer',
            'line_items' => 'array',
        ];
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(MaintenancePayment::class, 'invoice_id');
    }
}
