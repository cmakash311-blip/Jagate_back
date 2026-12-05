<?php

namespace App\Modules\Resident\Models;

use App\Core\Traits\BelongsToSociety;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\Resident;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ResidentPet extends Model
{
    use BelongsToSociety, SoftDeletes;

    protected $fillable = [
        'society_id',
        'flat_id',
        'resident_id',
        'name',
        'species',
        'breed',
        'color',
        'vaccination_valid_until',
        'is_active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'vaccination_valid_until' => 'date',
            'is_active' => 'boolean',
        ];
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    public function resident(): BelongsTo
    {
        return $this->belongsTo(Resident::class);
    }
}
