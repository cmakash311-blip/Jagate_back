<?php

namespace App\Modules\Gatekeeper\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;

class Gate extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'name',
        'code',
        'gate_type',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
