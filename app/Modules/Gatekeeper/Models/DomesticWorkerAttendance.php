<?php

namespace App\Modules\Gatekeeper\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use App\Modules\Society\Models\Flat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DomesticWorkerAttendance extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'domestic_worker_id',
        'flat_id',
        'gate_id',
        'guard_user_id',
        'checked_in_at',
        'checked_out_at',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
        ];
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(DomesticWorker::class, 'domestic_worker_id');
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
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
