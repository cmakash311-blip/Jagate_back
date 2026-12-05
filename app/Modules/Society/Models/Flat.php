<?php

namespace App\Modules\Society\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Flat extends Model
{
    use BelongsToSociety, SoftDeletes;

    protected $fillable = [
        'society_id',
        'building_id',
        'wing_id',
        'floor_id',
        'flat_number',
        'flat_type',
        'carpet_area_sqft',
        'built_up_area_sqft',
        'flat_status',
        'occupancy_status',
        'parking_allocation',
        'parking_slots_count',
        'ownership_type',
        'intercom_extension',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'carpet_area_sqft' => 'decimal:2',
            'built_up_area_sqft' => 'decimal:2',
            'parking_slots_count' => 'integer',
            'metadata' => 'array',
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

    public function floor(): BelongsTo
    {
        return $this->belongsTo(Floor::class);
    }

    public function residents(): HasMany
    {
        return $this->hasMany(Resident::class);
    }

    public function tenants(): HasMany
    {
        return $this->hasMany(Tenant::class);
    }

    public function histories(): HasMany
    {
        return $this->hasMany(FlatHistory::class)->orderByDesc('id');
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }
}
