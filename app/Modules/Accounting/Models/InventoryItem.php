<?php

namespace App\Modules\Accounting\Models;

use App\Core\Support\Money;
use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class InventoryItem extends Model
{
    use BelongsToSociety;
    use SoftDeletes;

    protected $fillable = [
        'society_id',
        'sku',
        'name',
        'category',
        'unit',
        'current_qty',
        'reorder_level',
        'unit_cost_paise',
        'location',
    ];

    protected $appends = ['unit_cost_inr'];

    protected function casts(): array
    {
        return [
            'current_qty' => 'integer',
            'reorder_level' => 'integer',
            'unit_cost_paise' => 'integer',
        ];
    }

    public function getUnitCostInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->unit_cost_paise);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(StockTransaction::class)->orderByDesc('id');
    }
}
