<?php

namespace App\Modules\Communication\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DiscussionThread extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'created_by_user_id',
        'title',
        'channel',
        'body',
        'is_locked',
        'posts_count',
    ];

    protected function casts(): array
    {
        return [
            'is_locked' => 'boolean',
            'posts_count' => 'integer',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(DiscussionPost::class, 'thread_id');
    }
}
