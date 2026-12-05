<?php

namespace App\Modules\Accounting\Models;

use App\Core\Support\Money;
use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SocietyExpense extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'vendor_id',
        'expense_account_id',
        'payment_account_id',
        'expense_number',
        'expense_date',
        'bill_number',
        'description',
        'base_amount_paise',
        'gst_paise',
        'tds_paise',
        'net_payable_paise',
        'status',
        'journal_entry_id',
        'submitted_by_user_id',
        'approved_by_user_id',
        'paid_at',
    ];

    protected $appends = ['net_payable_inr'];

    protected function casts(): array
    {
        return [
            'expense_date' => 'date:Y-m-d',
            'base_amount_paise' => 'integer',
            'gst_paise' => 'integer',
            'tds_paise' => 'integer',
            'net_payable_paise' => 'integer',
            'paid_at' => 'datetime',
        ];
    }

    public function getNetPayableInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->net_payable_paise);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(AccountingAccount::class, 'expense_account_id');
    }

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(AccountingAccount::class, 'payment_account_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }
}
