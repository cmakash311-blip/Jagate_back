<?php

namespace App\Modules\Accounting\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockTransaction extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'inventory_item_id',
        'txn_type',
        'qty',
        'unit_cost_paise',
        'reference_note',
        'performed_by_user_id',
        'txn_date',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'integer',
            'unit_cost_paise' => 'integer',
            'txn_date' => 'date:Y-m-d',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
