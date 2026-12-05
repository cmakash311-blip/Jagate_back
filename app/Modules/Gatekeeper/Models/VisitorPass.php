<?php

namespace App\Modules\Gatekeeper\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use App\Modules\Society\Models\Flat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisitorPass extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'flat_id',
        'created_by_user_id',
        'visitor_name',
        'visitor_phone',
        'visitor_type',
        'pass_code',
        'qr_token',
        'pass_kind',
        'max_uses',
        'used_count',
        'valid_from',
        'valid_until',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'max_uses' => 'integer',
            'used_count' => 'integer',
            'valid_from' => 'datetime',
            'valid_until' => 'datetime',
        ];
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function isCurrentlyUsable(): bool
    {
        if ($this->status !== 'active') {
            return false;
        }

        if ($this->used_count >= $this->max_uses) {
            return false;
        }

        $now = now();

        return $this->valid_from <= $now && $this->valid_until >= $now;
    }
}
