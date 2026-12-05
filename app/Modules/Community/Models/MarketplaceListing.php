<?php

namespace App\Modules\Community\Models;

use App\Core\Support\Money;
use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use App\Modules\Society\Models\Flat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class MarketplaceListing extends Model
{
    use BelongsToSociety;
    use SoftDeletes;

    protected $fillable = [
        'society_id',
        'seller_user_id',
        'flat_id',
        'listing_type',
        'category',
        'title',
        'description',
        'price_paise',
        'is_negotiable',
        'contact_phone_masked',
        'status',
        'moderated_by_user_id',
    ];

    protected $appends = ['price_inr'];

    protected function casts(): array
    {
        return [
            'price_paise' => 'integer',
            'is_negotiable' => 'boolean',
        ];
    }

    public function getPriceInrAttribute(): string
    {
        return Money::toRupeesString((int) $this->price_paise);
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_user_id');
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }
}
