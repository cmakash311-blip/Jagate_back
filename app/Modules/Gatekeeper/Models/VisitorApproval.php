<?php

namespace App\Modules\Gatekeeper\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisitorApproval extends Model
{
    use BelongsToSociety;

    public $timestamps = false;

    protected $fillable = [
        'society_id',
        'visitor_entry_id',
        'user_id',
        'decision',
        'decision_channel',
        'remarks',
        'decided_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(VisitorEntry::class, 'visitor_entry_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
