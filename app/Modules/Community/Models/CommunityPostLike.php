<?php

namespace App\Modules\Community\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;

class CommunityPostLike extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'community_post_id',
        'user_id',
    ];
}
