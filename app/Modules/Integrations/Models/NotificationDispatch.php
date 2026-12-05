<?php

namespace App\Modules\Integrations\Models;

use App\Core\Traits\BelongsToSociety;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationDispatch extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'recipient_user_id',
        'channel',
        'provider',
        'recipient_address',
        'template_code',
        'title',
        'body',
        'payload_json',
        'provider_message_id',
        'status',
        'attempts',
        'error_message',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'payload_json' => 'array',
            'attempts' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }
}
