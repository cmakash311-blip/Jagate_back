<?php

namespace App\Modules\Accounting\Models;

use App\Core\Support\Money;
use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JournalEntry extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'voucher_number',
        'voucher_type',
        'entry_date',
        'narration',
        'reference_type',
        'reference_id',
        'total_debit_paise',
        'total_credit_paise',
        'status',
        'created_by_user_id',
        'reversed_entry_id',
    ];

    protected $appends = ['total_amount_inr'];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date:Y-m-d',
            'total_debit_paise' => 'integer',
            'total_credit_paise' => 'integer',
        ];
    }

    public function getTotalAmountInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->total_debit_paise);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class)->orderBy('id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
