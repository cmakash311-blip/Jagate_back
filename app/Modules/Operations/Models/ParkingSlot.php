<?php

namespace App\Modules\Operations\Models;

use App\Core\Traits\BelongsToSociety;
use App\Modules\Society\Models\Building;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class ParkingSlot extends Model
{
    use BelongsToSociety;
    use SoftDeletes;

    protected $fillable = [
        'society_id',
        'building_id',
        'slot_code',
        'slot_type',
        'vehicle_type',
        'status',
        'is_visitor_slot',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_visitor_slot' => 'boolean',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(ParkingAllocation::class)->orderByDesc('id');
    }

    public function activeAllocation(): HasOne
    {
        return $this->hasOne(ParkingAllocation::class)->where('status', 'active')->latestOfMany('id');
    }
}
