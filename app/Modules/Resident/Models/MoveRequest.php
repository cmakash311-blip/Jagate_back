<?php

namespace App\Modules\Resident\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\Resident;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MoveRequest extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'flat_id',
        'requested_by_user_id',
        'resident_id',
        'request_type',
        'preferred_date',
        'time_slot',
        'mover_company',
        'vehicle_number',
        'lift_required',
        'security_deposit_paise',
        'status',
        'reviewed_by_user_id',
        'reviewed_at',
        'review_remarks',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'preferred_date' => 'date',
            'lift_required' => 'boolean',
            'security_deposit_paise' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function resident(): BelongsTo
    {
        return $this->belongsTo(Resident::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
