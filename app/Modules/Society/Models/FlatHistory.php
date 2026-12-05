<?php

namespace App\Modules\Society\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FlatHistory extends Model
{
    use BelongsToSociety;

    public $timestamps = false;

    protected $fillable = [
        'society_id',
        'flat_id',
        'event_type',
        'occupant_type',
        'occupant_name',
        'occupant_phone',
        'effective_from',
        'effective_to',
        'notes',
        'recorded_by',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'effective_to' => 'date',
            'created_at' => 'datetime',
        ];
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }
}
