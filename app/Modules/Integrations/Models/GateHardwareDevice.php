<?php

namespace App\Modules\Integrations\Models;

use App\Core\Traits\BelongsToSociety;
use App\Modules\Gatekeeper\Models\Gate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GateHardwareDevice extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'gate_id',
        'device_code',
        'name',
        'device_type',
        'endpoint_url',
        'api_token_hash',
        'status',
        'last_heartbeat_at',
        'last_event_payload',
    ];

    protected $hidden = [
        'api_token_hash',
    ];

    protected function casts(): array
    {
        return [
            'last_heartbeat_at' => 'datetime',
            'last_event_payload' => 'array',
        ];
    }

    public function gate(): BelongsTo
    {
        return $this->belongsTo(Gate::class);
    }
}
