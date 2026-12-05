<?php

namespace App\Modules\Operations\Models;

use App\Core\Support\Money;
use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Facility extends Model
{
    use BelongsToSociety;
    use SoftDeletes;

    protected $fillable = [
        'society_id',
        'name',
        'facility_type',
        'location',
        'capacity',
        'booking_fee_paise',
        'security_deposit_paise',
        'requires_approval',
        'open_time',
        'close_time',
        'rules',
        'is_active',
    ];

    protected $appends = [
        'booking_fee_inr',
        'security_deposit_inr',
    ];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'booking_fee_paise' => 'integer',
            'security_deposit_paise' => 'integer',
            'requires_approval' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function getBookingFeeInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->booking_fee_paise);
    }

    public function getSecurityDepositInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->security_deposit_paise);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(FacilityBooking::class)->orderByDesc('booking_date')->orderByDesc('id');
    }
}
