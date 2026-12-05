<?php

namespace App\Modules\Communication\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ComplaintComment extends Model
{
    use BelongsToSociety;

    public $timestamps = false;

    protected $fillable = [
        'society_id',
        'complaint_id',
        'user_id',
        'body',
        'is_internal',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'is_internal' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function complaint(): BelongsTo
    {
        return $this->belongsTo(Complaint::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
