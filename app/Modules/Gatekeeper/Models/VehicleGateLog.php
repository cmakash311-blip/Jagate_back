<?php

namespace App\Modules\Gatekeeper\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\Vehicle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehicleGateLog extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'gate_id',
        'flat_id',
        'vehicle_id',
        'vehicle_number',
        'vehicle_type',
        'driver_type',
        'status',
        'entered_at',
        'exited_at',
        'logged_by_user_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'entered_at' => 'datetime',
            'exited_at' => 'datetime',
        ];
    }

    public function gate(): BelongsTo
    {
        return $this->belongsTo(Gate::class);
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function loggedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'logged_by_user_id');
    }
}
