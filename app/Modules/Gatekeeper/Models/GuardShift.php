<?php

namespace App\Modules\Gatekeeper\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GuardShift extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'gate_id',
        'guard_user_id',
        'shift_date',
        'shift_name',
        'started_at',
        'ended_at',
        'status',
        'handover_notes',
        'incidents_count',
    ];

    protected function casts(): array
    {
        return [
            'shift_date' => 'date',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'incidents_count' => 'integer',
        ];
    }

    public function gate(): BelongsTo
    {
        return $this->belongsTo(Gate::class);
    }

    public function guardUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'guard_user_id');
    }
}
