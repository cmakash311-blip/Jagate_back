<?php

namespace App\Modules\Operations\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\Resident;
use App\Modules\Society\Models\Vehicle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ParkingAllocation extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'parking_slot_id',
        'flat_id',
        'vehicle_id',
        'resident_id',
        'allocation_type',
        'allocated_from',
        'allocated_until',
        'status',
        'allocated_by_user_id',
        'released_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'allocated_from' => 'datetime',
            'allocated_until' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function slot(): BelongsTo
    {
        return $this->belongsTo(ParkingSlot::class, 'parking_slot_id');
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function resident(): BelongsTo
    {
        return $this->belongsTo(Resident::class);
    }

    public function allocatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'allocated_by_user_id');
    }
}
