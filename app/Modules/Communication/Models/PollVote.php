<?php

namespace App\Modules\Communication\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;

class PollVote extends Model
{
    use BelongsToSociety;

    public $timestamps = false;

    protected $fillable = [
        'society_id',
        'poll_id',
        'poll_option_id',
        'user_id',
        'flat_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
