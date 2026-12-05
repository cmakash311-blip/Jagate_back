<?php

namespace App\Modules\Accounting\Models;

use App\Core\Support\Money;
use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JournalEntryLine extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'journal_entry_id',
        'account_id',
        'debit_paise',
        'credit_paise',
        'line_memo',
    ];

    protected $appends = ['debit_inr', 'credit_inr'];

    protected function casts(): array
    {
        return [
            'debit_paise' => 'integer',
            'credit_paise' => 'integer',
        ];
    }

    public function getDebitInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->debit_paise);
    }

    public function getCreditInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->credit_paise);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AccountingAccount::class, 'account_id');
    }
}
