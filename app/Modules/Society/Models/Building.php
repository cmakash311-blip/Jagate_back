<?php

namespace App\Modules\Society\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Building extends Model
{
    use BelongsToSociety, SoftDeletes;

    protected $fillable = [
        'society_id',
        'name',
        'code',
        'type',
        'total_floors',
        'description',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'total_floors' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function wings(): HasMany
    {
        return $this->hasMany(Wing::class);
    }

    public function floors(): HasMany
    {
        return $this->hasMany(Floor::class);
    }

    public function flats(): HasMany
    {
        return $this->hasMany(Flat::class);
    }
}
