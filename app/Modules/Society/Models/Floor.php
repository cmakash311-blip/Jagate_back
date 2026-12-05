<?php

namespace App\Modules\Society\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Floor extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'building_id',
        'wing_id',
        'floor_number',
        'label',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'floor_number' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function wing(): BelongsTo
    {
        return $this->belongsTo(Wing::class);
    }
}
