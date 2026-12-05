<?php

namespace App\Modules\Community\Models;

use App\Core\Support\Money;
use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SocietyEvent extends Model
{
    use BelongsToSociety;
    use SoftDeletes;

    protected $fillable = [
        'society_id',
        'organizer_user_id',
        'title',
        'category',
        'description',
        'venue',
        'starts_at',
        'ends_at',
        'budget_paise',
        'actual_expense_paise',
        'entry_fee_paise',
        'max_attendees',
        'rsvp_count',
        'status',
    ];

    protected $appends = ['budget_inr', 'actual_expense_inr', 'entry_fee_inr'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'budget_paise' => 'integer',
            'actual_expense_paise' => 'integer',
            'entry_fee_paise' => 'integer',
            'max_attendees' => 'integer',
            'rsvp_count' => 'integer',
        ];
    }

    public function getBudgetInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->budget_paise);
    }

    public function getActualExpenseInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->actual_expense_paise);
    }

    public function getEntryFeeInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->entry_fee_paise);
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_user_id');
    }

    public function rsvps(): HasMany
    {
        return $this->hasMany(EventRsvp::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(EventExpense::class)->orderByDesc('spent_on')->orderByDesc('id');
    }
}
