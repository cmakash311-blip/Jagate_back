<?php

namespace App\Modules\Gatekeeper\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use App\Modules\Society\Models\Flat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VisitorEntry extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'gate_id',
        'visitor_id',
        'flat_id',
        'guard_user_id',
        'approved_by_user_id',
        'pass_id',
        'visitor_type',
        'purpose',
        'vehicle_number',
        'guest_count',
        'entry_mode',
        'approval_status',
        'status',
        'overstay_alert_at',
        'entered_at',
        'exited_at',
        'client_offline_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'guest_count' => 'integer',
            'overstay_alert_at' => 'datetime',
            'entered_at' => 'datetime',
            'exited_at' => 'datetime',
        ];
    }

    public function gate(): BelongsTo
    {
        return $this->belongsTo(Gate::class);
    }

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(Visitor::class);
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    public function guardUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'guard_user_id');
    }

    public function approvedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function pass(): BelongsTo
    {
        return $this->belongsTo(VisitorPass::class, 'pass_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(VisitorApproval::class);
    }
}
