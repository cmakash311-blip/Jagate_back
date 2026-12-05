<?php

namespace App\Modules\Accounting\Models;

use App\Core\Support\Money;
use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccountingAccount extends Model
{
    use BelongsToSociety;
    use SoftDeletes;

    protected $fillable = [
        'society_id',
        'code',
        'name',
        'account_type',
        'opening_balance_paise',
        'is_system',
        'is_active',
    ];

    protected $appends = ['opening_balance_inr'];

    protected function casts(): array
    {
        return [
            'opening_balance_paise' => 'integer',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function getOpeningBalanceInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->opening_balance_paise);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class, 'account_id');
    }
}
