<?php

namespace App\Modules\Community\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class LocalServiceProvider extends Model
{
    use BelongsToSociety;
    use SoftDeletes;

    protected $fillable = [
        'society_id',
        'name',
        'category',
        'phone',
        'description',
        'rating_x10',
        'reviews_count',
        'is_verified_by_society',
        'is_active',
        'added_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'rating_x10' => 'integer',
            'reviews_count' => 'integer',
            'is_verified_by_society' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
