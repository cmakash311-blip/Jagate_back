<?php

namespace App\Modules\Society\Models;

use App\Models\User;
use App\Modules\Platform\Models\Society;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserDevice extends Model
{
    protected $fillable = [
        'user_id',
        'society_id',
        'device_id',
        'platform',
        'device_name',
        'fcm_token',
        'app_version',
        'last_active_at',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'last_active_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function society(): BelongsTo
    {
        return $this->belongsTo(Society::class);
    }
}

