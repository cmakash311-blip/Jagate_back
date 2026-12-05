<?php

namespace App\Modules\Community\Models;

use App\Core\Support\Money;
use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventExpense extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'society_event_id',
        'title',
        'amount_paise',
        'spent_on',
        'recorded_by_user_id',
        'notes',
    ];

    protected $appends = ['amount_inr'];

    protected function casts(): array
    {
        return [
            'amount_paise' => 'integer',
            'spent_on' => 'date:Y-m-d',
        ];
    }

    public function getAmountInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->amount_paise);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(SocietyEvent::class, 'society_event_id');
    }
}
