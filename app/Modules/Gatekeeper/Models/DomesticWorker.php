<?php

namespace App\Modules\Gatekeeper\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class DomesticWorker extends Model
{
    use BelongsToSociety, SoftDeletes;

    protected $fillable = [
        'society_id',
        'name',
        'phone',
        'category',
        'photo_path',
        'pass_code',
        'qr_token',
        'assigned_flat_ids',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'assigned_flat_ids' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(DomesticWorkerAttendance::class);
    }
}
