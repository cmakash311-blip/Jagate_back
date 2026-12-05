<?php

namespace App\Modules\Community\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use App\Modules\Society\Models\Flat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventRsvp extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'society_event_id',
        'user_id',
        'flat_id',
        'guests_count',
        'response',
    ];

    protected function casts(): array
    {
        return [
            'guests_count' => 'integer',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(SocietyEvent::class, 'society_event_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function flat(): BelongsTo
    {
        return $this->belongsTo(Flat::class);
    }
}
