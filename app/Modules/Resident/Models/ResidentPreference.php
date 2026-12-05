<?php

namespace App\Modules\Resident\Models;

use App\Core\Traits\BelongsToSociety;
use App\Modules\Gatekeeper\Models\Gate;
use App\Modules\Society\Models\Flat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResidentPreference extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'flat_id',
        'updated_by_user_id',
        'auto_approve_deliveries',
        'leave_parcels_at_gate',
        'quiet_hours_dnd',
        'dnd_start',
        'dnd_end',
        'allow_intercom_calls',
        'preferred_gate_id',
    ];

    protected function casts(): array
    {
        return [
            'auto_approve_deliveries' => 'boolean',
            'leave_parcels_at_gate' => 'boolean',
            'quiet_hours_dnd' => 'boolean',
            'allow_intercom_calls' => 'boolean',
        ];
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    public function preferredGate(): BelongsTo
    {
        return $this->belongsTo(Gate::class, 'preferred_gate_id');
    }
}
