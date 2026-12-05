<?php

namespace App\Modules\Society\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model
{
    use BelongsToSociety, SoftDeletes;

    protected $fillable = [
        'society_id',
        'flat_id',
        'owner_resident_id',
        'resident_id',
        'agreement_number',
        'monthly_rent_paise',
        'security_deposit_paise',
        'lease_start_date',
        'lease_end_date',
        'actual_move_out_date',
        'approval_status',
        'approved_at',
        'approved_by',
        'police_verification_status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'monthly_rent_paise' => 'integer',
            'security_deposit_paise' => 'integer',
            'lease_start_date' => 'date',
            'lease_end_date' => 'date',
            'actual_move_out_date' => 'date',
            'approved_at' => 'datetime',
        ];
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    public function ownerResident(): BelongsTo
    {
        return $this->belongsTo(Resident::class, 'owner_resident_id');
    }

    public function resident(): BelongsTo
    {
        return $this->belongsTo(Resident::class, 'resident_id');
    }
}
