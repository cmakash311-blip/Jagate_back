<?php

namespace App\Modules\Society\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Vehicle extends Model
{
    use BelongsToSociety, SoftDeletes;

    protected $fillable = [
        'society_id',
        'flat_id',
        'resident_id',
        'family_member_id',
        'vehicle_number',
        'vehicle_type',
        'make_model',
        'color',
        'parking_slot',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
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

    public function familyMember(): BelongsTo
    {
        return $this->belongsTo(FamilyMember::class);
    }
}
