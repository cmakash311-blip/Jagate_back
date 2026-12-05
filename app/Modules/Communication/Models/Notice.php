<?php

namespace App\Modules\Communication\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use App\Modules\Society\Models\Building;
use App\Modules\Society\Models\Flat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Notice extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'published_by_user_id',
        'title',
        'content',
        'category',
        'priority',
        'target_scope',
        'target_building_id',
        'target_flat_id',
        'is_pinned',
        'is_published',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'is_pinned' => 'boolean',
            'is_published' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by_user_id');
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class, 'target_building_id');
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class, 'target_flat_id');
    }

    public function acknowledgements(): HasMany
    {
        return $this->hasMany(NoticeAcknowledgement::class);
    }
}
