<?php

namespace App\Modules\Operations\Models;

use App\Core\Support\Money;
use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use App\Modules\Society\Models\Flat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FacilityBooking extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'facility_id',
        'flat_id',
        'booked_by_user_id',
        'booking_code',
        'booking_date',
        'start_time',
        'end_time',
        'guests_count',
        'fee_paise',
        'purpose',
        'status',
        'reviewed_by_user_id',
        'reviewed_at',
        'review_remarks',
    ];

    protected $appends = [
        'fee_inr',
    ];

    protected function casts(): array
    {
        return [
            'booking_date' => 'date:Y-m-d',
            'guests_count' => 'integer',
            'fee_paise' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function getFeeInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->fee_paise);
    }

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class);
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    public function bookedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'booked_by_user_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
