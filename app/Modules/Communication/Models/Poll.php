<?php

namespace App\Modules\Communication\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Poll extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'created_by_user_id',
        'question',
        'description',
        'allow_multiple',
        'is_anonymous',
        'eligible_voters',
        'closes_at',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'allow_multiple' => 'boolean',
            'is_anonymous' => 'boolean',
            'closes_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function options(): HasMany
    {
        return $this->hasMany(PollOption::class);
    }

    public function votes(): HasMany
    {
        return $this->hasMany(PollVote::class);
    }
}
