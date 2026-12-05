<?php

namespace App\Modules\Community\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use App\Modules\Society\Models\Flat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CommunityPost extends Model
{
    use BelongsToSociety;
    use SoftDeletes;

    protected $fillable = [
        'society_id',
        'author_user_id',
        'flat_id',
        'category',
        'title',
        'content',
        'media_path',
        'likes_count',
        'comments_count',
        'moderation_status',
        'moderated_by_user_id',
        'moderated_at',
        'is_pinned',
    ];

    protected function casts(): array
    {
        return [
            'likes_count' => 'integer',
            'comments_count' => 'integer',
            'is_pinned' => 'boolean',
            'moderated_at' => 'datetime',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(CommunityPostComment::class)->orderBy('id');
    }

    public function likes(): HasMany
    {
        return $this->hasMany(CommunityPostLike::class);
    }
}
