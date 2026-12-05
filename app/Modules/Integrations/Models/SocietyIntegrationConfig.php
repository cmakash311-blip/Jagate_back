<?php

namespace App\Modules\Integrations\Models;

use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;

class SocietyIntegrationConfig extends Model
{
    use BelongsToSociety;

    protected $fillable = [
        'society_id',
        'channel',
        'provider',
        'is_enabled',
        'encrypted_credentials',
        'public_settings',
        'last_tested_at',
    ];

    protected $hidden = [
        'encrypted_credentials',
    ];

    protected $appends = [
        'has_credentials',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'encrypted_credentials' => 'encrypted:array',
            'public_settings' => 'array',
            'last_tested_at' => 'datetime',
        ];
    }

    public function getHasCredentialsAttribute(): bool
    {
        return ! empty($this->encrypted_credentials);
    }
}
