<?php

namespace App\Modules\Gatekeeper\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use App\Modules\Society\Models\Flat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Delivery extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'flat_id',
        'gate_id',
        'logged_by_user_id',
        'courier_company',
        'tracking_reference',
        'delivery_agent_name',
        'delivery_agent_phone',
        'package_type',
        'status',
        'leave_at_gate',
        'received_at',
        'collected_at',
        'collected_by_name',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'leave_at_gate' => 'boolean',
            'received_at' => 'datetime',
            'collected_at' => 'datetime',
        ];
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    public function gate(): BelongsTo
    {
        return $this->belongsTo(Gate::class);
    }

    public function loggedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'logged_by_user_id');
    }
}
